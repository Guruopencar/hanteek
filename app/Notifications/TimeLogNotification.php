<?php

namespace App\Notifications;

use App\Models\ContractTimeLog;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class TimeLogNotification extends Notification
{
    use Queueable;

    /**
     * $kind: 'pending' | 'approved' | 'rejected' | 'referral_payout'
     * $extra: optional context (e.g. amount for referral payouts)
     */
    public function __construct(
        public ContractTimeLog $log,
        public string $kind,
        public array $extra = [],
    ) {}

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toDatabase($notifiable): array
    {
        $log      = $this->log->loadMissing(['contract', 'user.profile']);
        $contract = $log->contract;

        return [
            'kind'        => $this->kind,
            'log_id'      => $log->id,
            'contract_id' => $contract?->id,
            'title'       => $this->title($log),
            'body'        => $this->body($log),
            'hours'       => (float) $log->hours,
            'logged_date' => $log->logged_date?->format('Y-m-d'),
            'developer'   => $log->user ? [
                'id'        => $log->user->id,
                'full_name' => $log->user->profile?->full_name,
            ] : null,
            'contract'    => $contract ? [
                'id'    => $contract->id,
                'title' => $contract->title,
            ] : null,
            'extra'       => $this->extra,
        ];
    }

    private function title(ContractTimeLog $log): string
    {
        $who = $log->user?->profile?->full_name ?? 'Розробник';
        return match ($this->kind) {
            'pending'         => "⏳ {$who} чекає підтвердження {$log->hours} год",
            'approved'        => "✅ Години підтверджено — платіж пройшов",
            'rejected'        => "❌ Години відхилено",
            'referral_payout' => "💰 Реферальна виплата",
            default           => "Нова подія",
        };
    }

    private function body(ContractTimeLog $log): string
    {
        $contract = $log->contract?->title ?? "контракт #{$log->contract_id}";
        return match ($this->kind) {
            'pending'  => "«{$contract}» — підтвердь або відхили в розділі «Апруви годин».",
            'approved' => "«{$contract}» — {$log->hours} год × ставка підтверджено, гроші розподілено.",
            'rejected' => "«{$contract}» — {$log->hours} год не прийнято." . ($log->rejection_reason ? " Причина: {$log->rejection_reason}" : ''),
            'referral_payout' => "+" . ($this->extra['amount'] ?? '?') . " USD за годину в «{$contract}».",
            default    => '',
        };
    }
}
