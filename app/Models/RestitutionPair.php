<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RestitutionPair extends Model
{
    protected $fillable = [
        'restitution_plan_id',
        'round',
        'active_round',
        'consultant_group_id',
        'direction_group_id',
        'retired_at',
    ];

    protected function casts(): array
    {
        return [
            'retired_at' => 'datetime',
        ];
    }

    public function isLive(): bool
    {
        return $this->retired_at === null;
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(RestitutionPlan::class, 'restitution_plan_id');
    }

    public function consultantGroup(): BelongsTo
    {
        return $this->belongsTo(Group::class, 'consultant_group_id');
    }

    public function directionGroup(): BelongsTo
    {
        return $this->belongsTo(Group::class, 'direction_group_id');
    }
}
