<?php

namespace App\Http\Controllers\Student;

use App\Enums\CourseActivityAction;
use App\Enums\EvaluationType;
use App\Enums\PeerEvaluationStatus;
use App\Http\Controllers\Controller;
use App\Models\PeerEvaluation;
use App\Models\RestitutionPlan;
use App\Services\CourseActivityRecorder;
use App\Services\PeerEvaluationSyncService;
use App\Support\DeliverablePresenter;
use App\Support\IntraMembership;
use App\Support\PeerScorePool;
use App\Support\RestitutionGrids;
use App\Support\SameSubjectGroups;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

class PeerEvaluationController extends Controller
{
    public function __construct(
        private PeerEvaluationSyncService $syncService,
        private DeliverablePresenter $deliverables,
        private CourseActivityRecorder $activities,
    ) {}

    public function index(): Response
    {
        $user = auth()->user();
        $this->syncService->syncForUserProjects($user->id);

        $projectIds = $user->groups()->pluck('groups.project_id');
        $context = SameSubjectGroups::forReviewer($user->id, $projectIds);
        $restitutionProjects = RestitutionPlan::query()
            ->whereIn('project_id', $projectIds)
            ->pluck('project_id');

        $groups = IntraMembership::groupsForProjects($projectIds);

        $evaluations = PeerEvaluation::query()
            ->where('reviewer_id', $user->id)
            ->with([
                'project.rubric.criteria',
                'restitutionPair',
                'revieweeGroup.submission',
                'revieweeGroup.members',
                'revieweeUser',
            ])
            ->orderBy('status')
            ->orderByDesc('updated_at')
            ->get()
            ->reject(fn (PeerEvaluation $evaluation) => $this->reviewsSelfOrOwnGroup($evaluation))
            ->reject(fn (PeerEvaluation $evaluation) => $context->blocks($evaluation))
            ->reject(fn (PeerEvaluation $evaluation) => ! IntraMembership::current($evaluation, $groups))
            ->reject(fn (PeerEvaluation $evaluation) => $this->interClosedByRestitution($evaluation, $restitutionProjects))
            ->reject(fn (PeerEvaluation $evaluation) => ! $evaluation->staysInLivePairing())
            ->map(fn (PeerEvaluation $evaluation) => $this->formatEvaluation(
                $evaluation,
                excludedGroups: $evaluation->type === EvaluationType::Inter
                    ? $context->excludedNames((int) $evaluation->project_id)
                    : [],
            ));

        $sets = $this->groupIntoSets($evaluations);
        $pending = $sets->where('status', PeerEvaluationStatus::Pending->value);
        $completed = $sets->where('status', PeerEvaluationStatus::Completed->value);

        return Inertia::render('Student/Evaluations/Index', [
            'pending' => $pending->values(),
            'completed' => $completed->values(),
            'sameSubjectExclusions' => collect($context->exclusions())
                ->reject(fn (array $row) => $restitutionProjects->contains($row['project_id']))
                ->values(),
            'stats' => [
                'pending' => $pending->count(),
                'completed' => $completed->count(),
            ],
        ]);
    }

    public function show(PeerEvaluation $evaluation): Response
    {
        $this->authorizeEvaluation($evaluation);
        $this->assertRestitutionPairIsLive($evaluation);
        $this->assertNotReviewingSelfOrOwnGroup($evaluation);
        $this->assertCurrentTeammate($evaluation);
        $this->assertInterStillOpen($evaluation);

        $context = SameSubjectGroups::forReviewer(
            (int) $evaluation->reviewer_id,
            collect([$evaluation->project_id]),
        );
        $this->assertNotReviewingSameSubject($evaluation, $context);

        $evaluation->load([
            'project.rubrics.criteria',
            'project.course',
            'restitutionPair.plan',
            'restitutionPair.consultantGroup',
            'revieweeGroup.submission',
            'revieweeGroup.members',
            'revieweeUser',
            'scores',
        ]);

        return Inertia::render('Student/Evaluations/Show', [
            'evaluation' => $this->formatEvaluation(
                $evaluation,
                includeCriteria: true,
                set: $this->evaluationSet($evaluation, $context),
                excludedGroups: $evaluation->type === EvaluationType::Inter
                    ? $context->excludedNames((int) $evaluation->project_id)
                    : [],
            ),
        ]);
    }

