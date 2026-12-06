<?php

namespace App\Http\Controllers\Api\Contract;

use App\Http\Controllers\Api\ApiController;
use App\Models\Contract;
use App\Models\ContractTask;
use App\Models\ContractTimeLog;
use App\Models\Project;
use App\Models\User;
use App\Notifications\TimeLogNotification;
use App\Services\BillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class TimeLogController extends ApiController
{
    public function __construct(private BillingService $billing) {}

    private function authorizeParticipant(Contract $contract): bool
    {
        $user = auth()->user();
        return $contract->owner_id === $user->id || $contract->developer_id === $user->id;
    }

    /**
     * Owner or the customer attached to the project (via customer_email) can approve/reject.
     */
    private function canApprove(Contract $contract, User $user): bool
    {
        if ($contract->owner_id === $user->id) {
            return true;
        }
        $project = Project::where('contract_id', $contract->id)->first()
            ?? Project::where('owner_id', $contract->owner_id)
                      ->whereNotNull('customer_email')
                      ->orderByDesc('id')->first();
        return $project && $project->customer_email === $user->email;
    }

    private function ensureLogBelongsToContract(ContractTimeLog $log, Contract $contract): bool
    {
        return $log->contract_id === $contract->id;
    }

    private function serializeLog(ContractTimeLog $l): array
    {
        $l->loadMissing('user.profile', 'approver.profile', 'task');
        return [
            'id'               => $l->id,
            'hours'            => $l->hours,
            'description'      => $l->description,
            'logged_date'      => $l->logged_date?->format('Y-m-d'),
            'status'           => $l->status,
            'approved_at'      => $l->approved_at?->toISOString(),
            'approved_by'      => $l->approver ? ['id' => $l->approver->id, 'full_name' => $l->approver->profile?->full_name] : null,
            'rejection_reason' => $l->rejection_reason,
            'user'             => ['id' => $l->user_id, 'full_name' => $l->user->profile?->full_name],
            'task'             => $l->task ? ['id' => $l->task->id, 'title' => $l->task->title] : null,
        ];
    }

    public function index(Request $request, Contract $contract): JsonResponse
    {
        if (!$this->authorizeParticipant($contract) && !$this->canApprove($contract, $request->user())) {
            return $this->forbidden();
        }

        $logs = $contract->timeLogs()
            ->with('user.profile', 'approver.profile', 'task')
            ->when($request->query('status'), fn($q, $s) => $q->where('status', $s))
            ->orderByDesc('logged_date')
            ->get();

        return $this->success($logs->map(fn($l) => $this->serializeLog($l)));
    }

    /**
     * Cross-contract inbox: all time logs the current user can act on.
     * By default returns pending_approval only; pass ?status=approved|rejected|all to override.
     */
    public function inbox(Request $request): JsonResponse
    {
        $user   = $request->user();
        $status = $request->query('status', 'pending_approval');

        // Contracts I own
        $ownedIds = Contract::where('owner_id', $user->id)->pluck('id');

        // Contracts where I am the customer (projects.customer_email = my email, contract_id set)
        $customerIds = Project::where('customer_email', $user->email)
            ->whereNotNull('contract_id')
            ->pluck('contract_id');

        $contractIds = $ownedIds->merge($customerIds)->unique()->values();

        if ($contractIds->isEmpty()) {
            return $this->success([
                'total'   => 0,
                'pending' => 0,
                'items'   => [],
            ]);
        }

        $query = ContractTimeLog::with(['user.profile', 'approver.profile', 'task', 'contract.developer.profile', 'contract.owner.profile'])
            ->whereIn('contract_id', $contractIds)
            ->when($status !== 'all', fn($q) => $q->where('status', $status))
            ->orderBy('status')
            ->orderByDesc('logged_date');

        $items = $query->get()->map(function (ContractTimeLog $l) {
            $base = $this->serializeLog($l);
            $base['contract'] = [
                'id'          => $l->contract->id,
                'title'       => $l->contract->title,
                'hourly_rate' => $l->contract->hourly_rate,
                'currency'    => $l->contract->currency,
                'developer'   => $l->contract->developer ? [
                    'id'        => $l->contract->developer->id,
                    'full_name' => $l->contract->developer->profile?->full_name,
                ] : null,
            ];
            $base['payout_preview'] = $this->previewPayout($l);
            return $base;
        });

        $pendingCount = ContractTimeLog::whereIn('contract_id', $contractIds)
            ->where('status', 'pending_approval')
            ->count();

        return $this->success([
            'total'   => $items->count(),
            'pending' => $pendingCount,
            'items'   => $items,
        ]);
    }

    private function previewPayout(ContractTimeLog $l): array
    {
        $rate   = (float) ($l->contract->hourly_rate ?? 0);
        $amount = round(((float) $l->hours) * $rate, 2);
        return [
            'amount'     => $amount,
            'programmer' => round($amount * 0.80, 2),
            'dev_recruiter' => round($amount * 0.10, 2),
            'blogger'    => round($amount * 0.015, 2),
            'ambassador' => round($amount * 0.01, 2),
            'platform'   => round($amount * 0.075, 2),
        ];
    }

    public function store(Request $request, Contract $contract): JsonResponse
    {
        if ($contract->developer_id !== $request->user()->id) {
            return $this->forbidden('Тільки розробник може логувати час');
        }

        if ($contract->contract_type !== 'time_material') {
            return $this->error('Трекінг часу доступний тільки для T&M контрактів');
        }

        $data = $request->validate([
            'hours'       => 'required|numeric|min:0.5|max:24',
            'description' => 'nullable|string|max:500',
            'logged_date' => 'required|date|before_or_equal:today',
            'task_id'     => 'nullable|integer|exists:contract_tasks,id',
        ]);

        if (!empty($data['task_id'])) {
            $taskBelongs = ContractTask::where('id', $data['task_id'])
                ->where('contract_id', $contract->id)
                ->exists();
            if (!$taskBelongs) {
                return $this->error('Задача не належить цьому контракту');
            }
        }

        $log = $contract->timeLogs()->create([
            ...$data,
            'user_id' => $request->user()->id,
            'status'  => 'pending_approval',
        ]);

        // Notify approvers (owner + customer if set)
        $this->notifyApprovers($contract, new TimeLogNotification($log, 'pending'));

        return $this->created($this->serializeLog($log));
    }

    private function notifyApprovers(Contract $contract, TimeLogNotification $n): void
    {
        $approvers = collect();
        if ($contract->owner) $approvers->push($contract->owner);

        $project = Project::where('contract_id', $contract->id)->first()
            ?? Project::where('owner_id', $contract->owner_id)
                      ->whereNotNull('customer_email')
                      ->orderByDesc('id')->first();
        if ($project && $project->customer_email) {
            $customer = User::where('email', $project->customer_email)->first();
            if ($customer && $customer->id !== $contract->owner_id) $approvers->push($customer);
        }

        Notification::send($approvers->unique('id'), $n);
    }

    public function update(Request $request, Contract $contract, ContractTimeLog $log): JsonResponse
    {
        if (!$this->ensureLogBelongsToContract($log, $contract)) {
            return $this->notFound();
        }

        if ($log->user_id !== $request->user()->id) {
            return $this->forbidden();
        }

        if (!$log->isPending()) {
            return $this->error('Можна редагувати тільки записи зі статусом pending_approval');
        }

        $data = $request->validate([
            'hours'       => 'sometimes|numeric|min:0.5|max:24',
            'description' => 'nullable|string|max:500',
            'logged_date' => 'sometimes|date|before_or_equal:today',
        ]);

        $log->update($data);
        return $this->success($this->serializeLog($log->fresh()));
    }

    public function destroy(Request $request, Contract $contract, ContractTimeLog $log): JsonResponse
    {
        if (!$this->ensureLogBelongsToContract($log, $contract)) {
            return $this->notFound();
        }

        if ($log->user_id !== $request->user()->id) {
            return $this->forbidden();
        }

        if (!$log->isPending()) {
            return $this->error('Можна видалити тільки запис зі статусом pending_approval');
        }

        $log->delete();
        return $this->success(null, 'Запис видалено');
    }

    /**
     * Approve a pending time log → runs BillingService (80/10/1.5/1/7.5 split).
     */
    public function approve(Request $request, Contract $contract, ContractTimeLog $log): JsonResponse
    {
        if (!$this->ensureLogBelongsToContract($log, $contract)) {
            return $this->notFound();
        }
        if (!$this->canApprove($contract, $request->user())) {
            return $this->forbidden('Підтверджувати може тільки власник проекту або замовник');
        }
        if (!$log->isPending()) {
            return $this->error('Запис уже оброблено (status=' . $log->status . ')');
        }

        try {
            $billing = DB::transaction(function () use ($log, $request) {
                // Row lock → the next concurrent approve for the same log
                // will block here and then re-read the already-approved status below.
                $fresh = ContractTimeLog::whereKey($log->id)->lockForUpdate()->first();
                if (!$fresh) {
                    throw new \RuntimeException('Time log vanished');
                }
                if (!$fresh->isPending()) {
                    throw new \RuntimeException('Запис уже оброблено (status=' . $fresh->status . ')');
                }

                $fresh->update([
                    'status'      => 'approved',
                    'approved_by' => $request->user()->id,
                    'approved_at' => now(),
                ]);

                return $this->billing->billTimeLog($fresh->fresh('contract'));
            });
        } catch (\Throwable $e) {
            return $this->error('Не вдалося провести платіж: ' . $e->getMessage());
        }

        // Refresh outer reference for notifications/response
        $log = $log->fresh();

        // Notify developer that hours are approved
        if ($log->user) {
            $log->user->notify(new TimeLogNotification($log, 'approved'));
        }

        // Notify referral chain beneficiaries (dev_recruiter / blogger / ambassador)
        foreach (['dev_recruiter', 'blogger', 'ambassador'] as $role) {
            $split = $billing['splits'][$role] ?? null;
            if (!$split || empty($split['user_id']) || !$split['amount']) continue;
            $payee = User::find($split['user_id']);
            if ($payee) {
                $payee->notify(new TimeLogNotification($log, 'referral_payout', [
                    'role'   => $role,
                    'amount' => $split['amount'],
                ]));
            }
        }

        return $this->success([
            'log'     => $this->serializeLog($log->fresh()),
            'billing' => $billing,
        ], 'Годину підтверджено, платіж розподілено');
    }

    /**
     * Reject a pending time log — no money moves.
     */
    public function reject(Request $request, Contract $contract, ContractTimeLog $log): JsonResponse
    {
        if (!$this->ensureLogBelongsToContract($log, $contract)) {
            return $this->notFound();
        }
        if (!$this->canApprove($contract, $request->user())) {
            return $this->forbidden();
        }
        if (!$log->isPending()) {
            return $this->error('Запис уже оброблено (status=' . $log->status . ')');
        }

        $data = $request->validate([
            'rejection_reason' => 'nullable|string|max:500',
        ]);

        $log->update([
            'status'           => 'rejected',
            'approved_by'      => $request->user()->id,
            'approved_at'      => now(),
            'rejection_reason' => $data['rejection_reason'] ?? null,
        ]);

        if ($log->user) {
            $log->user->notify(new TimeLogNotification($log->fresh(), 'rejected'));
        }

        return $this->success($this->serializeLog($log->fresh()), 'Запис відхилено');
    }
}
