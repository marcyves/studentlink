<?php

namespace App\Support;

use App\Enums\EvaluationType;
use App\Enums\PeerEvaluationStatus;
use App\Models\Course;
use App\Models\PeerEvaluation;
use App\Models\RestitutionPair;

/**
 * Whether each enrolled student has scored their current teammates and their
 * live restitution rounds. A missing group, teammate, round, or role is not
 * reported as "not scored".
 */
class CourseStudentScoring
{
    /**
     * @return array<int, array{
     *     intra: array{state: string, role: null},
     *     round1: array{state: string, role: ?string},
     *     round2: array{state: string, role: ?string}
     * }>
     */
    public function forCourse(Course $course): array
    {
        $course->loadMissing([
            'students',
            'projects.groups.members',
            'projects.restitutionPlan.livePairs',
        ]);

        $enrolled = [];

        foreach ($course->students as $student) {
            $enrolled[(int) $student->id] = true;
        }

        $memberships = [];
        $projectIds = [];
        $membersByGroup = [];
        $studentsByProject = [];

        foreach ($course->projects as $project) {
            $projectId = (int) $project->id;
            $projectIds[] = $projectId;

            foreach ($project->groups as $group) {
                $memberIds = [];

                foreach ($group->members as $member) {
                    $memberIds[] = (int) $member->id;
                }

                $membersByGroup[(int) $group->id] = $memberIds;

                foreach ($memberIds as $memberId) {
                    if (! isset($enrolled[$memberId])) {
                        continue;
                    }

                    $studentsByProject[$projectId][$memberId] = true;
                    $memberships[$memberId][] = [
                        'project_id' => $projectId,
                        'teammates' => array_values(array_filter(
                            $memberIds,
                            fn (int $id): bool => $id !== $memberId,
                        )),
                    ];
                }
            }
        }

        $completed = $this->completed($projectIds, array_keys($enrolled));
        $roundExists = [];
        $duties = [];

        foreach ($course->projects as $project) {
            $plan = $project->restitutionPlan;

            if ($plan === null || ! $plan->isLaunched()) {
                continue;
            }

            $projectId = (int) $project->id;

            foreach ($plan->livePairs as $pair) {
                $round = (int) $pair->round;

                if ($round !== 1 && $round !== 2) {
                    continue;
                }

                foreach (array_keys($studentsByProject[$projectId] ?? []) as $studentId) {
                    $roundExists[$studentId][$round] = true;
                }

                $this->dutiesFor(
                    $duties,
                    $completed,
                    $pair,
                    $membersByGroup[(int) $pair->consultant_group_id] ?? [],
                    $enrolled,
                    'consultant',
                    EvaluationType::Direction,
                    $round,
                );
                $this->dutiesFor(
                    $duties,
                    $completed,
                    $pair,
                    $membersByGroup[(int) $pair->direction_group_id] ?? [],
                    $enrolled,
                    'direction',
                    EvaluationType::Consultant,
                    $round,
                );
            }
        }

        $statuses = [];

        foreach (array_keys($enrolled) as $studentId) {
            $hasGroup = isset($memberships[$studentId]);
            $statuses[$studentId] = [
                'intra' => $this->intra($hasGroup, $memberships[$studentId] ?? [], $completed[$studentId]['intra'] ?? []),
                'round1' => $this->round($hasGroup, isset($roundExists[$studentId][1]), $duties[$studentId][1] ?? []),
                'round2' => $this->round($hasGroup, isset($roundExists[$studentId][2]), $duties[$studentId][2] ?? []),
            ];
        }

        return $statuses;
    }

    /**
     * @param  list<int>  $projectIds
     * @param  list<int>  $studentIds
     * @return array<int, array{intra?: array<int, array<int, true>>, round?: array<int, array<string, true>>}>
     */
    private function completed(array $projectIds, array $studentIds): array
    {
        if ($projectIds === [] || $studentIds === []) {
            return [];
        }

        $rows = PeerEvaluation::query()
            ->whereIn('project_id', $projectIds)
            ->whereIn('reviewer_id', $studentIds)
            ->where('status', PeerEvaluationStatus::Completed)
            ->whereIn('type', [
                EvaluationType::Intra,
                EvaluationType::Consultant,
                EvaluationType::Direction,
            ])
            ->get(['reviewer_id', 'project_id', 'type', 'reviewee_user_id', 'restitution_pair_id']);

        $index = [];

        foreach ($rows as $row) {
            $reviewerId = (int) $row->reviewer_id;

            if ($row->type === EvaluationType::Intra) {
                if ($row->reviewee_user_id === null) {
                    continue;
                }

                $index[$reviewerId]['intra'][(int) $row->project_id][(int) $row->reviewee_user_id] = true;

                continue;
            }

            if ($row->restitution_pair_id === null) {
                continue;
            }

            $index[$reviewerId]['round'][(int) $row->restitution_pair_id][$row->type->value] = true;
        }

        return $index;
    }

    /**
     * @param  array<int, array<int, list<array{role: string, done: bool}>>>  $duties
     * @param  array<int, array{intra?: array<int, array<int, true>>, round?: array<int, array<string, true>>}>  $completed
     * @param  list<int>  $memberIds
     * @param  array<int, true>  $enrolled
     */
    private function dutiesFor(
        array &$duties,
        array $completed,
        RestitutionPair $pair,
        array $memberIds,
        array $enrolled,
        string $role,
        EvaluationType $type,
        int $round,
    ): void {
        foreach ($memberIds as $memberId) {
            if (! isset($enrolled[$memberId])) {
                continue;
            }

            $duties[$memberId][$round][] = [
                'role' => $role,
                'done' => isset($completed[$memberId]['round'][(int) $pair->id][$type->value]),
            ];
        }
    }

    /**
     * @param  list<array{project_id: int, teammates: list<int>}>  $memberships
     * @param  array<int, array<int, true>>  $done
     * @return array{state: string, role: null}
     */
    private function intra(bool $hasGroup, array $memberships, array $done): array
    {
        if (! $hasGroup) {
            return $this->cell('no_group');
        }

        $expected = 0;

        foreach ($memberships as $membership) {
            foreach ($membership['teammates'] as $teammateId) {
                $expected++;

                if (! isset($done[$membership['project_id']][$teammateId])) {
                    return $this->cell('pending');
                }
            }
        }

        return $this->cell($expected === 0 ? 'no_teammates' : 'done');
    }

    /**
     * @param  list<array{role: string, done: bool}>  $duties
     * @return array{state: string, role: ?string}
     */
    private function round(bool $hasGroup, bool $roundExists, array $duties): array
    {
        if (! $hasGroup) {
            return $this->cell('no_group');
        }

        if ($duties === []) {
            return $this->cell($roundExists ? 'no_role' : 'no_round');
        }

        $open = array_values(array_filter(
            $duties,
            fn (array $duty): bool => ! $duty['done'],
        ));

        return [
            'state' => $open === [] ? 'done' : 'pending',
            'role' => $this->role($open === [] ? $duties : $open),
        ];
    }

    /**
     * @param  list<array{role: string, done: bool}>  $duties
     */
    private function role(array $duties): string
    {
        $roles = [];

        foreach ($duties as $duty) {
            $roles[$duty['role']] = true;
        }

        $consultant = isset($roles['consultant']);
        $direction = isset($roles['direction']);

        if ($consultant && $direction) {
            return 'both';
        }

        return $consultant ? 'consultant' : 'direction';
    }

    /**
     * @return array{state: string, role: null}
     */
    private function cell(string $state): array
    {
        return [
            'state' => $state,
            'role' => null,
        ];
    }
}
