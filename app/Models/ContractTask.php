<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ContractTask extends Model
{
    protected $fillable = [
        'contract_id', 'created_by', 'title', 'description',
        'priority', 'status', 'assigned_to',
        'due_date', 'estimated_hours', 'sort_order', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'due_date'        => 'date',
            'estimated_hours' => 'decimal:2',
            'completed_at'    => 'datetime',
            'timer_started_at'=> 'datetime',
            'timer_seconds'   => 'integer',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function timeLogs(): HasMany
    {
        return $this->hasMany(ContractTimeLog::class, 'task_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(ContractTaskComment::class, 'task_id')->orderBy('id');
    }

    public function isClosed(): bool
    {
        return in_array($this->status, ['done', 'cancelled'], true);
    }

    public function elapsedTimerSeconds(): int
    {
        $running = $this->timer_started_at ? max(0, now()->timestamp - $this->timer_started_at->timestamp) : 0;
        return $this->timer_seconds + $running;
    }

    public function finishTimer(): void
    {
        $this->timer_seconds = $this->elapsedTimerSeconds();
        $this->timer_started_at = null;
        $this->timer_project_id = null;
    }

    /** Called inside the transaction which closes or unlinks the parent. */
    public static function stopRunning(\Illuminate\Database\Eloquent\Builder $tasks): void
    {
        foreach ($tasks->whereNotNull('timer_started_at')->orderBy('id')->lockForUpdate()->get() as $task) {
            $task->finishTimer();
            $task->save();
        }
    }

    public function markAsDone(): void
    {
        $this->update([
            'status'       => 'done',
            'completed_at' => now(),
        ]);
    }

    public function isOverdue(): bool
    {
        return $this->due_date
            && $this->due_date->isPast()
            && $this->status !== 'done';
    }
}
