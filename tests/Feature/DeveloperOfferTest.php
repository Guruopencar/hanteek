<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeveloperOfferTest extends TestCase
{
    use DatabaseTransactions;

    public function test_lists_only_the_developers_own_linked_offers_in_the_requested_state(): void
    {
        $owner = $this->user('project_owner');
        $developer = $this->user('programmer');
        $other = $this->user('programmer');
        [$waiting, $project] = $this->offer($owner, $developer);
        $vacancy = $project->vacancies()->create([
            'owner_id' => $owner->id,
            'title' => 'Project vacancy',
            'description' => 'Vacancy description',
        ]);
        $waiting->update(['vacancy_id' => $vacancy->id]);
        [$signed, $signedProject] = $this->offer($owner, $developer, [
            'developer_signed_at' => now(), 'status' => 'active',
        ]);
        $this->offer($owner, $other);
        $this->offer($owner, $developer, ['owner_signed_at' => null]);
        $this->offer($owner, $developer, ['owner_signed_at' => null, 'status' => 'active']);
        $this->offer($owner, $developer, ['status' => 'cancelled']);
        [, $unlinkedProject] = $this->offer($owner, $developer);
        $unlinkedProject->update(['contract_id' => null]);

        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/me/offers?status=unconfirmed')->assertForbidden();

        Sanctum::actingAs($developer);
        $this->getJson('/api/v1/me/offers?status=invalid')->assertUnprocessable();
        $this->getJson('/api/v1/me/offers?status=unconfirmed')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $waiting->id)
            ->assertJsonPath('data.0.project_id', $project->id)
            ->assertJsonPath('data.0.awaiting_other_party', false)
            ->assertJsonPath('data.0.developer.id', $developer->id)
            ->assertJsonPath('data.0.developer.name', $developer->name)
            ->assertJsonPath('data.0.vacancy.id', $vacancy->id)
            ->assertJsonPath('data.0.vacancy.owner_name', $owner->name)
            ->assertJsonPath('data.0.contract', null);
        $this->getJson('/api/v1/me/offers?status=confirmed')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.contract_id', $signed->id)
            ->assertJsonPath('data.0.contract.id', $signed->id)
            ->assertJsonPath('data.0.contract.project_id', $signedProject->id)
            ->assertJsonPath('data.0.contract.status', 'active');
    }

    public function test_only_the_invited_developer_can_accept_an_owner_signed_offer_and_open_a_task(): void
    {
        $owner = $this->user('project_owner');
        $developer = $this->user('programmer');
        $other = $this->user('programmer');
        [$offer, $project] = $this->offer($owner, $developer);
        [$unsigned] = $this->offer($owner, $developer, ['owner_signed_at' => null]);
        $task = $offer->tasks()->create(['created_by' => $owner->id, 'title' => 'First task']);

        Sanctum::actingAs($other);
        $this->postJson("/api/v1/offers/{$offer->id}/accept")->assertNotFound();

        Sanctum::actingAs($developer);
        $this->postJson("/api/v1/offers/{$unsigned->id}/accept")->assertConflict();
        $this->postJson("/api/v1/offers/{$offer->id}/accept")->assertOk()->assertJsonPath('data', null);
        $this->postJson("/api/v1/offers/{$offer->id}/accept")->assertConflict();
        $this->postJson("/api/v1/contracts/{$offer->id}/sign")->assertBadRequest();

        $this->getJson('/api/v1/me/offers?status=unconfirmed')->assertOk()->assertJsonCount(0, 'data');
        $confirmed = $this->getJson('/api/v1/me/offers?status=confirmed')->assertOk()
            ->assertJsonPath('data.0.contract.status', 'active')
            ->assertJsonPath('data.0.contract.project_id', $project->id)
            ->assertJsonPath('data.0.contract.is_fully_signed', true);
        $id = $confirmed->json('data.0.contract.id');
        $this->getJson("/api/v1/contracts/{$id}/tasks/{$task->id}")->assertOk()
            ->assertJsonPath('data.id', $task->id);
    }

    public function test_decline_cancels_only_pending_offers_and_legacy_sign_cannot_reactivate_them(): void
    {
        $owner = $this->user('project_owner');
        $developer = $this->user('programmer');
        $other = $this->user('programmer');
        [$offer] = $this->offer($owner, $developer);
        [$active] = $this->offer($owner, $developer, [
            'developer_signed_at' => now(), 'status' => 'active',
        ]);

        Sanctum::actingAs($other);
        $this->deleteJson("/api/v1/offers/{$offer->id}")->assertNotFound();

        Sanctum::actingAs($developer);
        $this->deleteJson("/api/v1/offers/{$active->id}")->assertConflict();
        $this->deleteJson("/api/v1/offers/{$offer->id}")->assertOk()->assertJsonPath('data', null);
        $this->deleteJson("/api/v1/offers/{$offer->id}")->assertConflict()->assertJsonPath('code', 'offer_not_pending');
        $this->postJson("/api/v1/contracts/{$offer->id}/sign")->assertBadRequest();
        $this->assertDatabaseHas('contracts', ['id' => $offer->id, 'status' => 'cancelled', 'developer_signed_at' => null]);
        $this->getJson('/api/v1/me/offers?status=unconfirmed')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_existing_sign_route_still_activates_an_agreement_signed_by_both_participants(): void
    {
        $owner = $this->user('project_owner');
        $developer = $this->user('programmer');
        [$contract] = $this->offer($owner, $developer, ['owner_signed_at' => null]);
        $sign = "/api/v1/contracts/{$contract->id}/sign";

        Sanctum::actingAs($developer);
        $this->postJson($sign)->assertOk()->assertJsonPath('data.status', 'pending_signature');
        Sanctum::actingAs($owner);
        $this->postJson($sign)->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.is_fully_signed', true);
    }

    public function test_assigned_developer_can_read_actual_terms_before_deciding(): void
    {
        $owner = $this->user('project_owner');
        $developer = $this->user('programmer');
        [$offer, $project] = $this->offer($owner, $developer, [
            'document_url' => 'https://example.test/agreement.pdf',
        ]);
        $vacancy = $project->vacancies()->create([
            'owner_id' => $owner->id, 'title' => 'iOS Engineer', 'description' => 'Build the app',
        ]);
        $offer->update(['vacancy_id' => $vacancy->id]);
        $url = "/api/v1/offers/{$offer->id}/information?tab=";

        Sanctum::actingAs($this->user('programmer'));
        $this->getJson($url . 'agreement')->assertNotFound();
        Sanctum::actingAs($developer);
        $this->getJson($url . 'invalid')->assertUnprocessable();
        $this->getJson($url . 'agreement', ['Accept-Language' => 'en'])->assertOk()
            ->assertJsonPath('data.sections.0.title', 'Agreement')
            ->assertJsonFragment(['label' => 'Hourly rate', 'value' => '45.00 USD'])
            ->assertJsonPath('data.can_accept', true)->assertJsonPath('data.can_decline', true);
        $this->getJson($url . 'vacancy')->assertOk()->assertJsonFragment(['value' => 'iOS Engineer']);
        $this->getJson($url . 'documentation')->assertOk()
            ->assertJsonPath('data.sections.0.rows.0.url', $offer->document_url);
        $this->getJson($url . 'resume')->assertOk()->assertJsonCount(0, 'data.sections');
        $developer->developerResume()->create(['position' => 'Engineer', 'is_published' => true]);
        $this->getJson($url . 'resume')->assertOk()->assertJsonFragment(['value' => 'Engineer']);

        $this->postJson("/api/v1/offers/{$offer->id}/accept")->assertOk();
        $this->getJson($url . 'agreement')->assertOk()
            ->assertJsonPath('data.can_accept', false)->assertJsonPath('data.can_decline', false);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'referral_code' => Str::random(10)]);
    }

    private function offer(User $owner, User $developer, array $overrides = []): array
    {
        $contract = Contract::create(array_replace([
            'owner_id' => $owner->id,
            'developer_id' => $developer->id,
            'title' => 'Developer agreement',
            'status' => 'pending_signature',
            'owner_signed_at' => now(),
            'contract_type' => 'time_material',
            'hourly_rate' => 45,
        ], $overrides));
        $project = Project::create([
            'owner_id' => $owner->id,
            'contract_id' => $contract->id,
            'title' => 'Linked project',
        ]);

        return [$contract, $project];
    }
}
