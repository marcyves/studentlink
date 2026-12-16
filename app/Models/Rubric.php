<?php

namespace App\Models;

use App\Enums\RubricKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Rubric extends Model
{
    protected $fillable = [
        'project_id',
        'kind',
        'name',
        'points_to_distribute',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'kind' => RubricKind::class,
            'points_to_distribute' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function criteria(): HasMany
    {
        return $this->hasMany(RubricCriterion::class)->orderBy('sort_order');
    }
}
