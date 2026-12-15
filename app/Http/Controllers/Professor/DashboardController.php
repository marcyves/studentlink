<?php

namespace App\Http\Controllers\Professor;

use App\Enums\DeliverableType;
use App\Enums\SubjectMode;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Group;
use App\Models\Project;
use App\Models\User;
use App\Support\DeliverablePresenter;
use App\Support\HtmlDescription;
use App\Support\PeerScoreSignal;
use Collator;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(private DeliverablePresenter $deliverables) {}

    public function index(): Response
    {
        $professor = auth()->user();

        $courses = Course::query()
            ->where('professor_id', $professor->id)
            ->latest()
            ->with([
                'projects.groups.members',
                'projects.groups.submission',
                'projects.rubric.criteria',
                'projects.restitutionPlan',
            ])
            ->get();

        $signals = PeerScoreSignal::forProjects(
            $courses->flatMap(fn (Course $course) => $course->projects->pluck('id')),
        );

        $courses = $courses
            ->map(function (Course $course) use ($signals) {
                $groups = $course->projects->flatMap->groups;

                return [
                    'id' => $course->id,
                    'title' => $course->title,
                    'description' => HtmlDescription::sanitize($course->description),
                    'code' => $course->code,
                    'join_code' => $course->join_code,
                    'students_count' => $course->students()->count(),
                    'is_empty' => $course->projects->isEmpty(),
                    'projects' => $course->projects->map(fn (Project $project) => [
                        'id' => $project->id,
                        'title' => $project->title,
                        'description' => HtmlDescription::sanitize($project->description),
                        'deliverable_type' => ($project->deliverable_type ?? DeliverableType::None)->value,
                        'deliverable_label' => ($project->deliverable_type ?? DeliverableType::None)->label(),
                        'subject_mode' => $project->subjectMode()->value,
                        'subject_label' => $project->subjectMode()->label(),
                        'groups_per_subject' => $project->groups_per_subject,
                        'subject' => [
                            'available' => filled($project->subject_file_path),
                            'name' => $project->subject_original_name,
                            'url' => filled($project->subject_file_path)
                                ? route('professor.projects.subject.download', $project)
                                : null,
                        ],
                        'starts_at' => $project->starts_at?->format('d/m/Y'),
                        'ends_at' => $project->ends_at?->format('d/m/Y'),
                        'starts_on' => $project->starts_at?->format('Y-m-d') ?? '',
                        'ends_on' => $project->ends_at?->format('Y-m-d') ?? '',
                        'groups_count' => $project->groups->count(),
                        'is_empty' => $project->groups->isEmpty(),
                        'rubric' => $project->rubric ? [
                            'id' => $project->rubric->id,
                            'name' => $project->rubric->name,
                            'criteria_count' => $project->rubric->criteria->count(),
                        ] : null,
                        'restitution' => $project->subjectMode() === SubjectMode::PerGroup
                            ? [
                                'status' => $project->restitutionPlan?->status->value,
                                'label' => $project->restitutionPlan?->status->label(),
                            ]
                            : null,
                        'groups' => $project->groups->sortBy('id')->values()->map(function (Group $group) use ($project) {
                            $status = $this->deliverables->displayStatus($group->submission);

                            return [
                                'id' => $group->id,
                                'name' => $group->name,
                                'created_by' => $group->created_by,
                                'invite_code' => $group->invite_code,
                                'members_count' => $group->members->count(),
                                'members' => $this->memberRoster($group),
                                'deliverable' => $this->deliverables->present($project, $group->submission),
                                'submission_status' => $status?->value,
                                'submission_label' => $status?->label(),
                                'subject_share' => filled($group->subject_file_path)
                                    ? substr(hash('sha256', $group->subject_file_path), 0, 12)
                                    : null,
                                'subject' => [
                                    'available' => filled($group->subject_file_path),
                                    'name' => $group->subject_original_name,
                                    'url' => filled($group->subject_file_path)
                                        ? route('professor.projects.groups.subject.download', [$project, $group])
                                        : null,
                                ],
                            ];
                        }),
                        'score_signals' => $signals[$project->id] ?? [],
                    ]),
                    'stats' => [
                        'groups' => $groups->count(),
                        'submitted' => $groups->filter(
                            fn (Group $g) => $this->deliverables->hasCurrentDeliverable($g->submission)
                        )->count(),
                    ],
                ];
            });

        return Inertia::render('Professor/Dashboard', [
            'courses' => $courses,
            'deliverableTypes' => DeliverableType::options(),
        ]);
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function memberRoster(Group $group): array
    {
        return $group->members
            ->sort(function (User $left, User $right): int {
                $byName = $this->compareMemberNames($left->name, $right->name);

                return $byName !== 0 ? $byName : $left->id <=> $right->id;
            })
            ->values()
            ->map(fn (User $member) => [
                'id' => $member->id,
                'name' => $member->name,
            ])
            ->all();
    }

    private function compareMemberNames(string $left, string $right): int
    {
        $collator = $this->nameCollator();

        if ($collator instanceof Collator) {
            $result = $collator->compare($left, $right);

            if (is_int($result)) {
                return $result;
            }
        }

        return strnatcasecmp($left, $right);
    }

    private function nameCollator(): ?Collator
    {
        static $collator;

        if ($collator === null) {
            $created = class_exists(Collator::class) ? Collator::create('fr_FR') : null;
            $collator = $created instanceof Collator ? $created : false;
        }

        return $collator instanceof Collator ? $collator : null;
    }
}
