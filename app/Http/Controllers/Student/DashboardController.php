<?php

namespace App\Http\Controllers\Student;

use App\Enums\CourseActivityAction;
use App\Enums\DeliverableType;
use App\Enums\PeerEvaluationStatus;
use App\Enums\SubmissionStatus;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Group;
use App\Models\PeerEvaluation;
use App\Models\Project;
use App\Models\User;
use App\Services\CourseActivityRecorder;
use App\Services\EmailDomainService;
use App\Services\GroupDeliverableService;
use App\Support\DeliverablePresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(
        private EmailDomainService $emailDomains,
        private DeliverablePresenter $deliverables,
        private CourseActivityRecorder $activities,
        private GroupDeliverableService $groupDeliverables,
    ) {}

    public function index(): Response
    {
        $user = auth()->user();

        $groups = $user->groups()
            ->with([
                'project.course',
                'members',
                'submission.submitter',
                'submission.changeRequests',
                'creator',
            ])
            ->get();

        $projectIdsWithGroup = $groups->pluck('project_id');

        $this->enrollInGroupCourses($user, $groups);

        $courses = $user->courses()
            ->with(['projects' => fn ($q) => $q->orderBy('ends_at')])
            ->orderBy('title')
            ->get();

        $openProjects = $courses
            ->flatMap(function (Course $course) use ($projectIdsWithGroup) {
                return $course->projects
                    ->reject(fn (Project $project) => $projectIdsWithGroup->contains($project->id))
                    ->map(fn (Project $project) => [
                        'id' => $project->id,
                        'title' => $project->title,
                        'course' => $course->title,
                        'ends_at' => $project->ends_at?->toIso8601String(),
                    ]);
            })
            ->values();

        $groupsByProject = $groups->keyBy('project_id');

        $enrolledCourses = $courses->map(fn (Course $course) => [
            'id' => $course->id,
            'title' => $course->title,
            'code' => $course->code,
            'projects' => $course->projects->map(function (Project $project) use ($groupsByProject) {
                $group = $groupsByProject->get($project->id);

                return [
                    'id' => $project->id,
                    'title' => $project->title,
                    'ends_at' => $project->ends_at?->toIso8601String(),
                    'deliverable_label' => ($project->deliverable_type ?? DeliverableType::None)->label(),
                    'group_name' => $group?->name,
                    'submission_label' => $group?->submission?->status->label(),
                    'submitted' => $group?->submission?->status === SubmissionStatus::Submitted,
                ];
            })->values(),
        ])->values();

        return Inertia::render('Student/Dashboard', [
            'groups' => $groups->map(fn (Group $group) => $this->formatGroup($group, $user))->values(),
            'enrolledCourses' => $enrolledCourses,
            'openProjects' => $openProjects,
            'showJoinCourse' => $enrolledCourses->isEmpty(),
            'showCreateOrJoinGroup' => $openProjects->isNotEmpty(),
            'stats' => [
                'groups' => $groups->count(),
                'pendingEvaluations' => PeerEvaluation::query()
                    ->where('reviewer_id', $user->id)
                    ->where('status', PeerEvaluationStatus::Pending)
                    ->count(),
            ],
        ]);
    }

    public function joinCourse(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'join_code' => ['required', 'string', 'max:12'],
        ]);

        $course = Course::query()
            ->where('join_code', strtoupper(trim($validated['join_code'])))
            ->first();

        if ($course === null) {
            throw ValidationException::withMessages([
                'join_code' => __('Aucun cours ne correspond à ce code.'),
            ]);
        }

        if ($request->user()->courses()->where('courses.id', $course->id)->exists()) {
            throw ValidationException::withMessages([
                'join_code' => __('Vous êtes déjà inscrit à ce cours.'),
            ]);
        }

        $this->ensureEmailAllowedForCourse($request->user()->email, $course);

        $request->user()->courses()->attach($course->id);
        $this->activities->record($request->user(), $course, CourseActivityAction::JoinedCourse);

        return back()->with('success', __('Inscrit au cours « :title ».', ['title' => $course->title]));
    }

    public function storeGroup(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'project_id' => ['required', 'exists:projects,id'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();
        $project = Project::with('course')->findOrFail($validated['project_id']);

        if (! $user->courses()->where('courses.id', $project->course_id)->exists()) {
            abort(403, __('Inscrivez-vous au cours avant de créer un groupe.'));
        }

        DB::transaction(function () use ($user, $project, $validated) {
            $group = Group::create([
                'project_id' => $project->id,
                'created_by' => $user->id,
                'name' => $validated['name'],
            ]);

            $group->members()->attach($user->id, ['is_leader' => true]);
            $group->submission()->create(['status' => 'pending']);

            $this->activities->record($user, $project->course, CourseActivityAction::JoinedGroup, $group->name);
        });

        return back()->with('success', __('Groupe créé.'));
    }

    public function joinGroup(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'invite_code' => ['required', 'string', 'max:10'],
        ]);

        $group = Group::query()
            ->with('project.course')
            ->where('invite_code', strtoupper(trim($validated['invite_code'])))
            ->first();

        if ($group === null) {
            throw ValidationException::withMessages([
                'invite_code' => __('Aucun groupe ne correspond à ce code.'),
            ]);
        }

        $user = $request->user();

        if ($group->members()->where('users.id', $user->id)->exists()) {
            throw ValidationException::withMessages([
                'invite_code' => __('Vous faites déjà partie de ce groupe.'),
            ]);
        }

        $course = $group->project->course;
        $alreadyEnrolled = $user->courses()->where('courses.id', $course->id)->exists();

        if (! $alreadyEnrolled) {
            $this->ensureEmailAllowedForCourse($user->email, $course);
            $user->courses()->attach($course->id);
            $this->activities->record($user, $course, CourseActivityAction::JoinedCourse);
        }

        $group->members()->attach($user->id, ['is_leader' => false]);
        $this->activities->record($user, $course, CourseActivityAction::JoinedGroup, $group->name);

        if (! $group->submission) {
            $group->submission()->create(['status' => 'pending']);
        }

        return back()->with('success', __('Vous avez rejoint « :name ».', ['name' => $group->name]));
    }

    public function leaveGroup(Request $request, Group $group): RedirectResponse
    {
        $user = $request->user();

        if (! $group->members()->where('users.id', $user->id)->exists()) {
            abort(403);
        }

        $group->loadMissing('project.course');

        DB::transaction(function () use ($user, $group) {
            $group->members()->detach($user->id);
            $this->activities->record(
                $user,
                $group->project->course,
                CourseActivityAction::LeftGroup,
                $group->name,
            );
            $this->groupDeliverables->archiveIfUnanimous($group);
        });

        return back()->with('success', __('Vous avez quitté « :name ».', ['name' => $group->name]));
    }

    /**
     * @param  Collection<int, Group>  $groups
     */
    private function enrollInGroupCourses(User $user, Collection $groups): void
    {
        $courseIds = $groups
            ->map(fn (Group $group) => $group->project?->course_id)
            ->filter()
            ->unique()
            ->values();

        if ($courseIds->isEmpty()) {
            return;
        }

        $enrolled = $user->courses()->whereIn('courses.id', $courseIds)->pluck('courses.id');
        $missing = $courseIds->diff($enrolled);

        if ($missing->isEmpty()) {
            return;
        }

        $user->courses()->syncWithoutDetaching($missing->all());
    }

    private function ensureEmailAllowedForCourse(string $email, Course $course): void
    {
        if ($this->emailDomains->isAllowedForCourse($email, $course)) {
            return;
        }

        $domains = collect($this->emailDomains->effectiveDomainsForCourse($course))
            ->map(fn (string $domain) => '@'.$domain)
            ->implode(', ');

        throw ValidationException::withMessages([
            'join_code' => __('Adresse non autorisée pour ce cours. Domaines acceptés : :domains.', [
                'domains' => $domains,
            ]),
        ]);
    }

    private function formatGroup(Group $group, User $user): array
    {
        return [
            'id' => $group->id,
            'name' => $group->name,
            'invite_code' => $group->invite_code,
            'creator_name' => $group->creator?->name,
            ...$this->groupDeliverables->replacementState($group, $user),
            'project' => [
                'id' => $group->project->id,
                'title' => $group->project->title,
                'course' => $group->project->course->title,
                'deliverable_type' => ($group->project->deliverable_type ?? DeliverableType::None)->value,
                'deliverable_label' => ($group->project->deliverable_type ?? DeliverableType::None)->label(),
            ],
            'members_count' => $group->members->count(),
            'submission' => $group->submission ? [
                'status' => $group->submission->status->value,
                'label' => $group->submission->status->label(),
            ] : null,
            'deliverable' => $this->deliverables->present($group->project, $group->submission),
        ];
    }
}
