<?php

namespace App\Http\Controllers\Student;

use App\Enums\CourseActivityAction;
use App\Enums\DeliverableType;
use App\Enums\PeerEvaluationStatus;
use App\Enums\SubjectMode;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Group;
use App\Models\PeerEvaluation;
use App\Models\Project;
use App\Models\User;
use App\Services\CourseActivityRecorder;
use App\Services\EmailDomainService;
use App\Services\GroupDeliverableService;
use App\Services\SubjectFileStorage;
use App\Support\DeliverablePresenter;
use App\Support\HtmlDescription;
use App\Support\IntraMembership;
use App\Support\SameSubjectGroups;
use App\Support\StudentCourseMessages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DashboardController extends Controller
{
    public function __construct(
        private EmailDomainService $emailDomains,
        private DeliverablePresenter $deliverables,
        private CourseActivityRecorder $activities,
        private GroupDeliverableService $groupDeliverables,
        private StudentCourseMessages $courseMessages,
    ) {}

    public function index(): Response
    {
        $user = auth()->user();
        $groups = $this->studentGroups($user);

        return Inertia::render('Student/Dashboard', [
            'groups' => $groups->map(fn (Group $group) => $this->formatGroup($group, $user))->values(),
            'stats' => $this->studentStats($user, $groups),
            'messages' => $this->courseMessages->for($user),
        ]);
    }

    public function groups(): Response
    {
        $user = auth()->user();
        $groups = $this->studentGroups($user);
        $openProjects = $this->openProjects($user, $groups);
        $professorProjects = $this->professorLedProjects($user, $groups);

        return Inertia::render('Student/Groups', [
            'openProjects' => $openProjects,
            'professorProjects' => $professorProjects,
            'showJoinCourse' => $user->courses()->doesntExist(),
            'showCreateOrJoinGroup' => $openProjects->isNotEmpty() || $professorProjects->isNotEmpty(),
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

        if ($project->subjectMode() === SubjectMode::PerGroup) {
            throw ValidationException::withMessages([
                'project_id' => __('Le professeur crée les groupes de ce projet.'),
            ]);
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

        $this->joinExistingGroup($request->user(), $group, 'invite_code');

        return back()->with('success', __('Vous avez rejoint « :name ».', ['name' => $group->name]));
    }

    public function joinAssignedGroup(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'group_id' => ['required', 'integer', 'exists:groups,id'],
        ]);

        $group = Group::query()
            ->with('project.course')
            ->findOrFail($validated['group_id']);

        if ($group->project->subjectMode() !== SubjectMode::PerGroup) {
            throw ValidationException::withMessages([
                'group_id' => __('Ce groupe n\'est pas proposé par le professeur.'),
            ]);
        }

        DB::transaction(function () use ($request, $group) {
            Group::query()->whereKey($group->id)->lockForUpdate()->first();

            if ($group->members()->where('users.id', $request->user()->id)->exists()) {
                throw ValidationException::withMessages([
                    'group_id' => __('Vous faites déjà partie de ce groupe.'),
                ]);
            }

            if ($group->members()->exists()) {
                throw ValidationException::withMessages([
                    'group_id' => __('Ce groupe a déjà un membre. Rejoignez-le avec son code.'),
                ]);
            }

            $this->joinExistingGroup($request->user(), $group, 'group_id');
        });

        return back()->with('success', __('Vous avez rejoint « :name ».', ['name' => $group->name]));
    }

    public function downloadSubject(Request $request, Group $group, SubjectFileStorage $files): StreamedResponse
    {
        if (! $group->members()->where('users.id', $request->user()->id)->exists()) {
            abort(403);
        }

        $group->loadMissing('project');

        if ($group->project->subjectMode() === SubjectMode::PerGroup) {
            return $files->download($group->subject_file_path, $group->subject_original_name);
        }

        return $files->download($group->project->subject_file_path, $group->project->subject_original_name);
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
     * @return Collection<int, Group>
     */
    private function studentGroups(User $user): Collection
    {
        $groups = $user->groups()
            ->with([
                'project.course',
                'members',
                'submission.submitter',
                'submission.changeRequests',
                'creator',
            ])
            ->withMax('submissionArchives as latest_archive_id', 'id')
            ->orderBy('groups.name')
            ->orderBy('groups.id')
            ->get();

        $this->enrollInGroupCourses($user, $groups);

        return $groups;
    }

    private function joinExistingGroup(User $user, Group $group, string $errorKey): void
    {
        if ($group->members()->where('users.id', $user->id)->exists()) {
            throw ValidationException::withMessages([
                $errorKey => __('Vous faites déjà partie de ce groupe.'),
            ]);
        }

        if (
            $group->project->subjectMode() === SubjectMode::PerGroup
            && $user->groups()->where('groups.project_id', $group->project_id)->exists()
        ) {
            throw ValidationException::withMessages([
                $errorKey => __('Vous avez déjà un groupe sur ce projet.'),
            ]);
        }

        $course = $group->project->course;
        $alreadyEnrolled = $user->courses()->where('courses.id', $course->id)->exists();

        if (! $alreadyEnrolled) {
            $this->ensureEmailAllowedForCourse($user->email, $course, $errorKey);
            $user->courses()->attach($course->id);
            $this->activities->record($user, $course, CourseActivityAction::JoinedCourse);
        }

        $group->members()->attach($user->id, ['is_leader' => false]);
        $this->activities->record($user, $course, CourseActivityAction::JoinedGroup, $group->name);

        if (! $group->submission) {
            $group->submission()->create(['status' => 'pending']);
        }
    }

    /**
     * @param  Collection<int, Group>  $groups
     * @return Collection<int, array{id: int, title: string, course: string, course_description: string|null, description: string|null, ends_at: string|null}>
     */
    private function openProjects(User $user, Collection $groups): Collection
    {
        $projectIdsWithGroup = $groups->pluck('project_id');

        return $user->courses()
            ->with(['projects' => fn ($q) => $q->orderBy('ends_at')])
            ->orderBy('title')
            ->get()
            ->flatMap(function (Course $course) use ($projectIdsWithGroup) {
                return $course->projects
                    ->reject(fn (Project $project) => $projectIdsWithGroup->contains($project->id))
                    ->reject(fn (Project $project) => $project->subjectMode() === SubjectMode::PerGroup)
                    ->map(fn (Project $project) => [
                        'id' => $project->id,
                        'title' => $project->title,
                        'course' => $course->title,
                        'course_description' => HtmlDescription::sanitize($course->description),
                        'description' => HtmlDescription::sanitize($project->description),
                        'ends_at' => $project->ends_at?->toIso8601String(),
                    ]);
            })
            ->values();
    }

    /**
     * Projects whose groups are created by the professor. Students join one of those groups.
     *
     * @param  Collection<int, Group>  $groups
     * @return Collection<int, array{id: int, title: string, course: string, course_description: string|null, description: string|null, has_claimed_groups: bool, groups: Collection<int, array{id: int, name: string}>}>
     */
    private function professorLedProjects(User $user, Collection $groups): Collection
    {
        $projectIdsWithGroup = $groups->pluck('project_id');

        return $user->courses()
            ->with(['projects' => function ($query) {
                $query->where('subject_mode', SubjectMode::PerGroup->value)
                    ->orderBy('ends_at')
                    ->with(['groups' => fn ($groups) => $groups
                        ->withCount('members')
                        ->orderBy('name')
                        ->orderBy('id')]);
            }])
            ->orderBy('title')
            ->get()
            ->flatMap(function (Course $course) use ($projectIdsWithGroup) {
                return $course->projects
                    ->reject(fn (Project $project) => $projectIdsWithGroup->contains($project->id))
                    ->map(function (Project $project) use ($course) {
                        $openGroups = $project->groups
                            ->filter(fn (Group $group) => (int) $group->members_count === 0)
                            ->values();

                        return [
                            'id' => $project->id,
                            'title' => $project->title,
                            'course' => $course->title,
                            'course_description' => HtmlDescription::sanitize($course->description),
                            'description' => HtmlDescription::sanitize($project->description),
                            'has_claimed_groups' => $project->groups->contains(
                                fn (Group $group) => (int) $group->members_count > 0,
                            ),
                            'groups' => $openGroups->map(fn (Group $group) => [
                                'id' => $group->id,
                                'name' => $group->name,
                            ])->values(),
                        ];
                    });
            })
            ->values();
    }

    /**
     * @param  Collection<int, Group>  $groups
     * @return array{groups: int, pendingEvaluations: int}
     */
    private function studentStats(User $user, Collection $groups): array
    {
        return [
            'groups' => $groups->count(),
            'pendingEvaluations' => $this->pendingEvaluationCount($user),
        ];
    }

    private function pendingEvaluationCount(User $user): int
    {
        $pending = PeerEvaluation::query()
            ->where('reviewer_id', $user->id)
            ->where('status', PeerEvaluationStatus::Pending)
            ->with(['project', 'revieweeGroup'])
            ->get();

        if ($pending->isEmpty()) {
            return 0;
        }

        $context = SameSubjectGroups::forReviewer($user->id, $pending->pluck('project_id'));
        $groups = IntraMembership::groupsForProjects($pending->pluck('project_id'));

        return $pending
            ->reject(fn (PeerEvaluation $evaluation) => $context->blocks($evaluation))
            ->reject(fn (PeerEvaluation $evaluation) => ! IntraMembership::current($evaluation, $groups))
            ->count();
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

    private function ensureEmailAllowedForCourse(string $email, Course $course, string $errorKey = 'join_code'): void
    {
        if ($this->emailDomains->isAllowedForCourse($email, $course)) {
            return;
        }

        $domains = collect($this->emailDomains->effectiveDomainsForCourse($course))
            ->map(fn (string $domain) => '@'.$domain)
            ->implode(', ');

        throw ValidationException::withMessages([
            $errorKey => __('Adresse non autorisée pour ce cours. Domaines acceptés : :domains.', [
                'domains' => $domains,
            ]),
        ]);
    }

    private function formatGroup(Group $group, User $user): array
    {
        $status = $this->deliverables->displayStatus($group->submission);

        return [
            'id' => $group->id,
            'name' => $group->name,
            'invite_code' => $group->invite_code,
            'creator_name' => $group->creator?->name,
            ...$this->groupDeliverables->replacementState($group, $user),
            'project' => [
                'id' => $group->project->id,
                'title' => $group->project->title,
                'description' => HtmlDescription::sanitize($group->project->description),
                'course' => $group->project->course->title,
                'course_description' => HtmlDescription::sanitize($group->project->course->description),
                'deliverable_type' => ($group->project->deliverable_type ?? DeliverableType::None)->value,
                'deliverable_label' => ($group->project->deliverable_type ?? DeliverableType::None)->label(),
            ],
            'members_count' => $group->members->count(),
            'subject' => $this->subjectForMember($group),
            'submission' => $status === null ? null : [
                'status' => $status->value,
                'label' => $status->label(),
            ],
            'deliverable' => $this->deliverables->present($group->project, $group->submission),
        ];
    }

    /**
     * @return array{mode: string, available: bool, name: ?string, url: ?string}
     */
    private function subjectForMember(Group $group): array
    {
        $project = $group->project;
        $perGroup = $project->subjectMode() === SubjectMode::PerGroup;
        $name = $perGroup ? $group->subject_original_name : $project->subject_original_name;
        $available = $perGroup
            ? filled($group->subject_file_path)
            : filled($project->subject_file_path);

        return [
            'mode' => $project->subjectMode()->value,
            'available' => $available,
            'name' => $available ? $name : null,
            'url' => $available ? route('student.groups.subject', $group) : null,
        ];
    }
}
