<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Stripe\Account;
use Stripe\StripeClient;

class ConnectService
{
    private StripeClient $stripe;

    public function __construct()
    {
        $this->stripe = new StripeClient(config('services.stripe.secret'));
    }

    public function ensureAccount(User $user): string
    {
        if ($user->stripe_account_id) {
            return $user->stripe_account_id;
        }

        $account = $this->stripe->accounts->create([
            'type'  => 'express',
            'email' => $user->email,
            'capabilities' => [
                'transfers' => ['requested' => true],
            ],
            'business_type' => 'individual',
            'metadata' => ['user_id' => $user->id],
        ]);

        $user->update([
            'stripe_account_id'     => $account->id,
            'stripe_account_status' => 'pending',
        ]);

        return $account->id;
    }

    public function createOnboardingLink(User $user, string $returnUrl, string $refreshUrl): string
    {
        $accountId = $this->ensureAccount($user);

        $link = $this->stripe->accountLinks->create([
            'account'     => $accountId,
            'return_url'  => $returnUrl,
            'refresh_url' => $refreshUrl,
            'type'        => 'account_onboarding',
        ]);

        return $link->url;
    }

    public function refreshStatus(User $user): array
    {
        if (!$user->stripe_account_id) {
            return [
                'has_account'      => false,
                'charges_enabled'  => false,
                'payouts_enabled'  => false,
                'status'           => null,
                'requirements'     => null,
            ];
        }

        $account = $this->stripe->accounts->retrieve($user->stripe_account_id);
        $this->applyAccount($user, $account);

        return [
            'has_account'     => true,
            'charges_enabled' => $account->charges_enabled,
            'payouts_enabled' => $account->payouts_enabled,
            'status'          => $user->stripe_account_status,
            'requirements'    => $account->requirements->toArray(),
        ];
    }

    public function applyAccount(User $user, Account $account): void
    {
        $requirements = $account->requirements?->toArray();

        $status = match (true) {
            $account->payouts_enabled && $account->charges_enabled => 'active',
            !empty($requirements['disabled_reason'])                => 'restricted',
            !empty($requirements['currently_due'])                  => 'incomplete',
            default                                                 => 'pending',
        };

        $user->update([
            'stripe_account_status'  => $status,
            'stripe_charges_enabled' => (bool) $account->charges_enabled,
            'stripe_payouts_enabled' => (bool) $account->payouts_enabled,
            'stripe_requirements'    => $requirements,
        ]);
    }

    /**
     * Withdraw: transfer funds from platform to user's Connected Account.
     * Once the transfer succeeds the money has left our platform balance in
     * Stripe — from the platform's POV the withdrawal is complete. Stripe
     * then handles paying out from the Connected Account to the user's bank
     * on its own schedule; that is between Stripe and the Connected Account.
     */
    public function createWithdrawal(User $user, float $amount): Transaction
    {
        $wallet = $user->wallet;
        abort_unless($wallet, 400, 'Wallet not initialised');
        abort_unless($user->stripe_payouts_enabled, 400, 'Payouts not enabled for this account');
        abort_unless($wallet->hasEnoughBalance($amount), 400, 'Недостатньо коштів');

        $cents = (int) round($amount * 100);
        $currency = strtolower($wallet->currency ?: 'usd');

        $transfer = $this->stripe->transfers->create([
            'amount'      => $cents,
            'currency'    => $currency,
            'destination' => $user->stripe_account_id,
            'description' => 'Wallet withdrawal',
            'metadata'    => [
                'user_id'   => $user->id,
                'wallet_id' => $wallet->id,
            ],
        ]);

        return DB::transaction(function () use ($user, $wallet, $amount, $transfer) {
            $accountId = $wallet->accounts()->where('is_default', true)->value('id');

            $wallet->decrement('balance', $amount);
            if ($accountId) {
                $wallet->accounts()->where('id', $accountId)->decrement('balance', $amount);
            }

            return Transaction::create([
                'uuid'                => Str::uuid(),
                'from_wallet_id'      => $wallet->id,
                'from_account_id'     => $accountId,
                'type'                => 'withdrawal',
                'amount'              => $amount,
                'currency'            => $wallet->currency,
                'status'              => 'completed',
                'payment_method'      => 'stripe',
                'stripe_transfer_id'  => $transfer->id,
                'processed_at'        => now(),
                'description'         => 'Stripe payout',
            ]);
        });
    }

    public function onAccountUpdated(Account $account): void
    {
        $user = User::where('stripe_account_id', $account->id)->first();
        if (!$user) return;
        $this->applyAccount($user, $account);
    }
}
