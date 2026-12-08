<?php

namespace App\Http\Controllers\Api\Contract;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\TaskCommentResource;
use App\Models\Contract;
use App\Models\ContractTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TaskCommentController extends ApiController
{
    public function store(Request $request, Contract $contract, ContractTask $task): JsonResponse
    {
        $authorId = $request->user()->id;
        if ($authorId !== $contract->owner_id && $authorId !== $contract->developer_id) {
            return $this->forbidden();
        }
        if ($task->contract_id !== $contract->id) {
            return $this->notFound();
        }

        $data = $request->validate([
            'body' => 'required|string|max:5000',
            'parent_id' => 'nullable|integer',
            'file' => 'prohibited',
        ]);

        $comment = DB::transaction(function () use ($contract, $task, $authorId, $data) {
            $lockedContract = Contract::lockForUpdate()->findOrFail($contract->id);
            abort_unless($lockedContract->isActive(), 409, 'This contract is not active.');
            $lockedTask = $lockedContract->tasks()->lockForUpdate()->findOrFail($task->id);

            if (isset($data['parent_id']) && !$lockedTask->comments()
                ->whereKey($data['parent_id'])->whereNull('parent_id')->exists()) {
                throw ValidationException::withMessages([
                    'parent_id' => 'The reply must reference a top-level comment on this task.',
                ]);
            }

            return $lockedTask->comments()->create([
                'author_id' => $authorId,
                'body' => $data['body'],
                'parent_id' => $data['parent_id'] ?? null,
            ]);
        });

        return $this->created(new TaskCommentResource($comment->load('author.profile')));
    }
}
