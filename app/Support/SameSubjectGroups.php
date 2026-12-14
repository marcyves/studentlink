<?php

namespace App\Support;

use App\Enums\EvaluationType;
use App\Enums\SubjectMode;
use App\Models\Group;
use App\Models\PeerEvaluation;
use App\Models\Project;
use Illuminate\Support\Collection;

/**
 * On a multi-subject project, groups that store the same subject file
 * must not peer-evaluate one another. A single subject shared by the
 * whole project does not hide any group.
 */
class SameSubjectGroups
{
    /**
     * @param  Collection<int, Project>  $projects
     * @param  Collection<int, Collection<int, Group>>  $reviewerGroups
     * @param  Collection<int, Collection<int, Group>>  $groups
     */
    private function __construct(
        private Collection $projects,
        private Collection $reviewerGroups,
        private Collection $groups,
    ) {}

    /**
     * @param  Collection<int, int|string>|array<int, int|string>  $projectIds
     */
    public static function forReviewer(int $reviewerId, Collection|array $projectIds): self
    {
        $projectIds = collect($projectIds)->map(fn ($id) => (int) $id)->unique()->filter()->values();

        if ($projectIds->isEmpty()) {
            return new self(collect(), collect(), collect());
        }

        return new self(
            Project::query()->whereIn('id', $projectIds)->get()->keyBy('id'),
            Group::query()
                ->whereIn('project_id', $projectIds)
                ->whereHas('members', fn ($query) => $query->where('users.id', $reviewerId))
                ->get()
                ->groupBy('project_id'),
            Group::query()
                ->whereIn('project_id', $projectIds)
                ->get()
                ->groupBy('project_id'),
        );
    }

    public static function share(?Project $project, ?Group $left, ?Group $right): bool
    {
        if ($project === null || $project->subjectMode() !== SubjectMode::PerGroup) {
            return false;
        }

        if ($left === null || $right === null || (int) $left->id === (int) $right->id) {
            return false;
        }

        $path = $left->subject_file_path;

        return filled($path) && $path === $right->subject_file_path;
    }

    /**
     * @param  iterable<Group>  $reviewerGroups
     */
    public static function blockedByMembership(?Project $project, iterable $reviewerGroups, ?Group $target): bool
    {
        foreach ($reviewerGroups as $group) {
            if (self::share($project, $group, $target)) {
                return true;
            }
        }

        return false;
    }

    public function blocks(PeerEvaluation $evaluation): bool
    {
        if ($evaluation->type !== EvaluationType::Inter) {
            return false;
        }

        $evaluation->loadMissing('revieweeGroup');

        return self::blockedByMembership(
            $this->projects->get($evaluation->project_id) ?? $evaluation->project,
            $this->reviewerGroups->get($evaluation->project_id, collect()),
            $evaluation->revieweeGroup,
        );
    }

    /**
     * Names of the other groups that received the reviewer's subject.
     *
     * @return list<string>
     */
    public function excludedNames(int $projectId): array
    {
        $project = $this->projects->get($projectId);

        if ($project === null || $project->subjectMode() !== SubjectMode::PerGroup) {
            return [];
        }

        $mine = $this->reviewerGroups->get($projectId, collect());
        $paths = $mine
            ->pluck('subject_file_path')
            ->filter(fn ($path) => filled($path))
            ->unique()
            ->values();

        if ($paths->isEmpty()) {
            return [];
        }

        $ownIds = $mine->pluck('id')->map(fn ($id) => (int) $id)->all();

        return $this->groups->get($projectId, collect())
            ->reject(fn (Group $group) => in_array((int) $group->id, $ownIds, true))
            ->filter(fn (Group $group) => filled($group->subject_file_path) && $paths->contains($group->subject_file_path))
            ->sortBy(fn (Group $group) => mb_strtolower($group->name))
            ->pluck('name')
            ->values()
            ->all();
    }

    /**
     * @return list<array{project_id: int, project: string, groups: list<string>}>
     */
    public function exclusions(): array
    {
        return $this->reviewerGroups
            ->keys()
            ->map(function ($projectId) {
                $projectId = (int) $projectId;
                $names = $this->excludedNames($projectId);

                if ($names === []) {
                    return null;
                }

                return [
                    'project_id' => $projectId,
                    'project' => $this->projects->get($projectId)?->title ?? '',
                    'groups' => $names,
                ];
            })
            ->filter()
            ->sortBy(fn (array $row) => mb_strtolower($row['project']))
            ->values()
            ->all();
    }
}
