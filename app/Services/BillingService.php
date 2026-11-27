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
     * Bill a single ContractTimeLog: debit payer, split 80/10/1.5/1/7.5.
     * Orphan slices (missing user in chain, no wallet) fall through to Hunteek.
     *
     * Must run inside a DB::transaction from the caller.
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

        $payerWallet = $this->resolvePayerWallet($contract);
        if (!$payerWallet) {
            throw new RuntimeException('Cannot resolve payer wallet for contract #' . $contract->id);
        }
        if (!$payerWallet->hasEnoughBalance($amount)) {
            throw new RuntimeException('Insufficient funds on payer wallet');
        }

        // Debit payer
        $payerWallet->debit($amount);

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
        $platformPool = round($amount * self::PCT_PLATFORM / 100, 2);

        foreach ($splits as $key => $info) {
            $slice = round($amount * $info['pct'] / 100, 2);
            $user  = $info['user'];
            $wallet = $user?->wallet;

            if ($user && $wallet) {
                $wallet->credit($slice);

                $trx = Transaction::create([
                    'uuid'           => (string) Str::uuid(),
                    'from_wallet_id' => $payerWallet->id,
                    'to_wallet_id'   => $wallet->id,
                    'contract_id'   => $contract->id,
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

                // referral_payments entry for referral-based beneficiaries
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
                // Orphan slice → bump platform pool
                $platformPool = round($platformPool + $slice, 2);
                $result[$key] = ['user_id' => null, 'amount' => 0.0, 'transaction_id' => null];
            }
        }

        // Platform commission (7.5% + orphan slices) → Hunteek wallet
        $platformWallet = $this->resolvePlatformWallet();
        if ($platformWallet && $platformPool > 0) {
            $platformWallet->credit($platformPool);
            $platformTrx = Transaction::create([
                'uuid'           => (string) Str::uuid(),
                'from_wallet_id' => $payerWallet->id,
                'to_wallet_id'   => $platformWallet->id,
                'contract_id'   => $contract->id,
                'type'           => 'commission',
                'amount'         => $platformPool,
                'commission'     => $platformPool,
                'currency'       => $platformWallet->currency ?: 'USD',
                'status'         => 'completed',
                'processed_at'   => now(),
                'description'    => 'Комісія Hunteek (7.5% + осиротілі слайси)',
                'meta'           => [
                    'time_log_id' => $log->id,
                    'base_amount' => $amount,
                    'base_pct'    => self::PCT_PLATFORM,
                ],
            ]);
            $result['platform'] = [
                'user_id'        => $platformWallet->user_id,
                'amount'         => $platformPool,
                'transaction_id' => $platformTrx->id,
            ];
        } else {
            $result['platform'] = ['user_id' => null, 'amount' => $platformPool, 'transaction_id' => null];
        }

        return [
            'amount'         => $amount,
            'payer_user_id'  => $payerWallet->user_id,
            'splits'         => $result,
        ];
    }

    /**
     * Payer = customer (if project.customer_email resolves to an active user), else contract owner.
     */
    private function resolvePayerWallet(Contract $contract): ?Wallet
    {
        $project = Project::where('contract_id', $contract->id)->first()
            ?? Project::where('owner_id', $contract->owner_id)
                      ->whereNotNull('customer_email')
                      ->orderByDesc('id')
                      ->first();

        if ($project && $project->customer_email) {
            $customer = User::where('email', $project->customer_email)
                ->where('is_active', true)
                ->first();
            if ($customer && $customer->wallet) {
                return $customer->wallet;
            }
        }

        return $contract->owner?->wallet;
    }

    /**
     * Hunteek platform wallet: platform_user_id setting, else super_admin, else user #1.
     */
    private function resolvePlatformWallet(): ?Wallet
    {
        $uid = (int) PlatformSetting::get('platform_user_id', 0);

        $user = $uid
            ? User::find($uid)
            : (User::where('role', 'super_admin')->orderBy('id')->first() ?? User::find(1));

        return $user?->wallet;
    }
}
