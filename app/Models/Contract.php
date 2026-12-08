<?php

namespace App\Models;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Contract extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'vacancy_id', 'project_id', 'owner_id', 'developer_id',
        'type', 'title', 'description',
        'contract_type', 'total_amount', 'hourly_rate',
        'estimated_hours', 'currency', 'status', 'status_before_archive',
        'owner_signed_at', 'developer_signed_at',
        'started_at', 'deadline_at', 'completed_at', 'document_url',
    ];

    protected function casts(): array
    {
        return [
            'total_amount'        => 'decimal:2',
            'hourly_rate'         => 'decimal:2',
            'owner_signed_at'     => 'datetime',
            'developer_signed_at' => 'datetime',
            'started_at'          => 'datetime',
            'deadline_at'         => 'datetime',
            'completed_at'        => 'datetime',
        ];
    }

    public function vacancy(): BelongsTo
    {
        return $this->belongsTo(Vacancy::class);
    }

    public function legacyProject(): HasOne
    {
        return $this->hasOne(Project::class, 'contract_id')->oldest('id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function developer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'developer_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(ContractTask::class)->orderBy('sort_order');
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    public function scopeForProjectCustomer(Builder $query, User $customer): Builder
    {
        if (!$customer->is_active) {
            return $query->whereRaw('1 = 0');
        }

        return $query->hasLinkedProject(fn (Builder $projects) => $projects->where('customer_email', $customer->email));
    }

    public function scopeHasLinkedProject(Builder $query, ?Closure $match = null): Builder
    {
        return $query->where(function (Builder $linked) use ($match) {
            $linked->whereHas('project', function (Builder $project) use ($match) {
                $project->whereColumn('projects.owner_id', 'contracts.owner_id');
                $match?->__invoke($project);
            })->orWhere(function (Builder $legacy) use ($match) {
                $legacy->whereNull('contracts.project_id')->whereHas('projects', function (Builder $projects) use ($match) {
                    $projects->whereColumn('projects.owner_id', 'contracts.owner_id')
                        ->whereNotExists(function ($other) {
                            $other->selectRaw('1')->from('projects as other_project')
                                ->whereColumn('other_project.owner_id', 'projects.owner_id')
                                ->whereColumn('other_project.contract_id', 'projects.contract_id')
                                ->whereColumn('other_project.id', '<>', 'projects.id')
                                ->whereNull('other_project.deleted_at');
                        });
                    $match?->__invoke($projects);
                });
            });
        });
    }

    public function scopeForLinkedProject(Builder $query, Project $project): Builder
    {
        return $query->hasLinkedProject(fn (Builder $projects) => $projects->whereKey($project->id));
    }

    public function scopeForReadProject(Builder $query, Project $project): Builder
    {
        return $query->where('contracts.owner_id', $project->owner_id)
            ->where(function (Builder $read) use ($project) {
                $read->forLinkedProject($project)->orWhere(function (Builder $legacy) use ($project) {
                    $legacy->whereNull('contracts.project_id')
                        ->whereDoesntHave('projects', fn (Builder $projects) =>
                            $projects->whereColumn('projects.owner_id', 'contracts.owner_id'))
                        ->whereHas('vacancy', fn (Builder $vacancies) =>
                            $vacancies->where('project_id', $project->id)->where('owner_id', $project->owner_id));
                });
            });
    }

    public function scopeWithProjectId(Builder $query): Builder
    {
        return $query->with(['project', 'projects', 'vacancy.project']);
    }

    public function linkedProjects(bool $lock = false): Collection
    {
        if ($this->project_id !== null) {
            $projects = $lock ? $this->project()->lockForUpdate()->get() : new Collection([$this->project]);
        } else {
            $projects = $lock ? $this->projects()->where('owner_id', $this->owner_id)->limit(2)->lockForUpdate()->get()
                : $this->projects;
        }

        return $projects->filter(fn (?Project $project) => $project?->owner_id === $this->owner_id)->values();
    }

    public function projectForRead(): ?Project
    {
        $projects = $this->linkedProjects();
        if ($this->project_id !== null || $projects->isNotEmpty()) {
            return $projects->count() === 1 ? $projects->first() : null;
        }

        $vacancy = $this->vacancy;
        $project = $vacancy?->project;

        return $vacancy?->owner_id === $this->owner_id && $project?->owner_id === $this->owner_id ? $project : null;
    }

    public function timeLogs(): HasMany
    {
        return $this->hasMany(ContractTimeLog::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function conversation(): HasOne
    {
        return $this->hasOne(Conversation::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    // ── Helpers ────────────────────────────────────────────────

    public function isSignedByOwner(): bool
    {
        return $this->owner_signed_at !== null;
    }

    public function isSignedByDeveloper(): bool
    {
        return $this->developer_signed_at !== null;
    }

    public function isFullySigned(): bool
    {
        return $this->isSignedByOwner() && $this->isSignedByDeveloper();
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    public function canLeaveReview(): bool
    {
        return $this->isCompleted()
            && $this->completed_at
            && $this->completed_at->diffInDays(now()) <= 14;
    }

    public function getTotalLoggedHoursAttribute(): float
    {
        return (float) $this->timeLogs()->sum('hours');
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }
}
