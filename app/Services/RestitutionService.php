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
use Illuminate\Support\Collection;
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
        $allowRepeatPresenters = $this->allowRepeatPresenters($input);

        return DB::transaction(function () use ($project, $rounds, $consultantCriteria, $directionCriteria, $launch, $allowRepeatPresenters) {
            $plan = RestitutionPlan::query()
                ->where('project_id', $project->id)
                ->lockForUpdate()
                ->first();

            if ($plan?->isLaunched()) {
                if ($launch) {
                    throw ValidationException::withMessages([
                        'launch' => __('La restitution est déjà lancée.'),
                    ]);
                }

                $this->assertCriteria($consultantCriteria, 'consultant_criteria', __('Ajoutez au moins un critère à la grille A.'));
                $this->assertCriteria($directionCriteria, 'direction_criteria', __('Ajoutez au moins un critère à la grille B.'));
                $this->assertGridsFrozen($project, $consultantCriteria, $directionCriteria);
                $pairs = $this->assertPairs($project, $rounds, launch: false, requirePair: true, allowRepeatPresenters: $allowRepeatPresenters);
                $this->reconcileLaunchedPairs($plan, $pairs);
                $project->unsetRelation('restitutionPlan');
                app(PeerEvaluationSyncService::class)->syncForProject($project);

                return $plan->refresh();
            }

            $this->assertCriteria($consultantCriteria, 'consultant_criteria', __('Ajoutez au moins un critère à la grille A.'));
            $this->assertCriteria($directionCriteria, 'direction_criteria', __('Ajoutez au moins un critère à la grille B.'));
            $pairs = $this->assertPairs($project, $rounds, $launch, allowRepeatPresenters: $allowRepeatPresenters);

            $plan ??= RestitutionPlan::create([
                'project_id' => $project->id,
                'status' => RestitutionStatus::Draft,
            ]);

            $plan->pairs()->delete();

            foreach ($pairs as $pair) {
                $plan->pairs()->create([
                    ...$pair,
                    'active_round' => $pair['round'],
                ]);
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

        if (! $pair->plan?->isLaunched() || ! $pair->isLive()) {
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

    private function allowRepeatPresenters(array $input): bool
    {
        $value = $input['allow_repeat_presenters'] ?? false;

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        return false;
    }

    /**
     * @param  list<array{pairs: list<array{consultant_group_id: mixed, direction_group_id: mixed}>}>  $rounds
     * @return list<array{round: int, consultant_group_id: int, direction_group_id: int}>
     */
    private function assertPairs(Project $project, array $rounds, bool $launch, bool $requirePair = false, bool $allowRepeatPresenters = false): array
    {
        if ($rounds === []) {
            if ($launch || $requirePair) {
                throw ValidationException::withMessages([
                    'rounds' => $requirePair && ! $launch
                        ? __('Gardez au moins une paire : les étudiants voient déjà la restitution.')
                        : __('Enregistrez au moins une paire avant de lancer la restitution.'),
                ]);
            }

            return [];
        }

        $groups = $project->groups()->get()->keyBy('id');
        $stored = [];
        $alreadyPresented = [];

        foreach ($rounds as $index => $round) {
            $seen = [];
            $presentedThisRound = [];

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

                if (isset($seen[$consultant->id]) || isset($seen[$direction->id])) {
                    throw ValidationException::withMessages([
                        'rounds' => __('Une équipe ne peut apparaître qu\'une fois dans une manche.'),
                    ]);
                }

                if (! $allowRepeatPresenters && $index > 0 && isset($alreadyPresented[$consultant->id])) {
                    throw ValidationException::withMessages([
                        'rounds' => __('À partir de la 2e manche, une équipe qui a déjà présenté n\'est plus disponible comme équipe consultante, sauf autorisation.'),
                    ]);
                }

                $seen[$consultant->id] = true;
                $seen[$direction->id] = true;
                $presentedThisRound[$consultant->id] = true;

                $stored[] = [
                    'round' => $index + 1,
                    'consultant_group_id' => $consultant->id,
                    'direction_group_id' => $direction->id,
                ];
            }

            $alreadyPresented += $presentedThisRound;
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

    /**
     * @param  list<array{id: ?int, label: string}>  $consultantCriteria
     * @param  list<array{id: ?int, label: string}>  $directionCriteria
     */
    private function assertGridsFrozen(Project $project, array $consultantCriteria, array $directionCriteria): void
    {
        $this->assertGridFrozen($project, RubricKind::Consultant, 'consultant_criteria', $consultantCriteria);
        $this->assertGridFrozen($project, RubricKind::Direction, 'direction_criteria', $directionCriteria);
    }

    /**
     * @param  list<array{id: ?int, label: string}>  $criteria
     */
    private function assertGridFrozen(Project $project, RubricKind $kind, string $key, array $criteria): void
    {
        $rubric = $project->rubrics()->where('kind', $kind->value)->first();
        $existing = $rubric === null
            ? []
            : $rubric->criteria()
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(fn ($criterion) => [
                    'id' => $criterion->id,
                    'label' => $criterion->label,
                ])
                ->values()
                ->all();

        $incoming = array_map(fn (array $criterion) => [
            'id' => $criterion['id'],
            'label' => $criterion['label'],
        ], $criteria);

        if ($existing !== $incoming) {
            throw ValidationException::withMessages([
                $key => __('Les grilles A et B restent figées après le lancement.'),
            ]);
        }
    }

    /**
     * @param  list<array{round: int, consultant_group_id: int, direction_group_id: int}>  $stored
     */
    private function reconcileLaunchedPairs(RestitutionPlan $plan, array $stored): void
    {
        /** @var Collection<int, RestitutionPair> $existing */
        $existing = $plan->pairs()->lockForUpdate()->get();

        // Clear live slots first so two pairs can exchange rounds without colliding.
        // The in-memory models must match that clear, or a pair that keeps its
        // round looks unchanged and Eloquent skips writing active_round back.
        RestitutionPair::query()
            ->where('restitution_plan_id', $plan->id)
            ->update(['active_round' => null]);

        foreach ($existing as $pair) {
            $pair->active_round = null;
            $pair->syncOriginalAttribute('active_round', null);
        }

        $used = [];

        foreach ($stored as $wanted) {
            $match = $this->matchPair($existing, $used, $wanted);

            if (! $match instanceof RestitutionPair) {
                $plan->pairs()->create([
                    'round' => $wanted['round'],
                    'active_round' => $wanted['round'],
                    'consultant_group_id' => $wanted['consultant_group_id'],
                    'direction_group_id' => $wanted['direction_group_id'],
                ]);

                continue;
            }

            $used[$match->id] = true;
            $match->update([
                'round' => $wanted['round'],
                'active_round' => $wanted['round'],
                'retired_at' => null,
            ]);
        }

        foreach ($existing as $pair) {
            if (isset($used[$pair->id]) || ! $pair->isLive()) {
                continue;
            }

            $pair->update([
                'retired_at' => now(),
                'active_round' => null,
            ]);
        }
    }

    /**
     * @param  Collection<int, RestitutionPair>  $existing
     * @param  array<int, true>  $used
     * @param  array{round: int, consultant_group_id: int, direction_group_id: int}  $wanted
     */
    private function matchPair(Collection $existing, array $used, array $wanted): ?RestitutionPair
    {
        $candidates = $existing->filter(function (RestitutionPair $pair) use ($used, $wanted) {
            return ! isset($used[$pair->id])
                && (int) $pair->consultant_group_id === (int) $wanted['consultant_group_id']
                && (int) $pair->direction_group_id === (int) $wanted['direction_group_id'];
        });

        return $candidates->first(
            fn (RestitutionPair $pair) => $pair->isLive() && (int) $pair->round === (int) $wanted['round'],
        ) ?? $candidates->first(
            fn (RestitutionPair $pair) => $pair->isLive(),
        ) ?? $candidates
            ->sortByDesc(fn (RestitutionPair $pair) => $pair->retired_at?->getTimestamp() ?? 0)
            ->first();
    }
}
