<?php

namespace App\Http\Controllers\Api\Contract;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\ContractResource;
use App\Models\Contract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeveloperOfferController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $developer = $request->user();
        abort_unless($developer->isProgrammer(), 403);

        $status = $request->validate(['status' => 'required|in:confirmed,unconfirmed'])['status'];
        $confirmed = $status === 'confirmed';
        $offers = Contract::where('developer_id', $developer->id)
            ->whereColumn('owner_id', '<>', 'developer_id')
            ->withProjectId()
            ->whereNotNull('owner_signed_at')
            ->with(['owner.profile', 'developer.profile', 'developer.developerResume', 'vacancy', 'conversation']);

        if ($confirmed) {
            $offers->whereIn('status', ['active', 'completed'])->whereNotNull('developer_signed_at');
        } else {
            $offers->hasLinkedProject()->where('status', 'pending_signature')->whereNull('developer_signed_at');
        }

        return $this->success($offers->latest('id')->get()->filter(
            fn (Contract $offer) => $offer->projectForRead() !== null
        )->values()->map(
            fn (Contract $offer) => $this->offerData($offer, $request, $confirmed)
        ));
    }

    private function offerData(Contract $offer, Request $request, bool $confirmed): array
    {
        $projectId = $offer->projectForRead()->id;
        $developer = $offer->developer;
        $vacancy = $offer->vacancy;
        $vacancyMatches = $vacancy && $offer->owner
            && $vacancy->owner_id === $offer->owner_id
            && $vacancy->project_id === $projectId;
        $contract = $confirmed ? (new ContractResource($offer))->resolve($request) : null;
        if ($contract !== null) {
            $conversation = $offer->conversation;
            if ($conversation && in_array($request->user()->id, [$conversation->participant_1, $conversation->participant_2], true)) {
                $contract['conversation_id'] = $conversation->id;
            }
            $contract['project_id'] = (int) $projectId;
            $contract['performer_name'] = $developer->full_name;
            $contract['performer_avatar_url'] = $developer->profile?->avatar;
            $contract['estimate_hours'] = (int) $offer->estimated_hours;
            $contract['tracked_seconds'] = (int) round($contract['total_logged_hours'] * 3600);
        }

        return [
            'id' => $offer->id,
            'title' => $offer->title,
            'project_id' => $projectId,
            'awaiting_other_party' => false,
            'developer' => [
                'id' => $developer->id,
                'name' => $developer->full_name,
                'avatar_url' => $developer->profile?->avatar,
                'position' => $developer->developerResume?->position,
            ],
            'vacancy' => $vacancyMatches ? [
                'id' => $vacancy->id,
                'project_id' => $vacancy->project_id,
                'title' => $vacancy->title,
                'description' => $vacancy->description,
                'owner_name' => $offer->owner->full_name,
                'owner_avatar' => $offer->owner->profile?->avatar,
            ] : null,
            'contract_id' => $confirmed ? $offer->id : null,
            'contract' => $contract,
        ];
    }
}
