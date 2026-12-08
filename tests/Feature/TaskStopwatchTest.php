<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaskStopwatchTest extends TestCase
{
    use DatabaseTransactions;

    public function test_stopwatch_accumulates_only_running_intervals_without_creating_a_time_log(): void
    {
        [, $developer, $contract, $project, $task] = $this->createHourlyTask();
        Sanctum::actingAs($developer);
        $this->freezeSecond();
        $timer = "/api/v1/projects/{$project->id}/contracts/{$contract->id}/tasks/{$task->id}/timer";
        $detail = "/api/v1/contracts/{$contract->id}/tasks/{$task->id}";

        $this->getJson($detail)->assertOk()
            ->assertJsonPath('data.timer.logged_seconds', 0)
            ->assertJsonPath('data.timer.is_running', false);
        $this->postJson("$timer/stop")->assertConflict()->assertJsonPath('code', 'timer_not_running');

        $this->postJson("$timer/start")->assertOk();
        $this->travel(13)->seconds();
        $this->postJson("$timer/start")->assertConflict()->assertJsonPath('code', 'timer_already_running');
        $this->getJson($detail)->assertOk()
            ->assertJsonPath('data.timer.logged_seconds', 13)
            ->assertJsonPath('data.timer.is_running', true);

        $this->travel(7)->seconds();
        $this->postJson("$timer/stop")->assertOk();
        $this->travel(60)->seconds();
        $this->postJson("$timer/stop")->assertConflict()->assertJsonPath('code', 'timer_not_running');
        $this->getJson($detail)->assertOk()
            ->assertJsonPath('data.timer.logged_seconds', 20)
            ->assertJsonPath('data.timer.is_running', false);

        $this->postJson("$timer/start")->assertOk();
        $this->travel(9)->seconds();
        $this->postJson("$timer/stop")->assertOk();
        $this->getJson($detail)->assertOk()
            ->assertJsonPath('data.timer.logged_seconds', 29)
            ->assertJsonPath('data.timer.is_running', false);
        $this->assertFalse($contract->timeLogs()->exists());
    }

    public function test_stopwatch_enforces_developer_assignment_and_project_contract_task_linkage(): void
    {
        [$owner, $developer, $contract, $project, $task] = $this->createHourlyTask();
        $otherDeveloper = $this->createUser('programmer');
        $unlinkedProject = Project::create(['owner_id' => $owner->id, 'title' => 'Unlinked project']);
        $timer = "/api/v1/projects/{$project->id}/contracts/{$contract->id}/tasks/{$task->id}/timer";

        Sanctum::actingAs($otherDeveloper);
        $this->postJson("$timer/start")->assertForbidden();
        Sanctum::actingAs($owner);
        $this->postJson("$timer/start")->assertForbidden();

        Sanctum::actingAs($developer);
        $this->postJson("/api/v1/projects/{$unlinkedProject->id}/contracts/{$contract->id}/tasks/{$task->id}/timer/start")
            ->assertNotFound();
        $otherContract = Contract::create([
            'owner_id' => $owner->id,
            'developer_id' => $developer->id,
            'title' => 'Other contract',
        ]);
        $otherTask = $otherContract->tasks()->create(['created_by' => $owner->id, 'title' => 'Other task']);
        $this->postJson("/api/v1/projects/{$project->id}/contracts/{$contract->id}/tasks/{$otherTask->id}/timer/start")
            ->assertNotFound();

        $task->update(['assigned_to' => $otherDeveloper->id]);
        $this->postJson("$timer/start")->assertForbidden();
        $this->assertNull($task->fresh()->timer_started_at);

        $task->update(['assigned_to' => null]);
        $this->postJson("$timer/start")->assertOk();
    }

    public function test_completing_the_contract_stops_an_in_progress_timer_at_the_completion_time(): void
    {
        [$owner, $developer, $contract, $project, $task] = $this->createHourlyTask();
        $this->freezeSecond();
        $timer = "/api/v1/projects/{$project->id}/contracts/{$contract->id}/tasks/{$task->id}/timer";
        $detail = "/api/v1/contracts/{$contract->id}/tasks/{$task->id}";

        Sanctum::actingAs($developer);
        $this->postJson("$timer/start")->assertOk();
        $this->travel(31)->seconds();

        Sanctum::actingAs($owner);
        $this->postJson("/api/v1/contracts/{$contract->id}/complete")->assertOk();
        $this->travel(30)->seconds();

        Sanctum::actingAs($developer);
        $this->postJson("$timer/start")->assertConflict()->assertJsonPath('code', 'timer_unavailable');
        $this->postJson("$timer/stop")->assertConflict()->assertJsonPath('code', 'timer_unavailable');
        $this->getJson($detail)->assertOk()->assertJsonPath('data.timer', null);
        $this->assertDatabaseHas('contract_tasks', [
            'id' => $task->id,
            'timer_started_at' => null,
            'timer_seconds' => 31,
        ]);
        $this->assertFalse($contract->timeLogs()->exists());
    }

    public function test_project_archive_stops_the_clock_and_restore_preserves_recorded_seconds(): void
    {
        [$owner, $developer, $contract, $project, $task] = $this->createHourlyTask();
        $timer = "/api/v1/projects/{$project->id}/contracts/{$contract->id}/tasks/{$task->id}/timer";
        $this->freezeSecond();
        Sanctum::actingAs($developer);
        $this->postJson("$timer/start")->assertOk();
        $this->travel(11)->seconds();

        Sanctum::actingAs($owner);
        $this->postJson("/api/v1/projects/{$project->id}/archive")->assertOk();
        $this->travel(50)->seconds();
        $this->postJson("/api/v1/projects/{$project->id}/restore")->assertOk();
        Sanctum::actingAs($developer);
        $this->getJson("/api/v1/contracts/{$contract->id}/tasks/{$task->id}")->assertOk()
            ->assertJsonPath('data.timer.logged_seconds', 11)
            ->assertJsonPath('data.timer.is_running', false);
        $this->postJson("$timer/start")->assertOk();
        $this->travel(5)->seconds();
        $this->postJson("/api/v1/contracts/{$contract->id}/tasks/{$task->id}/done")->assertOk();
        $this->assertSame(16, $task->fresh()->timer_seconds);
        $this->assertNull($task->fresh()->timer_started_at);
        $this->assertFalse($contract->timeLogs()->exists());
    }

    private function createHourlyTask(): array
    {
        $owner = $this->createUser('project_owner');
        $developer = $this->createUser('programmer');
        $contract = Contract::create([
            'owner_id' => $owner->id,
            'developer_id' => $developer->id,
            'title' => 'Hourly contract',
            'contract_type' => 'time_material',
            'hourly_rate' => 45,
            'status' => 'active',
        ]);
        $project = Project::create([
            'owner_id' => $owner->id,
            'contract_id' => $contract->id,
            'title' => 'Timer project',
            'status' => 'active',
        ]);
        $task = $contract->tasks()->create([
            'created_by' => $owner->id,
            'assigned_to' => $developer->id,
            'title' => 'Timed task',
        ]);

        return [$owner, $developer, $contract, $project, $task];
    }

    private function createUser(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'referral_code' => Str::random(10),
        ]);
    }
}
