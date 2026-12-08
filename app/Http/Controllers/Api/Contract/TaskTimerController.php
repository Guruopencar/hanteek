<?php

namespace App\Http\Controllers\Api\Contract;

use App\Http\Controllers\Api\ApiController;
use App\Models\Contract;
use App\Models\ContractTask;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TaskTimerController extends ApiController
{
    public function change(Request $request, int $project, int $contract, int $task, string $action): JsonResponse
    {
        return DB::transaction(function () use ($request, $project, $contract, $task, $action) {
            $project = Project::lockForUpdate()->findOrFail($project);
            $contract = Contract::lockForUpdate()->findOrFail($contract);
            if ($contract->developer_id !== $request->user()->id) {
                return $this->forbidden();
            }
            if ($contract->projectForRead()?->id !== $project->id) {
                return $this->notFound();
            }
            $task = $contract->tasks()->lockForUpdate()->findOrFail($task);
            if ($task->assigned_to !== null && $task->assigned_to !== $request->user()->id) {
                return $this->forbidden();
            }
            if ($project->status !== 'active' || !$contract->isActive()
                || $contract->contract_type !== 'time_material' || $task->isClosed()) {
                return $this->conflict('timer_unavailable');
            }
            if ($action === 'start') {
                if ($task->timer_started_at !== null) {
                    return $this->conflict('timer_already_running');
                }
                $task->timer_started_at = now();
                $task->timer_project_id = $project->id;
            } else {
                if ($task->timer_started_at === null) {
                    return $this->conflict('timer_not_running');
                }
                if ($task->timer_project_id !== $project->id) {
                    return $this->notFound();
                }
                $task->finishTimer();
            }
            $task->save();
            return $this->success();
        }, 3);
    }

    private function conflict(string $code): JsonResponse
    {
        return response()->json(['success' => false, 'code' => $code, 'message' => $code], 409);
    }
}
