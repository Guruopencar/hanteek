<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaskCommentTest extends TestCase
{
    use DatabaseTransactions;

    public function test_participants_can_read_a_comment_and_its_reply_on_the_task(): void
    {
        [$owner, $developer, $contract] = $this->contractWithParticipants();
        $detail = $this->taskPath($contract);

        Sanctum::actingAs($owner);
        $commentId = $this->postJson($detail.'/comments', ['body' => "  Please check\nthis detail.  "])
            ->assertCreated()
            ->assertJsonPath('data.author_name', $owner->name)
            ->assertJsonPath('data.body', "Please check\nthis detail.")
            ->assertJsonPath('data.parent_id', null)
            ->json('data.id');

        Sanctum::actingAs($developer);
        $replyId = $this->postJson($detail.'/comments', ['body' => 'Checked.', 'parent_id' => $commentId])
            ->assertCreated()
            ->assertJsonPath('data.author_name', $developer->name)
            ->assertJsonPath('data.parent_id', $commentId)
            ->json('data.id');

        $this->getJson($detail)->assertOk()
            ->assertJsonCount(2, 'data.comments')
            ->assertJsonPath('data.comments.0.id', $commentId)
            ->assertJsonPath('data.comments.1.id', $replyId)
            ->assertJsonPath('data.comments.1.parent_id', $commentId);
    }

    public function test_comment_validation_requires_text_and_limits_replies_to_one_level(): void
    {
        [$owner, , $contract] = $this->contractWithParticipants();
        Sanctum::actingAs($owner);
        $detail = $this->taskPath($contract);
        $comment = $detail.'/comments';

        $this->postJson($comment, ['body' => " \n "])->assertUnprocessable()->assertJsonValidationErrors('body');
        $parentId = $this->postJson($comment, ['body' => 'One'])->assertCreated()->json('data.id');
        $replyId = $this->postJson($comment, ['body' => 'Two', 'parent_id' => $parentId])
            ->assertCreated()->json('data.id');
        $this->postJson($comment, ['body' => 'Three', 'parent_id' => $replyId])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
        $this->getJson($detail)->assertOk()->assertJsonCount(2, 'data.comments');
    }

    public function test_completed_contract_preserves_comments_without_accepting_new_ones(): void
    {
        [$owner, $developer, $contract] = $this->contractWithParticipants();
        $detail = $this->taskPath($contract);
        Sanctum::actingAs($owner);
        $this->postJson($detail.'/comments', ['body' => 'Please keep this note.'])->assertCreated();
        $contract->update(['status' => 'completed']);

        Sanctum::actingAs($developer);
        $this->postJson($detail.'/comments', ['body' => 'Follow-up'])->assertConflict();
        $this->getJson($detail)->assertOk()->assertJsonCount(1, 'data.comments');
    }

    public function test_task_comments_use_the_task_participant_scope(): void
    {
        [, , $contract] = $this->contractWithParticipants();
        $detail = $this->taskPath($contract);
        Sanctum::actingAs($this->user('programmer'));

        $this->getJson($detail)->assertForbidden();
        $this->postJson($detail.'/comments', ['body' => 'A note'])->assertForbidden();
    }

    private function contractWithParticipants(): array
    {
        $owner = $this->user('project_owner');
        $developer = $this->user('programmer');
        $contract = Contract::create([
            'owner_id' => $owner->id,
            'developer_id' => $developer->id,
            'title' => 'Test contract',
            'status' => 'active',
        ]);
        $contract->tasks()->create(['created_by' => $owner->id, 'title' => 'Review brief']);

        return [$owner, $developer, $contract];
    }

    private function taskPath(Contract $contract): string
    {
        $taskId = $contract->tasks()->firstOrFail()->id;

        return "/api/v1/contracts/{$contract->id}/tasks/{$taskId}";
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'referral_code' => Str::random(10)]);
    }
}
