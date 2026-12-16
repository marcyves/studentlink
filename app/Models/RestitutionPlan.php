<?php

namespace App\Models;

use App\Enums\RestitutionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RestitutionPlan extends Model
{
    protected $fillable = [
        'project_id',
        'status',
        'launched_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => RestitutionStatus::class,
            'launched_at' => 'datetime',
        ];
    }

    public function isLaunched(): bool
    {
        return $this->status === RestitutionStatus::Launched;
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function pairs(): HasMany
    {
        return $this->hasMany(RestitutionPair::class)->orderBy('round')->orderBy('id');
    }

    public function livePairs(): HasMany
    {
        return $this->pairs()->whereNull('retired_at');
    }

    /**
     * @param  iterable<int>  $groupIds
     */
    public static function locksAny(Project $project, iterable $groupIds): bool
    {
        $ids = collect($groupIds)->map(fn ($id) => (int) $id)->unique()->filter()->values();

        if ($ids->isEmpty()) {
            return false;
        }

        $plan = $project->relationLoaded('restitutionPlan')
            ? $project->restitutionPlan
            : $project->restitutionPlan()->first();

        if ($plan === null || ! $plan->isLaunched()) {
            return false;
        }

        return $plan->pairs()
            ->where(function ($query) use ($ids) {
                $query->whereIn('consultant_group_id', $ids)
                    ->orWhereIn('direction_group_id', $ids);
            })
            ->exists();
    }
}
