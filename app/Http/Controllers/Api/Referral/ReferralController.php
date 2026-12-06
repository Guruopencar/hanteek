<?php

namespace App\Http\Controllers\Api\Referral;

use App\Http\Controllers\Api\ApiController;
use App\Models\Referral;
use App\Models\ReferralPayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReferralController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $referrals = Referral::with('referred.profile')
            ->where('referrer_id', $user->id)
            ->orderByDesc('created_at')
            ->get();

        return $this->success([
            'referral_code'  => $user->referral_code,
            'referral_link'  => config('app.url') . '/frontend/register?ref=' . $user->referral_code,
            'total_referrals'=> $referrals->count(),
            'active_referrals'=> $referrals->where('status', 'active')->count(),
            'total_earned'   => ReferralPayment::whereIn('referral_id', $referrals->pluck('id'))->sum('amount'),
            'referrals'      => $referrals->map(fn($r) => [
                'id'         => $r->id,
                'status'     => $r->status,
                'joined_at'  => $r->created_at->toISOString(),
                'user'       => [
                    'full_name' => $r->referred->profile?->full_name,
                    'avatar'    => $r->referred->profile?->avatar,
                ],
            ]),
        ]);
    }

    public function payments(Request $request): JsonResponse
    {
        $referralIds = Referral::where('referrer_id', $request->user()->id)->pluck('id');

        $baseQuery = ReferralPayment::whereIn('referral_id', $referralIds);
        $thisMonth = now()->format('Y-m');
        $summaryRows = (clone $baseQuery)->with('transaction')->get();
        $summaryItems = $summaryRows->map(function (ReferralPayment $p) {
            return [
                'amount' => (float) $p->amount,
                'role' => $p->transaction?->meta['role'] ?? null,
                'month_key' => $p->created_at?->format('Y-m'),
            ];
        });

        $payments = ReferralPayment::with(['referral.referred.profile', 'transaction'])
            ->whereIn('referral_id', $referralIds)
            ->orderByDesc('created_at')
            ->paginate(50);

        $items = collect($payments->items())->map(function (ReferralPayment $p) {
            $meta = $p->transaction?->meta ?? [];
            return [
                'id'           => $p->id,
                'amount'       => (float) $p->amount,
                'role'         => $meta['role']        ?? null,
                'percent'      => $meta['percent']     ?? null,
                'base_amount'  => $meta['base_amount'] ?? null,
                'period_start' => $p->period_start?->format('Y-m-d'),
                'period_end'   => $p->period_end?->format('Y-m-d'),
                'created_at'   => $p->created_at?->toISOString(),
                'month_key'    => $p->created_at?->format('Y-m'),
                'referred'     => $p->referral?->referred ? [
                    'id'        => $p->referral->referred->id,
                    'full_name' => $p->referral->referred->profile?->full_name,
                ] : null,
            ];
        });

        // Summary
        $byRole    = $summaryItems->groupBy('role')->map(fn($g) => (float) $g->sum('amount'));
        $summary   = [
            'total'          => (float) $summaryItems->sum('amount'),
            'this_month'     => (float) $summaryItems->where('month_key', $thisMonth)->sum('amount'),
            'count'          => $summaryItems->count(),
            'by_role'        => [
                'dev_recruiter' => (float) ($byRole['dev_recruiter'] ?? 0),
                'blogger'       => (float) ($byRole['blogger']       ?? 0),
                'ambassador'    => (float) ($byRole['ambassador']    ?? 0),
            ],
        ];

        return response()->json([
            'success' => true,
            'data'    => $items,
            'summary' => $summary,
            'meta' => [
                'current_page' => $payments->currentPage(),
                'last_page'    => $payments->lastPage(),
                'total'        => $payments->total(),
            ],
        ]);
    }
}
