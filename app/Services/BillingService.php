<?php

namespace App\Services;

use App\Models\Contract;
use App\Models\ContractTimeLog;
use App\Models\PlatformSetting;
use App\Models\Project;
use App\Models\Referral;
use App\Models\ReferralPayment;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class BillingService
{
    public const PCT_PROGRAMMER     = 80.0;
    public const PCT_DEV_RECRUITER  = 10.0;
    public const PCT_BLOGGER        = 1.5;
    public const PCT_AMBASSADOR     = 1.0;
    public const PCT_PLATFORM       = 7.5;

    /**
     * Bill a single ContractTimeLog: debit the resolved payer wallet by
     * (hours * hourly_rate), credit the 4 referral-chain beneficiaries at
     * 80/10/1.5/1, and send the remainder (nominal 7.5% + any orphan slices
     * + rounding drift) to the Hunteek platform wallet.
     *
     * Invariant: sum(credits) == amount, exactly. Platform receives the
     * numeric remainder so independent cent rounding on the four fixed
     * slices never over- or undercharges the payer.
     *
     * Caller must wrap this in a DB::transaction + lockForUpdate on the
     * time log row to prevent double-billing races.
     *
     * @return array{amount: float, payer_user_id: int, splits: array<string, array{user_id: int|null, amount: float, transaction_id: int|null}>}
     */
    public function billTimeLog(ContractTimeLog $log): array
    {
        $contract = $log->contract()->with(['owner', 'developer'])->first();

        if (!$contract) {
            throw new RuntimeException('Contract not found for time log');
        }
        if ($contract->contract_type !== 'time_material') {
            throw new RuntimeException('Billing applies only to T&M contracts');
        }
        if (!$contract->hourly_rate || $contract->hourly_rate <= 0) {
            throw new RuntimeException('Contract has no hourly rate');
        }

        $amount = round(((float) $log->hours) * ((float) $contract->hourly_rate), 2);

        [$payerWallet, $payerAccount] = $this->resolvePayerWallet($contract);
        if (!$payerWallet) {
            throw new RuntimeException('Cannot resolve payer wallet for contract #' . $contract->id);
        }

        // Lock the payer wallet row so balance reads are consistent under concurrency.
        $payerWallet = Wallet::whereKey($payerWallet->id)->lockForUpdate()->first();
        if (!$payerWallet->hasEnoughBalance($amount)) {
            throw new RuntimeException('Insufficient funds on payer wallet');
        }

        // Debit payer (wallet aggregate + the specific account if one was named)
        $payerWallet->debit($amount);
        if ($payerAccount) {
            WalletAccount::whereKey($payerAccount->id)->lockForUpdate()->decrement('balance', $amount);
        }

        // Resolve beneficiaries
        $programmer    = $contract->developer;                         // 80%
        $devRecruiter  = $programmer?->referredBy()->first();          // 10%  (recruiter who has programmer)
        $projectOwner  = $contract->owner;                             // (for referral lookup only)
        $blogger       = $projectOwner?->referredBy()->first();        // 1.5% (blogger refers project owner)
        $ambassador    = $blogger?->referredBy()->first();             // 1%   (ambassador refers blogger)

        $splits = [
            'programmer'    => ['user' => $programmer,   'pct' => self::PCT_PROGRAMMER,    'desc' => 'Оплата програмісту (80%)'],
            'dev_recruiter' => ['user' => $devRecruiter, 'pct' => self::PCT_DEV_RECRUITER, 'desc' => 'Комісія рекрутера програміста (10%)'],
            'blogger'       => ['user' => $blogger,      'pct' => self::PCT_BLOGGER,       'desc' => 'Комісія блогера (1.5%)'],
            'ambassador'    => ['user' => $ambassador,   'pct' => self::PCT_AMBASSADOR,    'desc' => 'Комісія амбасадора (1%)'],
        ];

        $result       = [];
        $creditedSum  = 0.0;

        foreach ($splits as $key => $info) {
            $slice  = round($amount * $info['pct'] / 100, 2);
            $user   = $info['user'];
            $wallet = $user?->wallet;

            if ($user && $wallet && $slice > 0) {
                $wallet->credit($slice);
                $creditedSum = round($creditedSum + $slice, 2);

                $trx = Transaction::create([
                    'uuid'           => (string) Str::uuid(),
                    'from_wallet_id' => $payerWallet->id,
                    'to_wallet_id'   => $wallet->id,
                    'contract_id'    => $contract->id,
                    'type'           => 'payment',
                    'amount'         => $slice,
                    'currency'       => $wallet->currency ?: 'USD',
                    'status'         => 'completed',
                    'processed_at'   => now(),
                    'description'    => $info['desc'],
                    'meta'           => [
                        'time_log_id' => $log->id,
                        'role'        => $key,
                        'percent'     => $info['pct'],
                        'base_amount' => $amount,
                    ],
                ]);

                if (in_array($key, ['dev_recruiter', 'blogger', 'ambassador'], true)) {
                    $referredId = match ($key) {
                        'dev_recruiter' => $programmer?->id,
                        'blogger'       => $projectOwner?->id,
                        'ambassador'    => $blogger?->id,
                    };
                    if ($referredId) {
                        $referral = Referral::where('referrer_id', $user->id)
                            ->where('referred_id', $referredId)
                            ->first();
                        if ($referral) {
                            ReferralPayment::create([
                                'referral_id'    => $referral->id,
                                'transaction_id' => $trx->id,
                                'amount'         => $slice,
                                'period_start'   => $log->logged_date,
                                'period_end'     => $log->logged_date,
                            ]);
                        }
                    }
                }

                $result[$key] = ['user_id' => $user->id, 'amount' => $slice, 'transaction_id' => $trx->id];
            } else {
                // Missing recipient — slice stays with the platform (handled below).
                $result[$key] = ['user_id' => null, 'amount' => 0.0, 'transaction_id' => null];
            }
        }

        // Platform receives the exact remainder so the four slices + platform always sum to $amount.
        $platformAmount = round($amount - $creditedSum, 2);
        $platformWallet = $this->resolvePlatformWallet();
        if ($platformWallet && $platformAmount > 0) {
            $platformWallet->credit($platformAmount);
            $platformTrx = Transaction::create([
                'uuid'           => (string) Str::uuid(),
                'from_wallet_id' => $payerWallet->id,
                'to_wallet_id'   => $platformWallet->id,
                'contract_id'    => $contract->id,
                'type'           => 'commission',
                'amount'         => $platformAmount,
                'commission'     => $platformAmount,
                'currency'       => $platformWallet->currency ?: 'USD',
                'status'         => 'completed',
                'processed_at'   => now(),
                'description'    => 'Комісія Hunteek (7.5% + орфан-слайси + rounding)',
                'meta'           => [
                    'time_log_id'      => $log->id,
                    'base_amount'      => $amount,
                    'nominal_percent'  => self::PCT_PLATFORM,
                    'credited_sum'     => $creditedSum,
                ],
            ]);
            $result['platform'] = [
                'user_id'        => $platformWallet->user_id,
                'amount'         => $platformAmount,
                'transaction_id' => $platformTrx->id,
            ];
        } else {
            $result['platform'] = ['user_id' => null, 'amount' => $platformAmount, 'transaction_id' => null];
        }

        return [
            'amount'         => $amount,
            'payer_user_id'  => $payerWallet->user_id,
            'splits'         => $result,
        ];
    }

    /**
     * Payer = customer of this specific project (via projects.contract_id == contract.id).
     * If the project has card_id set, use that WalletAccount; otherwise use the customer's
     * wallet. Falls back to the contract owner's wallet only when no customer is linked.
     *
     * @return array{0: ?Wallet, 1: ?WalletAccount}
     */
    private function resolvePayerWallet(Contract $contract): array
    {
        $project = Project::where('contract_id', $contract->id)->first();

        if ($project && $project->customer_email) {
            $customer = User::where('email', $project->customer_email)
                ->where('is_active', true)
                ->with('wallet')
                ->first();

            if ($customer && $customer->wallet) {
                // Prefer a specific account if the project pins one via card_id
                if ($project->card_id) {
                    $account = WalletAccount::where('id', $project->card_id)
                        ->where('wallet_id', $customer->wallet->id)
                        ->first();
                    if ($account) {
                        return [$customer->wallet, $account];
                    }
                }
                return [$customer->wallet, null];
            }
        }

        return [$contract->owner?->wallet, null];
    }

    private function resolvePlatformWallet(): ?Wallet
    {
        $uid = (int) PlatformSetting::get('platform_user_id', 0);

        $user = $uid
            ? User::find($uid)
            : (User::where('role', 'super_admin')->orderBy('id')->first() ?? User::find(1));

        return $user?->wallet;
    }
}
