<?php

namespace App\Services;

use App\Models\Contract;
use App\Models\Conversation;
use App\Models\User;
use App\Jobs\PublishPendingReviewsJob;
use Illuminate\Support\Facades\DB;

class ContractService
{
    public function create(User $owner, array $data): Contract
    {
        $contract = Contract::create([
            ...$data,
            'owner_id' => $owner->id,
            'status'   => 'pending_signature',
        ]);

        // Автоматично створити чат для контракту
        Conversation::firstOrCreate([
            'participant_1' => $owner->id,
            'participant_2' => $data['developer_id'],
            'contract_id'   => $contract->id,
        ]);

        return $contract->load(['owner.profile', 'developer.profile']);
    }

    public function sign(Contract $contract, User $user): array
    {
        return DB::transaction(function () use ($contract, $user) {
            $contract = Contract::lockForUpdate()->findOrFail($contract->id);
            $owner = $contract->owner_id === $user->id;
            $developer = $contract->developer_id === $user->id;

            if ($owner && $contract->isSignedByOwner()) {
                return ['success' => false, 'message' => 'Ви вже підписали контракт'];
            }
            if ($developer && $contract->isSignedByDeveloper()) {
                return ['success' => false, 'message' => 'Ви вже підписали контракт'];
            }
            if (!in_array($contract->status, ['draft', 'pending_signature'], true)) {
                return ['success' => false, 'message' => 'Цей контракт уже не можна підписати'];
            }

            if ($owner) {
                $contract->owner_signed_at = now();
            }
            if ($developer) {
                $contract->developer_signed_at = now();
            }
            if ($contract->isFullySigned()) {
                $contract->status = 'active';
                $contract->started_at = now();
            }
            $contract->save();

            return ['success' => true, 'message' => 'Контракт підписано'];
        }, 3);
    }

    public function complete(Contract $contract): void
    {
        $contract->update([
            'status'       => 'completed',
            'completed_at' => now(),
        ]);

        // Оновити лічильник контрактів обох учасників
        $contract->owner->profile?->increment('contracts_count');
        $contract->developer->profile?->increment('contracts_count');

        // Запустити job перевірки відгуків через 14 днів
        PublishPendingReviewsJob::dispatch($contract->id)
            ->delay(now()->addDays(14));
    }
}
