<?php

namespace App\Http\Controllers\Professor;

use App\Enums\RubricKind;
use App\Enums\SubjectMode;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Project;
use App\Models\RestitutionPlan;
use App\Models\Rubric;
use App\Services\RestitutionService;
use App\Support\RestitutionGrids;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class RestitutionController extends Controller
{
    public function __construct(private RestitutionService $restitutions) {}

    public function edit(Project $project): Response
    {
        $project = $this->authorizeProject($project);
        $project->load([
            'course',
            'groups' => fn ($query) => $query->withCount('members'),
            'rubric.criteria',
            'rubrics.criteria',
            'restitutionPlan.livePairs',
        ]);

        $plan = $project->restitutionPlan;

        return Inertia::render('Professor/Restitutions/Edit', [
            'project' => [
                'id' => $project->id,
                'title' => $project->title,
                'course' => $project->course->title,
                'launched' => $plan?->isLaunched() ?? false,
                'launched_at' => $plan?->launched_at?->timezone('Europe/Paris')->format('d/m/Y H:i'),
                'intra' => [
                    'criteria_count' => $project->rubric?->criteria->count() ?? 0,
                ],
            ],
            'groups' => $project->groups
                ->sortBy(fn (Group $group) => mb_strtolower($group->name))
                ->values()
                ->map(fn (Group $group) => [
                    'id' => $group->id,
                    'name' => $group->name,
                    'members_count' => (int) $group->members_count,
                    'subject_name' => $group->subject_original_name,
                    'subject_available' => filled($group->subject_file_path),
                ]),
            'rounds' => $this->rounds($plan),
            'allow_repeat_presenters' => $this->repeatsPresenter($plan),
            'consultant_criteria' => $this->criteria(
                $project,
                RubricKind::Consultant,
                RestitutionGrids::consultantLabels(),
            ),
            'direction_criteria' => $this->criteria(
                $project,
                RubricKind::Direction,
                RestitutionGrids::directionLabels(),
            ),
        ]);
    }

    public function update(Request $request, Project $project): RedirectResponse
    {
        $project = $this->authorizeProject($project);
        $plan = $this->restitutions->save($project, $request->all(), launch: false);

        return redirect()
            ->route('professor.restitutions.edit', $project)
            ->with('success', $plan->isLaunched()
                ? __('Appariement mis à jour. Les étudiants voient la nouvelle répartition.')
                : __('Appariement enregistré. Les étudiants ne le voient pas encore.'));
    }

    public function launch(Request $request, Project $project): RedirectResponse
    {
        $project = $this->authorizeProject($project);
        $this->restitutions->save($project, $request->all(), launch: true);

        return redirect()
            ->route('professor.restitutions.edit', $project)
            ->with('success', __('Restitution lancée. Chaque équipe voit son rôle. La direction peut télécharger le sujet des consultants.'));
    }

    private function authorizeProject(Project $project): Project
    {
        $project->loadMissing('course');

        if ($project->course->professor_id !== auth()->id()) {
            abort(403);
        }

        if ($project->subjectMode() !== SubjectMode::PerGroup) {
            abort(404);
        }

        return $project;
    }

    /**
     * @return list<array{pairs: list<array{consultant_group_id: int|string, direction_group_id: int|string}>}>
     */
    private function rounds(?RestitutionPlan $plan): array
    {
        $pairs = $plan?->livePairs;

        if ($plan === null || $pairs === null || $pairs->isEmpty()) {
            return [[
                'pairs' => [[
                    'consultant_group_id' => '',
                    'direction_group_id' => '',
                ]],
            ]];
        }

        return $pairs
            ->groupBy('round')
            ->sortKeys()
            ->map(fn ($pairs) => [
                'pairs' => $pairs->map(fn ($pair) => [
                    'consultant_group_id' => $pair->consultant_group_id,
                    'direction_group_id' => $pair->direction_group_id,
                ])->values()->all(),
            ])
            ->values()
            ->all();
    }

    private function repeatsPresenter(?RestitutionPlan $plan): bool
    {
        $pairs = $plan?->livePairs;

        if ($pairs === null || $pairs->isEmpty()) {
            return false;
        }

        $presented = [];

        foreach ($pairs->groupBy(fn ($pair) => (int) $pair->round)->sortKeys() as $round => $roundPairs) {
            foreach ($roundPairs as $pair) {
                if ((int) $round > 1 && isset($presented[(int) $pair->consultant_group_id])) {
                    return true;
                }
            }

            foreach ($roundPairs as $pair) {
                $presented[(int) $pair->consultant_group_id] = true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $defaults
     * @return list<array{id: int|null, label: string}>
     */
    private function criteria(Project $project, RubricKind $kind, array $defaults): array
    {
        $rubric = $project->rubrics->first(fn (Rubric $item) => $item->kind === $kind);

        if ($rubric === null || $rubric->criteria->isEmpty()) {
            return array_map(
                fn (string $label) => ['id' => null, 'label' => $label],
                $defaults,
            );
        }

        return $rubric->criteria
            ->map(fn ($criterion) => [
                'id' => $criterion->id,
                'label' => $criterion->label,
            ])
            ->values()
            ->all();
    }
}
