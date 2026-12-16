<?php

namespace App\Services;

use App\Enums\EvaluationType;
use App\Models\Group;
use App\Models\PeerEvaluation;
use App\Models\Project;
use App\Support\IntraMembership;
use App\Support\PeerWeightedNote;
use App\Support\SameSubjectGroups;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GradeExportService
{
    public function exportProjectCsv(Project $project): StreamedResponse
    {
        $project->load([
            'course',
            'groups.members',
            'rubric.criteria',
        ]);

        $filename = 'studentlink-'.str($project->title)->slug().'-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($project) {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, [
                __('Groupe'),
                __('Étudiant'),
                __('Email'),
                __('Type évaluation'),
                __('Cible'),
                __('Critère'),
                __('Score'),
                __('Max'),
                __('Poids %'),
                __('Évaluateur'),
                __('Date'),
            ], ';');

            $evaluations = PeerEvaluation::query()
                ->where('project_id', $project->id)
                ->where('status', 'completed')
                ->with([
                    'reviewer',
                    'revieweeGroup',
                    'revieweeUser',
                    'restitutionPair',
                    'scores.criterion',
                ])
                ->orderBy('id')
                ->get()
                ->reject(fn (PeerEvaluation $evaluation) => $this->sameSubjectReview($project, $evaluation))
                ->reject(fn (PeerEvaluation $evaluation) => $this->formerTeammateReview($project, $evaluation))
                ->reject(fn (PeerEvaluation $evaluation) => ! $evaluation->staysInLivePairing())
                ->values();

            foreach ($evaluations as $evaluation) {
                $this->writeRawScores($handle, $project, $evaluation);
            }

            $this->writeWeightedSummaries($handle, $project, $evaluations);

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function weightedNote(PeerEvaluation $evaluation): ?float
    {
        return PeerWeightedNote::of($evaluation);
    }

    private function formatNote(float $note): string
    {
        return number_format($note, 2, ',', '');
    }

    /**
     * @param  resource  $handle
     */
    private function writeRawScores($handle, Project $project, PeerEvaluation $evaluation): void
    {
        $target = $evaluation->type->targetsGroup()
            ? $evaluation->revieweeGroup?->name
            : $evaluation->revieweeUser?->name;

        if ($evaluation->type->isRestitution() && $evaluation->restitutionPair !== null) {
            $target = __('Manche :round · :team', [
                'round' => $evaluation->restitutionPair->round,
                'team' => $target,
            ]);
        }

        foreach ($evaluation->scores as $score) {
            if ($score->criterion === null) {
                continue;
            }

            fputcsv($handle, [
                $this->memberGroupName($project, $evaluation),
                $evaluation->revieweeUser?->name ?? '—',
                $evaluation->revieweeUser?->email ?? '—',
                $evaluation->type->label(),
                $target,
                $score->criterion->label,
                $score->score,
                $score->criterion->max_score,
                $evaluation->type->isRestitution() ? '—' : $score->criterion->weight,
                $evaluation->reviewer->name,
                $evaluation->submitted_at?->format('d/m/Y H:i'),
            ], ';');
        }
    }

    /**
     * @param  resource  $handle
     * @param  Collection<int, PeerEvaluation>  $evaluations
     */
    private function writeWeightedSummaries($handle, Project $project, Collection $evaluations): void
    {
        fwrite($handle, "\n");
        fputcsv($handle, [__('Moyenne pondérée par étudiant (intra-groupe)')], ';');
        fputcsv($handle, [
            __('Groupe'),
            __('Étudiant'),
            __('Email'),
            __('Note pondérée (/100)'),
            __('Nombre d\'évaluations'),
        ], ';');

        $evaluations
            ->filter(fn (PeerEvaluation $evaluation) => $evaluation->type === EvaluationType::Intra
                && $evaluation->reviewee_user_id !== null)
            ->groupBy('reviewee_user_id')
            ->map(function (Collection $group) use ($project) {
                $notes = $this->notesFor($group);

                if ($notes->isEmpty()) {
                    return null;
                }

                $evaluation = $group->first();
                $student = $evaluation->revieweeUser;

                return [
                    $this->memberGroupName($project, $evaluation),
                    $student?->name ?? '—',
                    $student?->email ?? '—',
                    $this->formatNote((float) $notes->avg()),
                    $notes->count(),
                ];
            })
            ->filter()
            ->sortBy(fn (array $row) => $row[1])
            ->each(fn (array $row) => fputcsv($handle, $row, ';'));

        fwrite($handle, "\n");
        fputcsv($handle, [__('Moyenne pondérée par groupe (inter-groupe)')], ';');
        fputcsv($handle, [
            __('Groupe'),
            __('Note pondérée (/100)'),
            __('Nombre d\'évaluations'),
        ], ';');

        $evaluations
            ->filter(fn (PeerEvaluation $evaluation) => $evaluation->type === EvaluationType::Inter
                && $evaluation->reviewee_group_id !== null)
            ->groupBy('reviewee_group_id')
            ->map(function (Collection $group) {
                $notes = $this->notesFor($group);

                if ($notes->isEmpty()) {
                    return null;
                }

                return [
                    $group->first()->revieweeGroup?->name ?? '—',
                    $this->formatNote((float) $notes->avg()),
                    $notes->count(),
                ];
            })
            ->filter()
            ->sortBy(fn (array $row) => $row[0])
            ->each(fn (array $row) => fputcsv($handle, $row, ';'));
    }

    /**
     * @param  Collection<int, PeerEvaluation>  $evaluations
     * @return Collection<int, float>
     */
    private function notesFor(Collection $evaluations): Collection
    {
        return $evaluations
            ->map(fn (PeerEvaluation $evaluation) => $this->weightedNote($evaluation))
            ->filter(fn (?float $note) => $note !== null)
            ->values();
    }

    private function formerTeammateReview(Project $project, PeerEvaluation $evaluation): bool
    {
        if ($evaluation->type !== EvaluationType::Intra) {
            return false;
        }

        return ! IntraMembership::together(
            $project->groups,
            (int) $evaluation->reviewer_id,
            $evaluation->reviewee_user_id === null ? null : (int) $evaluation->reviewee_user_id,
        );
    }

    private function sameSubjectReview(Project $project, PeerEvaluation $evaluation): bool
    {
        if ($evaluation->type !== EvaluationType::Inter) {
            return false;
        }

        $memberships = $project->groups->filter(
            fn (Group $group) => $group->members->contains('id', $evaluation->reviewer_id),
        );

        return SameSubjectGroups::blockedByMembership(
            $project,
            $memberships,
            $evaluation->revieweeGroup,
        );
    }

    private function memberGroupName(Project $project, PeerEvaluation $evaluation): string
    {
        if ($evaluation->type->targetsGroup()) {
            return $evaluation->revieweeGroup?->name ?? '—';
        }

        foreach ($project->groups as $group) {
            if ($group->members->contains('id', $evaluation->reviewee_user_id)) {
                return $group->name;
            }
        }

        return '—';
    }
}
