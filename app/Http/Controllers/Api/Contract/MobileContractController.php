<?php

namespace App\Http\Controllers\Api\Contract;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\ContractResource;
use App\Http\Resources\OfferInformationResource;
use App\Models\Contract;
use App\Models\Project;
use App\Models\User;
use App\Services\ContractService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MobileContractController extends ApiController
{
    public function __construct(private ContractService $contracts) {}

    public function developers(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'project_owner', 403);

        $developers = User::with(['profile', 'developerResume'])
            ->where('role', 'programmer')
            ->where('is_active', true)
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(25);

        return response()->json([
            'success' => true,
            'data' => $developers->getCollection()->map(fn (User $user) => $this->developer($user)),
            'meta' => ['current_page' => $developers->currentPage(), 'last_page' => $developers->lastPage()],
        ]);
    }

    public function relatedDevelopers(Request $request): JsonResponse
    {
        $owner = $request->user()->id;
        $developers = User::with(['profile', 'developerResume'])
            ->whereHas('contractsAsDeveloper', fn (Builder $query) => $query->where('owner_id', $owner))
            ->withCount(['contractsAsDeveloper as pending_offers' => fn (Builder $query) =>
                $query->where('owner_id', $owner)->where('status', 'pending_signature')])
            ->orderBy('name')->orderBy('id')->paginate(25);

        return response()->json([
            'success' => true,
            'data' => $developers->getCollection()->map(fn (User $developer) => [
                ...$this->developer($developer),
                'has_new_contracts' => $developer->pending_offers > 0,
            ]),
            'meta' => ['current_page' => $developers->currentPage(), 'last_page' => $developers->lastPage()],
        ]);
    }

    public function developerDetail(Request $request, User $developer): JsonResponse
    {
        $owner = $request->user()->id;
        $contracts = $developer->contractsAsDeveloper()->where('owner_id', $owner);
        abort_unless((clone $contracts)->exists(), 404);
        $profile = $developer->profile;
        $conversation = $developer->contractsAsDeveloper()->where('owner_id', $owner)
            ->with('conversation')->latest('id')->first()?->conversation;

        return $this->success([
            ...$this->developer($developer),
            'role' => 'developer',
            'description' => $profile?->bio,
            'rating' => $profile?->average_rating ?? 0,
            'contracts_count' => (clone $contracts)->whereIn('status', ['active', 'completed'])->count(),
            'new_contracts_count' => $contracts->where('status', 'pending_signature')->count(),
            'conversation_id' => $conversation && in_array($owner, [$conversation->participant_1, $conversation->participant_2], true)
                ? $conversation->id : 0,
        ]);
    }

    public function developerContracts(Request $request, User $developer): JsonResponse
    {
        $ownerId = $request->user()->id;
        $archived = $request->boolean('archived');
        $contracts = $developer->contractsAsDeveloper()->where('owner_id', $ownerId)
            ->when($archived, fn ($query) => $query->withTrashed())
            ->whereIn('status', $archived ? ['archived'] : ['active', 'completed'])
            ->withProjectId()
            ->with(['developer.profile', 'conversation' => fn ($query) =>
                $query->where(fn ($participants) => $participants
                    ->where('participant_1', $ownerId)->orWhere('participant_2', $ownerId))])
            ->latest('id')->paginate(25);

        return $this->paginated($contracts, ContractResource::class);
    }

    public function developerOffers(Request $request, User $developer): JsonResponse
    {
        $confirmed = $request->boolean('confirmed');
        $query = Contract::query()->where('owner_id', $request->user()->id)->where('developer_id', $developer->id)
            ->whereIn('status', $confirmed ? ['active', 'completed'] : ['pending_signature']);

        return $this->offers($query, $request);
    }

    public function form(): JsonResponse
    {
        return $this->success($this->fields());
    }

    public function create(Request $request, Project $project): JsonResponse
    {
        $owner = $request->user();
        abort_unless($owner->role === 'project_owner' && $project->owner_id === $owner->id, 403);
        abort_if($project->status !== 'active', 409, 'This project is closed.');

        $validated = $request->validate([
            'developer_id' => ['required', 'integer', Rule::exists('users', 'id')->where(
                fn ($query) => $query->where('role', 'programmer')->where('is_active', true)->whereNull('deleted_at')
            )],
        ]);
        abort_if((int) $validated['developer_id'] === $owner->id, 422);
        $terms = $this->terms($request);
        $contract = DB::transaction(fn () => $this->contracts->create($owner, [
            ...$terms, ...$validated, 'type' => 'agreement', 'project_id' => $project->id,
        ]));

        return $this->created(new ContractResource($contract));
    }

    public function projectOffers(Request $request, Project $project): JsonResponse
    {
        abort_unless($project->owner_id === $request->user()->id, 403);

        return $this->offers($this->scopedToProject($project)
            ->where('status', 'pending_signature'), $request);
    }

    public function accept(Request $request, Contract $contract): JsonResponse
    {
        return $this->decide($request, $contract, true);
    }

    public function decline(Request $request, Contract $contract): JsonResponse
    {
        return $this->decide($request, $contract, false);
    }

    private function decide(Request $request, Contract $contract, bool $accept): JsonResponse
    {
        $user = $request->user();
        abort_unless(in_array($user->id, [$contract->owner_id, $contract->developer_id], true), 404);

        return DB::transaction(function () use ($contract, $user, $accept) {
            $locked = Contract::lockForUpdate()->findOrFail($contract->id);
            $owner = $locked->owner_id === $user->id;
            if ($owner) {
                if ($accept && $locked->isSignedByOwner() && in_array($locked->status, ['pending_signature', 'active'], true)) {
                    return $this->success();
                }
                if (!$accept && $locked->status === 'cancelled') {
                    return $this->success();
                }
            } else {
                abort_unless($user->isProgrammer() && $locked->developer_id === $user->id, 404);
                abort_unless($locked->linkedProjects(lock: true)->count() === 1, 404);
            }
            if ($locked->status !== 'pending_signature' || (!$owner && (!$locked->isSignedByOwner() || $locked->isSignedByDeveloper()))) {
                return response()->json([
                    'success' => false, 'message' => 'Пропозиція вже не очікує на рішення',
                    'code' => 'offer_not_pending', 'errors' => [],
                ], 409);
            }
            if ($accept) {
                $result = $this->contracts->sign($locked, $user);
                if (!$result['success']) {
                    return $this->error($result['message'], 409);
                }
            } else {
                $locked->update(['status' => 'cancelled']);
            }
            return $this->success();
        }, 3);
    }

    public function offerInfo(Request $request, Contract $contract): JsonResponse
    {
        abort_unless(in_array($request->user()->id, [$contract->owner_id, $contract->developer_id], true), 404);

        return $this->information($request, $contract);
    }

    public function contractInfo(Request $request, Project $project, int $contract): JsonResponse
    {
        $record = $this->scopedToProject($project)->withTrashed()->findOrFail($contract);
        $this->authorizeParticipant($request, $record);
        abort_unless(!$record->trashed() || $record->status === 'archived', 404);

        return $this->information($request, $record);
    }

    public function offerClauses(Request $request, Contract $contract): JsonResponse
    {
        abort_unless($contract->owner_id === $request->user()->id, 403);

        return $this->clauses($contract);
    }

    public function contractClauses(Request $request, Project $project, int $contract): JsonResponse
    {
        return $this->clauses($this->ownedContract($request, $project, $contract));
    }

    public function saveOfferClauses(Request $request, Contract $contract): JsonResponse
    {
        abort_unless($contract->owner_id === $request->user()->id, 403);

        return $this->saveTerms($request, $contract);
    }

    public function saveContractClauses(Request $request, Project $project, int $contract): JsonResponse
    {
        return $this->saveTerms($request, $this->ownedContract($request, $project, $contract));
    }

    public function restore(Request $request, Project $project, int $contract): JsonResponse
    {
        $record = $this->ownedContract($request, $project, $contract);
        abort_unless($record->status === 'archived', 409);
        DB::transaction(function () use ($record) {
            $locked = Contract::withTrashed()->lockForUpdate()->findOrFail($record->id);
            abort_unless($locked->status === 'archived', 409);
            $locked->update([
                'status' => $locked->status_before_archive
                    ?? ($locked->completed_at ? 'completed' : ($locked->started_at ? 'active' : 'pending_signature')),
                'status_before_archive' => null,
            ]);
            if ($locked->trashed()) {
                $locked->restore();
            }
        });

        return $this->success();
    }

    public function delete(Request $request, Project $project, int $contract): JsonResponse
    {
        $record = $this->ownedContract($request, $project, $contract);
        DB::transaction(function () use ($record) {
            $locked = Contract::withTrashed()->lockForUpdate()->findOrFail($record->id);
            abort_unless($locked->status === 'archived', 409);
            $locked->update(['status' => 'cancelled', 'status_before_archive' => null]);
            $locked->delete();
        });

        return $this->success();
    }

    private function scopedToProject(Project $project): Builder
    {
        return Contract::query()->forReadProject($project);
    }

    private function ownedContract(Request $request, Project $project, int $contract): Contract
    {
        abort_unless($project->owner_id === $request->user()->id, 403);

        return Contract::forLinkedProject($project)->withTrashed()->findOrFail($contract);
    }

    private function authorizeParticipant(Request $request, Contract $contract): void
    {
        abort_unless(in_array($request->user()->id, [$contract->owner_id, $contract->developer_id], true), 403);
    }

    private function offers(Builder $query, Request $request): JsonResponse
    {
        $page = $query->whereHas('owner')->whereHas('developer')->withProjectId()->with(['vacancy', 'owner.profile', 'developer.profile', 'developer.developerResume', 'conversation'])
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(25);

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(function (Contract $contract) use ($request) {
                $projectId = $contract->projectForRead()?->id ?? 0;

                return [
                    'id' => $contract->id,
                    'title' => $contract->title,
                    'awaiting_other_party' => $contract->status === 'pending_signature' &&
                        ($request->user()->id === $contract->owner_id ? (bool) $contract->owner_signed_at : (bool) $contract->developer_signed_at),
                    'project_id' => $projectId,
                    'developer' => $this->developer($contract->developer),
                    'vacancy' => $contract->vacancy && $contract->vacancy->owner_id === $contract->owner_id
                        && $contract->vacancy->project_id === $projectId ? [
                        'id' => $contract->vacancy->id,
                        'title' => $contract->vacancy->title,
                        'project_id' => $contract->vacancy->project_id,
                        'owner_name' => $contract->owner->profile?->full_name ?: $contract->owner->name,
                    ] : null,
                    'contract' => [
                        'id' => $contract->id,
                        'status' => $contract->status,
                        'project_id' => $projectId,
                        'performer_name' => $contract->developer->profile?->full_name ?: $contract->developer->name,
                        'performer_avatar_url' => $contract->developer->profile?->avatar,
                        'estimate_hours' => $contract->estimated_hours ?? 0,
                        'tracked_seconds' => (int) round($contract->total_logged_hours * 3600),
                        'conversation_id' => $contract->conversation
                            && in_array($request->user()->id, [$contract->conversation->participant_1, $contract->conversation->participant_2], true)
                            ? $contract->conversation->id : null,
                    ],
                ];
            }),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    private function developer(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->profile?->full_name ?: $user->name,
            'position' => $user->developerResume?->position ?? '',
            'avatar_url' => $user->profile?->avatar,
        ];
    }

    private function fields(): array
    {
        return [
            ['key' => 'title', 'title' => 'Contract name', 'type' => 'text'],
            ['key' => 'description', 'title' => 'Terms', 'type' => 'text', 'multiline' => true],
            ['key' => 'contract_type', 'title' => 'Pricing', 'type' => 'radio', 'options' => [
                ['value' => 'fixed_price', 'title' => 'Fixed price'],
                ['value' => 'time_material', 'title' => 'Time and material'],
            ]],
            ['key' => 'estimated_hours', 'title' => 'Estimated hours', 'type' => 'text', 'numeric' => true],
            ['key' => 'total_amount', 'title' => 'Total amount (USD)', 'type' => 'text', 'numeric' => true,
                'visible_when' => ['key' => 'contract_type', 'value' => 'fixed_price']],
            ['key' => 'hourly_rate', 'title' => 'Hourly rate (USD)', 'type' => 'text', 'numeric' => true,
                'visible_when' => ['key' => 'contract_type', 'value' => 'time_material']],
        ];
    }

    private function terms(Request $request): array
    {
        $fields = $request->validate([
            'fields' => 'required|array:title,description,contract_type,estimated_hours,total_amount,hourly_rate',
            'fields.*' => 'array|max:1',
            'fields.*.*' => 'nullable|string|max:5000',
        ])['fields'];
        $values = collect($fields)->map(fn (array $value) => $value[0] ?? null)->all();
        $terms = validator($values, [
            'title' => 'required|string|max:300',
            'description' => 'nullable|string|max:5000',
            'contract_type' => 'required|in:fixed_price,time_material',
            'estimated_hours' => 'nullable|integer|min:1|max:100000',
            'total_amount' => 'exclude_unless:contract_type,fixed_price|required|numeric|between:0,9999999999.99',
            'hourly_rate' => 'exclude_unless:contract_type,time_material|required|numeric|between:0,999999.99',
        ])->validate();

        return ['description' => null, 'estimated_hours' => null, 'total_amount' => null, 'hourly_rate' => null, ...$terms];
    }

    private function clauses(Contract $contract): JsonResponse
    {
        $values = [];
        foreach ($this->fields() as $field) {
            $key = $field['key'];
            $values[$key] = $contract->$key === null ? [] : [(string) $contract->$key];
        }

        return $this->success(['fields' => $this->fields(), 'values' => $values]);
    }

    private function saveTerms(Request $request, Contract $contract): JsonResponse
    {
        $terms = $this->terms($request);

        return DB::transaction(function () use ($contract, $terms) {
            $locked = Contract::lockForUpdate()->findOrFail($contract->id);
            abort_unless($locked->status === 'pending_signature' && !$locked->owner_signed_at && !$locked->developer_signed_at,
                409, 'Signed terms cannot be edited.');
            $locked->update($terms);

            return $this->success();
        });
    }

    private function information(Request $request, Contract $contract): JsonResponse
    {
        $tab = $request->validate(['tab' => 'required|in:agreement,documentation,vacancy,resume'])['tab'];
        $contract->loadMissing('vacancy', 'developer.developerResume');
        return $this->success(new OfferInformationResource($contract, $tab));
    }
}
