<?php

namespace App\Services;

use App\Enums\EvaluationType;
use App\Enums\PeerEvaluationStatus;
use App\Enums\RestitutionStatus;
use App\Enums\RubricKind;
use App\Models\Group;
use App\Models\PeerEvaluation;
use App\Models\Project;
use App\Models\RestitutionPair;
use App\Models\RestitutionPlan;
use App\Models\User;
use App\Support\RestitutionGrids;
use App\Support\SameSubjectGroups;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RestitutionService
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function save(Project $project, array $input, bool $launch): RestitutionPlan
    {
        $rounds = $this->roundsFrom($input);
        $consultantCriteria = $this->criteriaFrom($input, 'consultant_criteria');
        $directionCriteria = $this->criteriaFrom($input, 'direction_criteria');

        return DB::transaction(function () use ($project, $rounds, $consultantCriteria, $directionCriteria, $launch) {
            $plan = RestitutionPlan::query()
                ->where('project_id', $project->id)
                ->lockForUpdate()
                ->first();

            if ($plan?->isLaunched()) {
                throw ValidationException::withMessages([
                    'launch' => __('La restitution est déjà lancée.'),
                ]);
            }

            $this->assertCriteria($consultantCriteria, 'consultant_criteria', __('Ajoutez au moins un critère à la grille A.'));
            $this->assertCriteria($directionCriteria, 'direction_criteria', __('Ajoutez au moins un critère à la grille B.'));
            $pairs = $this->assertPairs($project, $rounds, $launch);

            $plan ??= RestitutionPlan::create([
                'project_id' => $project->id,
                'status' => RestitutionStatus::Draft,
            ]);

            $plan->pairs()->delete();

            foreach ($pairs as $pair) {
                $plan->pairs()->create($pair);
            }

            $this->syncScale(
                $project,
                RubricKind::Consultant,
                'Grille A · prestation consultante',
                'consultant_criteria',
                $consultantCriteria,
            );
            $this->syncScale(
                $project,
                RubricKind::Direction,
                'Grille B · jeu de la direction',
                'direction_criteria',
                $directionCriteria,
            );

            PeerEvaluation::query()
                ->where('project_id', $project->id)
                ->where('type', EvaluationType::Inter)
                ->where('status', PeerEvaluationStatus::Pending)
                ->delete();

            if ($launch) {
                $this->assertIntraGrid($project);
                $plan->update([
                    'status' => RestitutionStatus::Launched,
                    'launched_at' => now(),
                ]);
                $project->unsetRelation('restitutionPlan');
                app(PeerEvaluationSyncService::class)->syncForProject($project);
            }

            return $plan->refresh();
        });
    }

    public function consultantSubjectFor(User $user, RestitutionPair $pair): Group
    {
        $pair->loadMissing(['plan', 'directionGroup', 'consultantGroup']);

        if (! $pair->plan?->isLaunched()) {
            abort(403);
        }

        $isDirection = $pair->directionGroup
            ?->members()
            ->where('users.id', $user->id)
            ->exists() ?? false;

        if (! $isDirection) {
            abort(403);
        }

        return $pair->consultantGroup;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array{pairs: list<array{consultant_group_id: mixed, direction_group_id: mixed}>}>
     */
    private function roundsFrom(array $input): array
    {
        $rounds = $input['rounds'] ?? null;

        if (! is_array($rounds)) {
            throw ValidationException::withMessages([
                'rounds' => __('Préparez au moins une manche.'),
            ]);
        }

        $normalized = [];

        foreach (array_values($rounds) as $round) {
            if (! is_array($round)) {
                continue;
            }

            $pairs = [];

            foreach (array_values($round['pairs'] ?? []) as $pair) {
                if (! is_array($pair)) {
                    continue;
                }

                $consultant = $pair['consultant_group_id'] ?? null;
                $direction = $pair['direction_group_id'] ?? null;
                $consultantBlank = $consultant === null || $consultant === '';
                $directionBlank = $direction === null || $direction === '';

                if ($consultantBlank && $directionBlank) {
                    continue;
                }

                $pairs[] = [
                    'consultant_group_id' => $consultant,
                    'direction_group_id' => $direction,
                ];
            }

            if ($pairs !== []) {
                $normalized[] = ['pairs' => $pairs];
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array{id: ?int, label: string}>
     */
    private function criteriaFrom(array $input, string $key): array
    {
        $criteria = $input[$key] ?? null;

        if (! is_array($criteria) || $criteria === []) {
            throw ValidationException::withMessages([
                $key => $key === 'consultant_criteria'
                    ? __('Ajoutez au moins un critère à la grille A.')
                    : __('Ajoutez au moins un critère à la grille B.'),
            ]);
        }

        $normalized = [];

        foreach (array_values($criteria) as $criterion) {
            if (! is_array($criterion)) {
                throw ValidationException::withMessages([
                    $key => __('Chaque critère doit avoir un libellé.'),
                ]);
            }

            $label = trim((string) ($criterion['label'] ?? ''));

            if ($label === '' || mb_strlen($label) > 255) {
                throw ValidationException::withMessages([
                    $key => $label === ''
                        ? __('Chaque critère doit avoir un libellé.')
                        : __('Un libellé de critère dépasse 255 caractères.'),
                ]);
            }

            $id = $criterion['id'] ?? null;
            $normalized[] = [
                'id' => $id === null || $id === '' ? null : (int) $id,
                'label' => $label,
            ];
        }

        return $normalized;
    }

    /**
     * @param  list<array{id: ?int, label: string}>  $criteria
     */
    private function assertCriteria(array $criteria, string $key, string $message): void
    {
        if ($criteria === []) {
            throw ValidationException::withMessages([$key => $message]);
        }
    }

    /**
     * @param  list<array{pairs: list<array{consultant_group_id: mixed, direction_group_id: mixed}>}>  $rounds
     * @return list<array{round: int, consultant_group_id: int, direction_group_id: int}>
     */
    private function assertPairs(Project $project, array $rounds, bool $launch): array
    {
        if ($rounds === []) {
            if ($launch) {
                throw ValidationException::withMessages([
                    'rounds' => __('Enregistrez au moins une paire avant de lancer la restitution.'),
                ]);
            }

            return [];
        }

        $groups = $project->groups()->get()->keyBy('id');
        $stored = [];

        foreach ($rounds as $index => $round) {
            $seen = [];

            foreach ($round['pairs'] as $pair) {
                $consultantId = (int) $pair['consultant_group_id'];
                $directionId = (int) $pair['direction_group_id'];
                $consultant = $groups->get($consultantId);
                $direction = $groups->get($directionId);

                if (! $consultant instanceof Group || ! $direction instanceof Group) {
                    throw ValidationException::withMessages([
                        'rounds' => __('Choisissez des équipes de ce projet.'),
                    ]);
                }

                if ($consultant->id === $direction->id) {
                    throw ValidationException::withMessages([
                        'rounds' => __('L\'équipe consultante et l\'équipe direction sont deux équipes différentes.'),
                    ]);
                }

                if (! filled($consultant->subject_file_path) || ! filled($direction->subject_file_path)) {
                    throw ValidationException::withMessages([
                        'rounds' => __('Chaque équipe de la restitution doit avoir un sujet.'),
                    ]);
                }

                if (SameSubjectGroups::share($project, $consultant, $direction)) {
                    throw ValidationException::withMessages([
                        'rounds' => __('L\'équipe direction doit avoir travaillé sur un autre sujet que l\'équipe consultante.'),
                    ]);
                }

                if (isset($seen[$consultant->id]) || isset($seen[$direction->id])) {
                    throw ValidationException::withMessages([
                        'rounds' => __('Une équipe ne peut apparaître qu\'une fois dans une manche.'),
                    ]);
                }

                $seen[$consultant->id] = true;
                $seen[$direction->id] = true;

                $stored[] = [
                    'round' => $index + 1,
                    'consultant_group_id' => $consultant->id,
                    'direction_group_id' => $direction->id,
                ];
            }
        }

        return $stored;
    }

    private function assertIntraGrid(Project $project): void
    {
        $project->unsetRelation('rubric');
        $ready = $project->rubric?->criteria()->exists() ?? false;

        if ($ready) {
            return;
        }

        throw ValidationException::withMessages([
            'launch' => __('Enregistrez la grille intra-groupe avant de lancer la restitution.'),
        ]);
    }

    /**
     * @param  list<array{id: ?int, label: string}>  $criteria
     */
    private function syncScale(Project $project, RubricKind $kind, string $name, string $errorKey, array $criteria): void
    {
        $rubric = $project->rubrics()->firstOrCreate(
            ['kind' => $kind->value],
            ['name' => $name, 'is_active' => true],
        );

        if ($rubric->name !== $name) {
            $rubric->update(['name' => $name]);
        }

        $existing = $rubric->criteria()->get()->keyBy('id');
        $kept = [];

        foreach ($criteria as $criterion) {
            $id = $criterion['id'];

            if ($id !== null && ! $existing->has($id)) {
                throw ValidationException::withMessages([
                    $errorKey => __('Un critère indiqué n\'appartient pas à cette grille.'),
                ]);
            }
        }

        foreach ($criteria as $index => $criterion) {
            $attributes = [
                'label' => $criterion['label'],
                'weight' => 0,
                'max_score' => RestitutionGrids::SCALE,
                'sort_order' => $index,
            ];
            $id = $criterion['id'];

            if ($id !== null) {
                $model = $existing->get($id);
                $model->update($attributes);
                $kept[] = $model->id;

                continue;
            }

            $kept[] = $rubric->criteria()->create($attributes)->id;
        }

        $rubric->criteria()->whereNotIn('id', $kept)->delete();
    }
}
