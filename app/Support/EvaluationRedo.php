<?php

namespace App\Support;

use App\Enums\EvaluationType;
use App\Enums\PeerEvaluationStatus;
use App\Models\Course;
use App\Models\PeerEvaluation;
use App\Models\RestitutionPlan;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Professor-authorized redo of submitted intra or inter scores.
 * Restitution grids are never reopened here.
 */
class EvaluationRedo
{
    /**
     * @return list<string>
     */
    public static function kinds(): array
    {
        return [
            EvaluationType::Intra->value,
            EvaluationType::Inter->value,
        ];
    }

    public static function typeFrom(string $kind): ?EvaluationType
    {
        return match ($kind) {
            EvaluationType::Intra->value => EvaluationType::Intra,
            EvaluationType::Inter->value => EvaluationType::Inter,
            default => null,
        };
    }

    public static function kindLabel(EvaluationType $type): string
    {
        return match ($type) {
            EvaluationType::Intra => __('intra'),
            EvaluationType::Inter => __('inter'),
            default => $type->label(),
        };
    }

    /**
     * @return Collection<int, PeerEvaluation>
     */
    public static function reopenable(Course $course, User $student, EvaluationType $type): Collection
    {
        if (! in_array($type, [EvaluationType::Intra, EvaluationType::Inter], true)) {
            return collect();
        }

        $projectIds = $course->projects()->pluck('id');

        if ($projectIds->isEmpty()) {
            return collect();
        }

        $evaluations = PeerEvaluation::query()
            ->where('reviewer_id', $student->id)
            ->whereIn('project_id', $projectIds)
            ->where('type', $type)
            ->where('status', PeerEvaluationStatus::Completed)
            ->with(['revieweeGroup.members', 'revieweeUser', 'project'])
            ->get();

        if ($evaluations->isEmpty()) {
            return collect();
        }

        $groups = IntraMembership::groupsForProjects($projectIds);
        $context = SameSubjectGroups::forReviewer($student->id, $projectIds);
        $closedByRestitution = $type === EvaluationType::Inter
            ? RestitutionPlan::query()->whereIn('project_id', $projectIds)->pluck('project_id')->all()
            : [];

        return $evaluations
            ->filter(fn (PeerEvaluation $evaluation) => IntraMembership::current($evaluation, $groups))
            ->reject(fn (PeerEvaluation $evaluation) => $context->blocks($evaluation))
            ->reject(fn (PeerEvaluation $evaluation) => in_array((int) $evaluation->project_id, $closedByRestitution, true))
            ->values();
    }

    /**
     * @return array{intra: array{can_authorize: bool, authorized: bool}, inter: array{can_authorize: bool, authorized: bool}}
     */
    public static function rosterFlags(Course $course, iterable $studentIds): array
    {
        $ids = collect($studentIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        $empty = [
            'intra' => ['can_authorize' => false, 'authorized' => false],
            'inter' => ['can_authorize' => false, 'authorized' => false],
        ];

        if ($ids->isEmpty()) {
            return [];
        }

        $projectIds = $course->projects()->pluck('id');

        if ($projectIds->isEmpty()) {
            $flags = [];

            foreach ($ids as $id) {
                $flags[$id] = $empty;
            }

            return $flags;
        }

        $rows = PeerEvaluation::query()
            ->whereIn('reviewer_id', $ids)
            ->whereIn('project_id', $projectIds)
            ->whereIn('type', [EvaluationType::Intra, EvaluationType::Inter])
            ->where('status', PeerEvaluationStatus::Completed)
            ->with(['revieweeGroup.members', 'revieweeUser', 'project'])
            ->get();

        $groups = IntraMembership::groupsForProjects($projectIds);
        $closedByRestitution = RestitutionPlan::query()
            ->whereIn('project_id', $projectIds)
            ->pluck('project_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $byReviewer = $rows->groupBy(fn (PeerEvaluation $row) => (int) $row->reviewer_id);
        $flags = [];

        foreach ($ids as $studentId) {
            $context = SameSubjectGroups::forReviewer($studentId, $projectIds);
            $studentRows = $byReviewer->get($studentId, collect());

            $flags[$studentId] = [
                'intra' => self::kindFlags(
                    $studentRows->where('type', EvaluationType::Intra),
                    $groups,
                    $context,
                    [],
                ),
                'inter' => self::kindFlags(
                    $studentRows->where('type', EvaluationType::Inter),
                    $groups,
                    $context,
                    $closedByRestitution,
                ),
            ];
        }

        return $flags;
    }

    /**
     * @param  Collection<int, PeerEvaluation>  $rows
     * @param  Collection<int, Collection<int, \App\Models\Group>>  $groups
     * @param  list<int>  $closedByRestitution
     * @return array{can_authorize: bool, authorized: bool}
     */
    private static function kindFlags(
        Collection $rows,
        Collection $groups,
        SameSubjectGroups $context,
        array $closedByRestitution,
    ): array {
        $reopenable = $rows
            ->filter(fn (PeerEvaluation $evaluation) => IntraMembership::current($evaluation, $groups))
            ->reject(fn (PeerEvaluation $evaluation) => $context->blocks($evaluation))
            ->reject(fn (PeerEvaluation $evaluation) => in_array((int) $evaluation->project_id, $closedByRestitution, true))
            ->values();

        return [
            'can_authorize' => $reopenable->isNotEmpty() && $reopenable->every(
                fn (PeerEvaluation $evaluation) => ! $evaluation->redoIsAuthorized(),
            ),
            'authorized' => $reopenable->contains(
                fn (PeerEvaluation $evaluation) => $evaluation->redoIsAuthorized(),
            ),
        ];
    }

    public static function authorize(Course $course, User $student, EvaluationType $type): int
    {
        $targets = self::reopenable($course, $student, $type);

        if ($targets->isEmpty()) {
            return 0;
        }

        $now = now();

        DB::transaction(function () use ($targets, $now): void {
            PeerEvaluation::query()
                ->whereIn('id', $targets->pluck('id'))
                ->update(['redo_authorized_at' => $now]);
        });

        return $targets->count();
    }
}
