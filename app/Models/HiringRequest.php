<?php

namespace App\Models;

use App\Enums\HiringDecision;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HiringRequest extends Model
{
    protected $table = 'hiring_requests';
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'desired_start_date' => 'date',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function candidates(): HasMany
    {
        return $this->hasMany(HiringRequestCandidate::class);
    }

    public function positions(): HasMany
    {
        return $this->hasMany(HiringRequestPosition::class);
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(HiringRequestDecision::class);
    }

    public function latestDecision(): ?HiringRequestDecision
    {
        return $this->decisions->sortBy([['created_at', 'desc'], ['id', 'desc']])->first();
    }

    /** Everyone hired for this request, across all its decisions. */
    public function totalHired(): int
    {
        return (int) $this->decisions->sum('number_hired');
    }

    /**
     * rejected, completed (a decision finished it) or pending. A partly hired
     * request is still pending. HiringRequestsDataset has the same rule in SQL.
     */
    public function workflowStatus(): string
    {
        if ($this->decisions->contains('decision', HiringDecision::Rejected)) {
            return 'rejected';
        }

        return $this->decisions->contains(fn (HiringRequestDecision $decision) => $decision->completed_at !== null)
            ? 'completed'
            : 'pending';
    }
}
