<?php

namespace App\Models;

use App\Enums\DeliverableType;
use App\Enums\EvaluationType;
use App\Enums\RubricKind;
use App\Enums\SubjectMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Project extends Model
{
    protected $fillable = [
        'course_id',
        'title',
        'description',
        'deliverable_type',
        'subject_mode',
        'groups_per_subject',
        'subject_file_path',
        'subject_original_name',
        'starts_at',
        'ends_at',
    ];

    protected function casts(): array
    {
        return [
            'deliverable_type' => DeliverableType::class,
            'subject_mode' => SubjectMode::class,
            'groups_per_subject' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    public function subjectMode(): SubjectMode
    {
        return $this->subject_mode ?? SubjectMode::Shared;
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function groups(): HasMany
    {
        return $this->hasMany(Group::class);
    }

    public function rubric(): HasOne
    {
        return $this->hasOne(Rubric::class)->where('kind', RubricKind::Peer->value);
    }

    public function rubrics(): HasMany
    {
        return $this->hasMany(Rubric::class);
    }

    public function rubricFor(EvaluationType $type): ?Rubric
    {
        $kind = match ($type) {
            EvaluationType::Consultant => RubricKind::Consultant,
            EvaluationType::Direction => RubricKind::Direction,
            default => RubricKind::Peer,
        };

        if ($this->relationLoaded('rubrics')) {
            return $this->rubrics->first(fn (Rubric $rubric) => $rubric->kind === $kind);
        }

        if ($kind === RubricKind::Peer) {
            return $this->rubric;
        }

        return $this->rubrics()->where('kind', $kind->value)->first();
    }

    public function restitutionPlan(): HasOne
    {
        return $this->hasOne(RestitutionPlan::class);
    }

    public function peerEvaluations(): HasMany
    {
        return $this->hasMany(PeerEvaluation::class);
    }
}
