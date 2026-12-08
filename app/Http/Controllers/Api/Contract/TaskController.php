<?php

namespace App\Http\Controllers\Api\Contract;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\TaskResource;
use App\Models\Contract;
use App\Models\ContractTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TaskController extends ApiController
{
    private function authorizeParticipant(Contract $contract): bool
    {
        $user = auth()->user();
        return (!$contract->trashed() || $contract->status === 'archived')
            && ($contract->owner_id === $user->id || $contract->developer_id === $user->id);
    }

    private function ensureTaskBelongsToContract(ContractTask $task, Contract $contract): bool
    {
        return $task->contract_id === $contract->id;
    }

    public function index(Contract $contract): JsonResponse
    {
        if (!$this->authorizeParticipant($contract)) {
            return $this->forbidden();
        }

        $tasks = $contract->tasks()->with('assignee.profile', 'creator.profile')->get();
        return $this->success(TaskResource::collection($tasks));
    }

    public function store(Request $request, Contract $contract): JsonResponse
    {
        if ($contract->owner_id !== $request->user()->id) {
            return $this->forbidden('Тільки власник може створювати задачі');
        }

        $data = $request->validate([
            'title'           => 'required|string|max:300',
            'description'     => 'nullable|string',
            'priority'        => 'nullable|in:low,medium,high,critical',
            'assigned_to'     => 'nullable|exists:users,id',
            'due_date'        => 'nullable|date',
            'estimated_hours' => 'nullable|numeric|min:0.5',
        ]);

        $task = DB::transaction(function () use ($request, $contract, $data) {
            $locked = Contract::lockForUpdate()->findOrFail($contract->id);
            abort_unless($locked->status === 'active', 409, 'This contract is not active.');

            return $locked->tasks()->create([
                ...$data,
                'created_by' => $request->user()->id,
                'sort_order' => $locked->tasks()->count(),
            ]);
        });

        return $this->created(new TaskResource($task));
    }

    public function show(Contract $contract, ContractTask $task): JsonResponse
    {
        if (!$this->authorizeParticipant($contract)) {
            return $this->forbidden();
        }

        if (!$this->ensureTaskBelongsToContract($task, $contract)) {
            return $this->notFound();
        }

        $task->setRelation('contract', $contract);
        $project = $contract->isActive() && $contract->contract_type === 'time_material'
            ? $contract->projectForRead() : null;
        $task->setRelation('timerProject', $project?->status === 'active'
            && ($task->timer_project_id === null || $task->timer_project_id === $project->id) ? $project : null);

        return $this->success(new TaskResource($task->load('assignee.profile', 'comments.author.profile')));
    }

    public function update(Request $request, Contract $contract, ContractTask $task): JsonResponse
    {
        if ($contract->owner_id !== $request->user()->id) {
            return $this->forbidden();
        }

        if (!$this->ensureTaskBelongsToContract($task, $contract)) {
            return $this->notFound();
        }

        $data = $request->validate([
            'title'           => 'sometimes|string|max:300',
            'description'     => 'nullable|string',
            'priority'        => 'nullable|in:low,medium,high,critical',
            'status'          => 'nullable|in:todo,in_progress,review,done,cancelled',
            'is_active'       => 'sometimes|boolean',
            'assigned_to'     => 'nullable|exists:users,id',
            'due_date'        => 'nullable|date',
            'estimated_hours' => 'nullable|numeric|between:0.5,9999.99',
        ]);

        $task = DB::transaction(function () use ($contract, $task, $data) {
            $lockedContract = Contract::lockForUpdate()->findOrFail($contract->id);
            abort_unless($lockedContract->status === 'active', 409, 'This contract is not active.');
            $locked = $lockedContract->tasks()->lockForUpdate()->findOrFail($task->id);
            if (array_key_exists('is_active', $data)) {
                if ($data['is_active']) {
                    abort_unless(in_array($locked->status, ['todo', 'in_progress'], true), 409);
                    $lockedContract->tasks()->where('status', 'in_progress')->whereKeyNot($locked->id)
                        ->update(['status' => 'todo']);
                    $data['status'] = 'in_progress';
                } elseif ($locked->status === 'in_progress') {
                    $data['status'] = 'todo';
                }
                unset($data['is_active']);
            }
            $locked->fill($data);
            if ($locked->timer_started_at && ($locked->isClosed() || $locked->isDirty('assigned_to'))) {
                $locked->finishTimer();
            }
            $locked->save();

            return $locked->refresh();
        });

        return $this->success(new TaskResource($task));
    }

    public function destroy(Request $request, Contract $contract, ContractTask $task): JsonResponse
    {
        if ($contract->owner_id !== $request->user()->id) {
            return $this->forbidden();
        }

        if (!$this->ensureTaskBelongsToContract($task, $contract)) {
            return $this->notFound();
        }

        DB::transaction(function () use ($contract, $task) {
            $locked = Contract::lockForUpdate()->findOrFail($contract->id);
            abort_unless($locked->status === 'active', 409, 'This contract is not active.');
            $locked->tasks()->findOrFail($task->id)->delete();
        });

        return $this->success(null, 'Задачу видалено');
    }

    public function markDone(Request $request, Contract $contract, ContractTask $task): JsonResponse
    {
        if (!$this->authorizeParticipant($contract)) {
            return $this->forbidden();
        }

        if (!$this->ensureTaskBelongsToContract($task, $contract)) {
            return $this->notFound();
        }

        $task = DB::transaction(function () use ($contract, $task) {
            $locked = Contract::lockForUpdate()->findOrFail($contract->id);
            abort_unless($locked->status === 'active', 409, 'This contract is not active.');
            $task = $locked->tasks()->lockForUpdate()->findOrFail($task->id);
            abort_if($task->status === 'cancelled', 409);
            if ($task->status !== 'done') {
                if ($task->timer_started_at) {
                    $task->finishTimer();
                }
                $task->markAsDone();
            }

            return $task;
        });

        return $this->success(new TaskResource($task), 'Задачу виконано');
    }

    public function reorder(Request $request, Contract $contract): JsonResponse
    {
        if ($contract->owner_id !== $request->user()->id) {
            return $this->forbidden();
        }

        $request->validate(['tasks' => 'required|array', 'tasks.*' => 'integer']);

        DB::transaction(function () use ($request, $contract) {
            $locked = Contract::lockForUpdate()->findOrFail($contract->id);
            abort_unless($locked->isActive(), 409, 'This contract is not active.');

            foreach ($request->tasks as $order => $taskId) {
                ContractTask::where('id', $taskId)
                    ->where('contract_id', $locked->id)
                    ->update(['sort_order' => $order]);
            }
        });

        return $this->success(null, 'Порядок оновлено');
    }
}