    public function update(Request $request, PeerEvaluation $evaluation): RedirectResponse
    {
        $this->authorizeEvaluation($evaluation);
        $this->assertRestitutionPairIsLive($evaluation);
        $this->assertNotReviewingSelfOrOwnGroup($evaluation);
        $this->assertCurrentTeammate($evaluation);
        $this->assertInterStillOpen($evaluation);

        $context = SameSubjectGroups::forReviewer(
            (int) $evaluation->reviewer_id,
            collect([$evaluation->project_id]),
        );
        $this->assertNotReviewingSameSubject($evaluation, $context);

        if ($evaluation->type->isRestitution()) {
            return $this->updateScale($request, $evaluation);
        }

        $set = $this->evaluationSet($evaluation, $context);

        if ($set->isEmpty() || $set->every(fn (PeerEvaluation $item) => ! $item->isEditable())) {
            return back()->with('success', __('Cette évaluation est déjà enregistrée.'));
        }

        $evaluation->loadMissing('project.rubrics.criteria');
        $criteria = $evaluation->project->rubricFor($evaluation->type)?->criteria ?? collect();
        $pointsToDistribute = $this->pointsToDistribute($evaluation);

        if ($criteria->isEmpty()) {
            abort(422, __('Aucune grille de notation configurée pour ce projet.'));
        }

        $editable = $set->filter(fn (PeerEvaluation $item) => $item->isEditable())->values();
        $rules = ['scores' => ['required', 'array']];

        foreach ($editable as $item) {
            $rules["scores.{$item->id}"] = ['required', 'array'];

            foreach ($criteria as $criterion) {
                $rules["scores.{$item->id}.{$criterion->id}"] = [
                    'required',
                    'integer',
                    'min:0',
                    "max:{$criterion->max_score}",
                ];
            }
        }

        $validator = Validator::make($request->all(), $rules);

        $validator->after(function ($validator) use ($editable, $set, $criteria, $pointsToDistribute): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $given = collect(array_keys($validator->getData()['scores'] ?? []))
                ->map(fn ($id) => (int) $id);
            $allowed = $editable->pluck('id');

            if ($given->diff($allowed)->isNotEmpty() || $allowed->diff($given)->isNotEmpty()) {
                $validator->errors()->add(
                    'scores',
                    __('Indiquez une note pour chaque cible de cette série.'),
                );

                return;
            }

            $locked = $set->reject(fn (PeerEvaluation $item) => $item->isEditable());
            $scores = $validator->getData()['scores'];

            foreach ($criteria as $criterion) {
                $pool = PeerScorePool::size(
                    $set->count(),
                    (int) $criterion->max_score,
                    $pointsToDistribute,
                );
                $sum = $locked->sum(function (PeerEvaluation $item) use ($criterion) {
                    return (int) ($item->scores->firstWhere('rubric_criterion_id', $criterion->id)?->score ?? 0);
                });

                foreach ($editable as $item) {
                    $sum += (int) $scores[$item->id][$criterion->id];
                }

                if ($sum > $pool) {
                    $validator->errors()->add(
                        'scores',
                        __('Le total des points dépasse le budget de :pool pour « :criterion ».', [
                            'pool' => $pool,
                            'criterion' => $criterion->label,
                        ]),
                    );
                }
            }
        });

        $validated = $validator->validate();

        DB::transaction(function () use ($editable, $criteria, $validated) {
            foreach ($editable as $item) {
                foreach ($criteria as $criterion) {
                    $item->scores()->updateOrCreate(
                        ['rubric_criterion_id' => $criterion->id],
                        ['score' => $validated['scores'][$item->id][$criterion->id]],
                    );
                }

                $item->update([
                    'status' => PeerEvaluationStatus::Completed,
                    'submitted_at' => now(),
                    'redo_authorized_at' => null,
                ]);
            }
        });

        $evaluation->loadMissing('project.course');
        $this->activities->record(
            $request->user(),
            $evaluation->project->course,
            CourseActivityAction::SentEvaluation,
            $evaluation->project->title,
        );

