<?php

namespace App\Support;

use App\Enums\EvaluationType;
use App\Models\Group;
use App\Models\PeerEvaluation;
use Illuminate\Support\Collection;

/**
 * Intra-group scores follow who is in the group now.
 * A review counts only while the reviewer and the reviewee still share
 * a group on that project. The stored review stays, and stays unused.
 */
class IntraMembership
{
    /**
     * @param  Collection<int, Collection<int, Group>>  $groupsByProject
     */
    public static function current(PeerEvaluation $evaluation, Collection $groupsByProject): bool
    {
        if ($evaluation->type !== EvaluationType::Intra) {
            return true;
        }

        return self::together(
            $groupsByProject->get((int) $evaluation->project_id, collect()),
            (int) $evaluation->reviewer_id,
            $evaluation->reviewee_user_id === null ? null : (int) $evaluation->reviewee_user_id,
        );
    }

    public static function counts(PeerEvaluation $evaluation): bool
    {
        if ($evaluation->type !== EvaluationType::Intra) {
            return true;
        }

        return self::current(
            $evaluation,
            self::groupsForProjects([(int) $evaluation->project_id]),
        );
    }

    /**
     * @param  iterable<int, Group>  $groups  members already loaded
     */
    public static function together(iterable $groups, int $reviewerId, ?int $revieweeId): bool
    {
        if ($revieweeId === null || $reviewerId === $revieweeId) {
            return false;
        }

        foreach ($groups as $group) {
            $ids = [];

            foreach ($group->members as $member) {
                $ids[(int) $member->id] = true;
            }

            if (isset($ids[$reviewerId], $ids[$revieweeId])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  iterable<int, int|string>  $projectIds
     * @return Collection<int, Collection<int, Group>>
     */
    public static function groupsForProjects(iterable $projectIds): Collection
    {
        $ids = collect($projectIds)->map(fn ($id) => (int) $id)->unique()->filter()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        return Group::query()
            ->whereIn('project_id', $ids)
            ->with('members')
            ->get()
            ->groupBy(fn (Group $group) => (int) $group->project_id);
    }
}
