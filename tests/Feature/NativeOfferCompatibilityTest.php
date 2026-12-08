<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Conversation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NativeOfferCompatibilityTest extends TestCase
{
    use DatabaseTransactions;

    public function test_owner_can_read_and_edit_unsigned_terms_and_both_participants_can_read_the_file(): void
    {
        [$owner, $developer, , $offer] = $this->directOffer();
        $info = "/api/v1/offers/{$offer->id}/information";
        $headers = ['Accept-Language' => 'en'];

        Sanctum::actingAs($owner);
        $this->getJson("$info?tab=agreement", $headers)->assertOk()
            ->assertJsonPath('data.can_accept', true)
            ->assertJsonPath('data.can_decline', true)
            ->assertJsonFragment(['type' => 'button', 'title' => 'Edit']);
        $this->getJson("$info?tab=documentation", $headers)->assertOk()
            ->assertJsonFragment(['type' => 'file', 'url' => $offer->document_url]);

        $this->postJson("/api/v1/offers/{$offer->id}/accept")->assertOk();
        $this->getJson("$info?tab=agreement", $headers)->assertOk()
            ->assertJsonPath('data.can_accept', false)
            ->assertJsonMissing(['type' => 'button', 'title' => 'Edit']);

        Sanctum::actingAs($developer);
        $this->getJson("$info?tab=agreement", $headers)->assertOk()
            ->assertJsonPath('data.can_accept', true)
            ->assertJsonPath('data.can_decline', true)
            ->assertJsonMissing(['type' => 'button', 'title' => 'Edit']);
        $this->getJson("$info?tab=documentation", $headers)->assertOk()
            ->assertJsonFragment(['type' => 'file', 'url' => $offer->document_url]);
    }

    public function test_owner_retries_are_idempotent_and_developer_acceptance_exposes_project_and_chat(): void
    {
        [$owner, $developer, $project, $offer, $chat] = $this->directOffer();
        $accept = "/api/v1/offers/{$offer->id}/accept";
        $info = "/api/v1/offers/{$offer->id}/information?tab=agreement";

        Sanctum::actingAs($owner);
        $this->postJson($accept)->assertOk()->assertJsonPath('data', null);
        $this->postJson($accept)->assertOk()->assertJsonPath('data', null);
        $afterOwnerAccept = $offer->fresh();
        $this->assertNotNull($afterOwnerAccept->owner_signed_at);
        $this->assertNull($afterOwnerAccept->developer_signed_at);
        $this->assertSame('pending_signature', $afterOwnerAccept->status);

        Sanctum::actingAs($developer);
        $this->getJson('/api/v1/me/offers?status=unconfirmed')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $offer->id)
            ->assertJsonPath('data.0.project_id', $project->id);
        $this->postJson($accept)->assertOk()->assertJsonPath('data', null);
        $this->postJson($accept)->assertConflict()->assertJsonPath('code', 'offer_not_pending');
        $this->getJson('/api/v1/me/offers?status=unconfirmed')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/me/offers?status=confirmed')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.contract.id', $offer->id)
            ->assertJsonPath('data.0.contract.status', 'active')
            ->assertJsonPath('data.0.contract.project_id', $project->id)
            ->assertJsonPath('data.0.contract.conversation_id', $chat->id);
        $this->getJson($info)->assertOk()
            ->assertJsonPath('data.can_accept', false)
            ->assertJsonPath('data.can_decline', false);

        Sanctum::actingAs($owner);
        $this->postJson($accept)->assertOk()->assertJsonPath('data', null);
        $this->getJson($info)->assertOk()
            ->assertJsonPath('data.can_accept', false)
            ->assertJsonPath('data.can_decline', false);
    }

    public function test_nonparticipant_cannot_read_or_decide_an_offer(): void
    {
        [, , , $offer] = $this->directOffer();
        Sanctum::actingAs($this->user('programmer'));
        $base = "/api/v1/offers/{$offer->id}";

        $this->assertContains($this->getJson("$base/information?tab=agreement")->status(), [403, 404]);
        $this->assertContains($this->postJson("$base/accept")->status(), [403, 404]);
        $this->assertContains($this->deleteJson($base)->status(), [403, 404]);
        $this->assertDatabaseHas('contracts', [
            'id' => $offer->id,
            'status' => 'pending_signature',
            'owner_signed_at' => null,
            'developer_signed_at' => null,
        ]);
    }

    public function test_owner_can_page_a_developers_active_and_archived_contracts(): void
    {
        [$owner, $developer, $project, $offer, $chat] = $this->directOffer();
        $offer->update(['status' => 'active']);
        $otherOwner = $this->user('project_owner');
        $details = [
            'owner_id' => $owner->id, 'developer_id' => $developer->id, 'project_id' => $project->id,
            'title' => 'Project work', 'status' => 'completed',
        ];
        for ($index = 0; $index < 25; $index++) {
            Contract::create($details);
        }
        $archive = Contract::create(array_replace($details, ['status' => 'archived']));
        $archive->delete();
        $foreign = Contract::create(array_replace($details, ['owner_id' => $otherOwner->id, 'project_id' => null]));

        Sanctum::actingAs($owner);
        $url = "/api/v1/developers/{$developer->id}/contracts";
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 26)->assertJsonCount(25, 'data')
            ->assertJsonPath('meta.last_page', 2);
        $this->getJson("$url?archived=0&page=2")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $offer->id)->assertJsonPath('data.0.project_id', $project->id)
            ->assertJsonPath('data.0.conversation_id', $chat->id);
        $this->getJson("$url?archived=1")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $archive->id);

        Sanctum::actingAs($otherOwner);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $foreign->id);
        $this->getJson("$url?archived=1")->assertOk()->assertJsonCount(0, 'data');
    }

    private function directOffer(): array
    {
        $owner = $this->user('project_owner');
        $developer = $this->user('programmer');
        $project = Project::create(['owner_id' => $owner->id, 'title' => 'Project with a direct contract']);
        $offer = Contract::create([
            'owner_id' => $owner->id,
            'developer_id' => $developer->id,
            'project_id' => $project->id,
            'title' => 'Native app contract',
            'status' => 'pending_signature',
            'contract_type' => 'time_material',
            'hourly_rate' => 45,
            'document_url' => 'https://example.test/terms.pdf',
        ]);
        $chat = Conversation::create([
            'contract_id' => $offer->id,
            'participant_1' => $owner->id,
            'participant_2' => $developer->id,
        ]);

        return [$owner, $developer, $project, $offer, $chat];
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'referral_code' => Str::random(10)]);
    }
}