        return redirect()
            ->route('student.evaluations.index')
            ->with('success', __('Évaluation enregistrée.'));
    }

    private function updateScale(Request $request, PeerEvaluation $evaluation): RedirectResponse
    {
        if (! $evaluation->isPending()) {
            return back()->with('success', __('Cette évaluation est déjà enregistrée.'));
        }

        $evaluation->loadMissing('project.rubrics.criteria');
        $criteria = $evaluation->project->rubricFor($evaluation->type)?->criteria ?? collect();

        if ($criteria->isEmpty()) {
            abort(422, __('Aucune grille de notation configurée pour ce projet.'));
        }

        $rules = [
            'scores' => ['required', 'array'],
            "scores.{$evaluation->id}" => ['required', 'array'],
        ];

        foreach ($criteria as $criterion) {
            $rules["scores.{$evaluation->id}.{$criterion->id}"] = [
                'required',
                'integer',
                'min:1',
                'max:'.RestitutionGrids::SCALE,
            ];
        }

        $validated = Validator::make($request->all(), $rules, [
            "scores.{$evaluation->id}.required" => __('Indiquez une note de 1 à :max pour chaque critère.', [
                'max' => RestitutionGrids::SCALE,
            ]),
            "scores.{$evaluation->id}.*.required" => __('Indiquez une note de 1 à :max pour chaque critère.', [
                'max' => RestitutionGrids::SCALE,
            ]),
            "scores.{$evaluation->id}.*.integer" => __('La note est un entier de 1 à :max.', [
                'max' => RestitutionGrids::SCALE,
            ]),
            "scores.{$evaluation->id}.*.min" => __('La note est un entier de 1 à :max.', [
                'max' => RestitutionGrids::SCALE,
            ]),
            "scores.{$evaluation->id}.*.max" => __('La note est un entier de 1 à :max.', [
                'max' => RestitutionGrids::SCALE,
            ]),
        ])->validate();

        DB::transaction(function () use ($evaluation, $criteria, $validated) {
            foreach ($criteria as $criterion) {
                $evaluation->scores()->updateOrCreate(
                    ['rubric_criterion_id' => $criterion->id],
                    ['score' => $validated['scores'][$evaluation->id][$criterion->id]],
                );
            }

            $evaluation->update([
                'status' => PeerEvaluationStatus::Completed,
                'submitted_at' => now(),
            ]);
        });

        $evaluation->loadMissing('project.course');
        $this->activities->record(
            $request->user(),
            $evaluation->project->course,
            CourseActivityAction::SentEvaluation,
            $evaluation->project->title,
        );

        return redirect()
            ->route('student.evaluations.index')
            ->with('success', __('Évaluation enregistrée.'));
    }

    private function authorizeEvaluation(PeerEvaluation $evaluation): void
    {
        if ($evaluation->reviewer_id !== auth()->id()) {
            abort(403);
        }
    }

    private function assertNotReviewingSelfOrOwnGroup(PeerEvaluation $evaluation): void
    {
        if (! $this->reviewsSelfOrOwnGroup($evaluation)) {
            return;
        }

        abort(403, $evaluation->type === EvaluationType::Intra
            ? __('Vous ne pouvez pas vous évaluer vous-même.')
            : __('Vous ne pouvez pas évaluer votre propre groupe.'));
    }

    private function assertCurrentTeammate(PeerEvaluation $evaluation): void
    {
        if (IntraMembership::counts($evaluation)) {
            return;
        }

        abort(403, __('Vous ne pouvez plus noter ce coéquipier : vous n\'êtes plus dans le même groupe.'));
    }

    private function assertNotReviewingSameSubject(PeerEvaluation $evaluation, SameSubjectGroups $context): void
    {
        if (! $context->blocks($evaluation)) {
            return;
        }

        abort(403, __('Vous ne pouvez pas évaluer un groupe qui a reçu le même sujet.'));
    }

    /**
     * @param  Collection<int, int>  $restitutionProjects
     */
    private function assertRestitutionPairIsLive(PeerEvaluation $evaluation): void
    {
        $evaluation->loadMissing('restitutionPair');

        if ($evaluation->staysInLivePairing()) {
            return;
        }

        abort(403, __('Cette paire ne fait plus partie de la restitution.'));
    }

    private function interClosedByRestitution(PeerEvaluation $evaluation, Collection $restitutionProjects): bool
    {
        return $evaluation->type === EvaluationType::Inter
            && $restitutionProjects->contains($evaluation->project_id);
    }

    private function assertInterStillOpen(PeerEvaluation $evaluation): void
    {
        if ($evaluation->type !== EvaluationType::Inter) {
            return;
        }

        if (RestitutionPlan::query()->where('project_id', $evaluation->project_id)->exists()) {
            abort(403, __('Ce projet utilise une restitution. L\'évaluation inter-groupe automatique est fermée.'));
        }
    }

    private function reviewsSelfOrOwnGroup(PeerEvaluation $evaluation): bool
    {
        if ($evaluation->type === EvaluationType::Intra) {
            return (int) $evaluation->reviewee_user_id === (int) $evaluation->reviewer_id;
        }

        $evaluation->loadMissing('revieweeGroup.members');

        return (bool) $evaluation->revieweeGroup?->members->contains('id', $evaluation->reviewer_id);
    }

    /**
     * @return Collection<int, PeerEvaluation>
     */
    private function evaluationSet(PeerEvaluation $evaluation, ?SameSubjectGroups $context = null): Collection
    {
        if ($evaluation->type->isRestitution()) {
            $evaluation->loadMissing(['revieweeGroup', 'revieweeUser', 'scores', 'project']);

            return collect([$evaluation]);
        }

        $context ??= SameSubjectGroups::forReviewer(
            (int) $evaluation->reviewer_id,
            collect([$evaluation->project_id]),
        );

        $groups = IntraMembership::groupsForProjects([(int) $evaluation->project_id]);

        return PeerEvaluation::query()
            ->where('reviewer_id', $evaluation->reviewer_id)
            ->where('project_id', $evaluation->project_id)
            ->where('type', $evaluation->type)
            ->with([
                'revieweeGroup.members',
                'revieweeGroup.submission',
                'revieweeUser',
                'scores',
                'project',
            ])
            ->get()
            ->reject(fn (PeerEvaluation $item) => $this->reviewsSelfOrOwnGroup($item))
            ->reject(fn (PeerEvaluation $item) => $context->blocks($item))
            ->reject(fn (PeerEvaluation $item) => ! IntraMembership::current($item, $groups))
            ->sortBy(fn (PeerEvaluation $item) => mb_strtolower($this->targetLabel($item) ?? ''))
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $evaluations
     * @return Collection<int, array<string, mixed>>
     */
    private function groupIntoSets(Collection $evaluations): Collection
    {
        return $evaluations
            ->groupBy(fn (array $evaluation) => ($evaluation['mode'] ?? 'pool') === 'scale'
                ? 'scale-'.$evaluation['id']
                : $evaluation['project']['id'].'-'.$evaluation['type'])
            ->map(function (Collection $items) {
                $first = $items->first();
                $entry = $items->firstWhere('status', PeerEvaluationStatus::Pending->value)
                    ?? $items->firstWhere('redo_authorized', true)
                    ?? $first;
                $open = $items->contains(
                    fn (array $evaluation) => $evaluation['status'] === PeerEvaluationStatus::Pending->value
                        || ($evaluation['redo_authorized'] ?? false),
                );
                $redo = $items->contains(fn (array $evaluation) => $evaluation['redo_authorized'] ?? false);

                return [
                    'id' => $entry['id'],
                    'type' => $first['type'],
                    'type_label' => $first['type_label'],
                    'mode' => $first['mode'],
                    'round' => $first['round'],
                    'reviewer_role' => $first['reviewer_role'],
                    'status' => $open
                        ? PeerEvaluationStatus::Pending->value
                        : PeerEvaluationStatus::Completed->value,
                    'status_label' => $open
                        ? ($redo && $items->every(
                            fn (array $evaluation) => ($evaluation['redo_authorized'] ?? false)
                                || $evaluation['status'] === PeerEvaluationStatus::Completed->value,
                        )
                            ? __('À modifier')
                            : PeerEvaluationStatus::Pending->label())
                        : PeerEvaluationStatus::Completed->label(),
                    'redo_authorized' => $redo,
                    'project' => $first['project'],
                    'targets' => $items->pluck('target_label')->filter()->values(),
                    'target_count' => $items->count(),
                    'excluded_groups' => array_values($first['excluded_groups'] ?? []),
                ];
            })
            ->values();
    }

    /**
     * @param  Collection<int, PeerEvaluation>|null  $set
     * @param  list<string>  $excludedGroups
     * @return array<string, mixed>
     */
    private function formatEvaluation(
        PeerEvaluation $evaluation,
        bool $includeCriteria = false,
        ?Collection $set = null,
        array $excludedGroups = [],
    ): array {
        $data = [
            'id' => $evaluation->id,
            'type' => $evaluation->type->value,
            'type_label' => $evaluation->type->label(),
            'mode' => $evaluation->type->isRestitution() ? 'scale' : 'pool',
            'round' => $evaluation->restitutionPair?->round,
            'reviewer_role' => $evaluation->type->reviewerRole(),
            'status' => $evaluation->status->value,
            'status_label' => $evaluation->status->label(),
            'redo_authorized' => $evaluation->redoIsAuthorized(),
            'target_label' => $this->targetLabel($evaluation),
            'excluded_groups' => array_values($excludedGroups),
            'project' => [
                'id' => $evaluation->project->id,
                'title' => $evaluation->project->title,
                'ends_at' => $evaluation->project->ends_at?->format('d/m/Y H:i'),
            ],
            'submission_status' => $this->deliverables->displayStatus($evaluation->revieweeGroup?->submission)?->label(),
        ];

        if ($includeCriteria) {
            $criteria = $evaluation->project->rubricFor($evaluation->type)?->criteria ?? collect();
            $set ??= collect([$evaluation]);
            $existingScores = $evaluation->scores->keyBy('rubric_criterion_id');
            $targetCount = $set->count();
            $pointsToDistribute = $this->pointsToDistribute($evaluation);
            $setHasRedo = $set->contains(fn (PeerEvaluation $item) => $item->redoIsAuthorized());

            $data['redo_authorized'] = $setHasRedo;
            $data['criteria'] = $criteria->map(fn ($criterion) => [
                'id' => $criterion->id,
                'label' => $criterion->label,
                'weight' => $criterion->weight,
                'max_score' => $criterion->max_score,
                'pool' => PeerScorePool::size(
                    $targetCount,
                    (int) $criterion->max_score,
                    $pointsToDistribute,
                ),
                'score' => $existingScores->get($criterion->id)?->score ?? 0,
            ])->values();

            $data['targets'] = $set->map(fn (PeerEvaluation $item) => [
                'id' => $item->id,
                'label' => $this->targetLabel($item),
                'status' => $item->status->value,
                'read_only' => ! $item->isEditable(),
                'redo_authorized' => $item->redoIsAuthorized(),
                'scores' => $criteria->mapWithKeys(fn ($criterion) => [
                    $criterion->id => (int) ($item->scores->firstWhere('rubric_criterion_id', $criterion->id)?->score ?? 0),
                ])->all(),
                'deliverable' => $item->type === EvaluationType::Inter
                    ? $this->deliverables->present($item->project, $item->revieweeGroup?->submission)
                    : null,
            ])->values();

            if ($evaluation->type === EvaluationType::Inter) {
                $data['deliverable'] = $this->deliverables->present(
                    $evaluation->project,
                    $evaluation->revieweeGroup?->submission,
                );
            }

            $pair = $evaluation->restitutionPair;

            if (
                $evaluation->type === EvaluationType::Consultant
                && $pair?->isLive()
                && $pair->plan?->isLaunched()
            ) {
                $data['subject'] = [
                    'name' => $pair->consultantGroup?->subject_original_name,
                    'url' => route('student.restitutions.subject', $pair),
                ];
            }
        }

        return $data;
    }

    private function pointsToDistribute(PeerEvaluation $evaluation): ?int
    {
        if ($evaluation->type->isRestitution()) {
            return null;
        }

        $points = $evaluation->project->rubricFor($evaluation->type)?->points_to_distribute;

        return $points === null ? null : (int) $points;
    }

    private function targetLabel(PeerEvaluation $evaluation): ?string
    {
        return $evaluation->type === EvaluationType::Intra
            ? $evaluation->revieweeUser?->name
            : $evaluation->revieweeGroup?->name;
    }
}
