<?php

namespace App\Services;

use App\Enums\EvaluationType;
use App\Enums\PeerEvaluationStatus;
use App\Models\Group;
use App\Models\PeerEvaluation;
use App\Models\Project;
use App\Support\SameSubjectGroups;

class PeerEvaluationSyncService
{
    public function syncForProject(Project $project): void
    {
        $project->load([
            'groups.members',
            'restitutionPlan.livePairs.consultantGroup.members',
            'restitutionPlan.livePairs.directionGroup.members',
        ]);

        $groups = $project->groups;

        if ($groups->count() >= 1) {
            foreach ($groups as $reviewerGroup) {
                foreach ($reviewerGroup->members as $reviewer) {
                    $this->syncIntraEvaluations($project, $reviewerGroup, $reviewer);
                    if ($project->restitutionPlan === null) {
                        $this->syncInterEvaluations($project, $reviewerGroup, $reviewer, $groups);
                    }
                }
            }
        }

        $this->syncRestitutionEvaluations($project);
    }

    public function syncForUserProjects(int $userId): void
    {
        $projectIds = Group::query()
            ->whereHas('members', fn ($q) => $q->where('users.id', $userId))
            ->pluck('project_id')
            ->unique();

        Project::query()
            ->whereIn('id', $projectIds)
            ->each(fn (Project $project) => $this->syncForProject($project));
    }

    private function syncIntraEvaluations(Project $project, $reviewerGroup, $reviewer): void
    {
        foreach ($reviewerGroup->members as $member) {
            if ($member->id === $reviewer->id) {
                continue;
            }

            PeerEvaluation::firstOrCreate(
                [
                    'project_id' => $project->id,
                    'reviewer_id' => $reviewer->id,
                    'type' => EvaluationType::Intra,
                    'reviewee_user_id' => $member->id,
                ],
                [
                    'status' => PeerEvaluationStatus::Pending,
                ],
            );
        }
    }

    private function syncInterEvaluations(Project $project, $reviewerGroup, $reviewer, $groups): void
    {
        foreach ($groups as $targetGroup) {
            if ($targetGroup->id === $reviewerGroup->id) {
                continue;
            }

            if (SameSubjectGroups::share($project, $reviewerGroup, $targetGroup)) {
                continue;
            }

            PeerEvaluation::firstOrCreate(
                [
                    'project_id' => $project->id,
                    'reviewer_id' => $reviewer->id,
                    'type' => EvaluationType::Inter,
                    'reviewee_group_id' => $targetGroup->id,
                ],
                [
                    'status' => PeerEvaluationStatus::Pending,
                ],
            );
        }
    }

    private function syncRestitutionEvaluations(Project $project): void
    {
        $plan = $project->restitutionPlan;

        if ($plan === null || ! $plan->isLaunched()) {
            return;
        }

        foreach ($plan->livePairs as $pair) {
            foreach ($pair->directionGroup?->members ?? [] as $reviewer) {
                PeerEvaluation::firstOrCreate(
                    [
                        'project_id' => $project->id,
                        'reviewer_id' => $reviewer->id,
                        'type' => EvaluationType::Consultant,
                        'restitution_pair_id' => $pair->id,
                        'reviewee_group_id' => $pair->consultant_group_id,
                    ],
                    [
                        'status' => PeerEvaluationStatus::Pending,
                    ],
                );
            }

            foreach ($pair->consultantGroup?->members ?? [] as $reviewer) {
                PeerEvaluation::firstOrCreate(
                    [
                        'project_id' => $project->id,
                        'reviewer_id' => $reviewer->id,
                        'type' => EvaluationType::Direction,
                        'restitution_pair_id' => $pair->id,
                        'reviewee_group_id' => $pair->direction_group_id,
                    ],
                    [
                        'status' => PeerEvaluationStatus::Pending,
                    ],
                );
            }
        }
    }
}
