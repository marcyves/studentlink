<?php

namespace App\Http\Controllers\Professor;

use App\Events\GroupMessageSent;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseMessage;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\User;
use App\Support\FrenchSort;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CourseStudentsController extends Controller
{
    public function __construct(private FrenchSort $names) {}

    public function show(Request $request, Course $course): Response
    {
        abort_unless($course->professor_id === $request->user()->id, 403);

        $sort = $request->query('sort') === 'group' ? 'group' : 'alpha';
        $roster = $this->roster($course);

        return Inertia::render('Professor/CourseStudents', [
            'course' => [
                'id' => $course->id,
                'title' => $course->title,
                'code' => $course->code,
            ],
            'sort' => $sort,
            'coverage' => $roster['coverage'],
            'groups' => $roster['groups'],
            'students' => $roster['students'],
            'sections' => $sort === 'group' ? $roster['sections'] : [],
        ]);
    }

    public function store(Request $request, Course $course): RedirectResponse
    {
        abort_unless($course->professor_id === $request->user()->id, 403);

        $validated = $this->validatedMessage($request);

        return match ($validated['audience']) {
            'group' => $this->storeGroupMessage($course, $request->user(), (int) $validated['group_id'], $validated['body']),
            'student' => $this->storeStudentMessage($course, $request->user(), (int) $validated['student_id'], $validated['body']),
            default => $this->storeClassMessage($course, $request->user(), $validated['body']),
        };
    }

    /**
     * @return array{audience: string, body: string, group_id: int|string|null, student_id: int|string|null}
     */
    private function validatedMessage(Request $request): array
    {
        $request->merge([
            'body' => trim($request->string('body')->toString()),
            'group_id' => $request->filled('group_id') ? $request->input('group_id') : null,
            'student_id' => $request->filled('student_id') ? $request->input('student_id') : null,
        ]);

        return $request->validate([
            'audience' => ['required', 'in:class,group,student'],
            'body' => ['required', 'string', 'max:2000'],
            'group_id' => ['required_if:audience,group', 'nullable', 'integer'],
            'student_id' => ['required_if:audience,student', 'nullable', 'integer'],
        ], [
            'audience.required' => __('Choisissez qui reçoit le message.'),
            'audience.in' => __('Choisissez qui reçoit le message.'),
            'body.required' => __('Écrivez un message.'),
            'body.max' => __('Le message ne peut pas dépasser 2 000 caractères.'),
            'group_id.required_if' => __('Choisissez un groupe de ce cours.'),
            'group_id.integer' => __('Choisissez un groupe de ce cours.'),
            'student_id.required_if' => __('Choisissez un étudiant de ce cours.'),
            'student_id.integer' => __('Choisissez un étudiant de ce cours.'),
        ]);
    }

    private function storeClassMessage(Course $course, User $professor, string $body): RedirectResponse
    {
        CourseMessage::query()->create([
            'course_id' => $course->id,
            'sender_id' => $professor->id,
            'recipient_id' => null,
            'body' => $body,
        ]);

        return back()->with('success', __('Message envoyé à toute la classe.'));
    }

    private function storeStudentMessage(Course $course, User $professor, int $studentId, string $body): RedirectResponse
    {
        $student = $course->students()->where('users.id', $studentId)->first();

        if (! $student instanceof User) {
            throw ValidationException::withMessages([
                'student_id' => __('Choisissez un étudiant de ce cours.'),
            ]);
        }

        CourseMessage::query()->create([
            'course_id' => $course->id,
            'sender_id' => $professor->id,
            'recipient_id' => $student->id,
            'body' => $body,
        ]);

        return back()->with('success', __('Message envoyé à :name.', ['name' => $student->name]));
    }

    private function storeGroupMessage(Course $course, User $professor, int $groupId, string $body): RedirectResponse
    {
        $group = Group::query()->with('project')->find($groupId);

        if ($group === null || $group->project?->course_id !== $course->id) {
            throw ValidationException::withMessages([
                'group_id' => __('Choisissez un groupe de ce cours.'),
            ]);
        }

        $message = $group->messages()->create([
            'user_id' => $professor->id,
            'body' => $body,
        ]);

        $this->broadcastMessage($message);

        return back()->with('success', __('Message envoyé dans le chat du groupe « :name ».', [
            'name' => $group->name,
        ]));
    }

    private function broadcastMessage(GroupMessage $message): void
    {
        try {
            GroupMessageSent::dispatch($message);
        } catch (BroadcastException $e) {
            Log::warning('Chat broadcast failed — is Reverb running?', [
                'message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array{
     *     coverage: array{total: int, missing_count: int, everyone_grouped: bool, missing: list<array{id: int, name: string}>},
     *     groups: list<array{id: int, name: string, project: string}>,
     *     students: list<array{id: int, name: string, email: string, grouped: bool, groups: list<array{id: int, name: string, project: string}>}>,
     *     sections: list<array{key: string, group_id: int|null, name: string|null, project: string|null, ungrouped: bool, student_ids: list<int>}>
     * }
     */
    private function roster(Course $course): array
    {
        $course->load(['students', 'projects.groups.members']);

        $groups = [];
        $memberships = [];

        foreach ($course->projects as $project) {
            foreach ($project->groups as $group) {
                $entry = [
                    'id' => $group->id,
                    'name' => $group->name,
                    'project' => $project->title,
                ];
                $groups[] = $entry;

                foreach ($group->members as $member) {
                    $memberships[$member->id][] = $entry;
                }
            }
        }

        usort($groups, fn (array $left, array $right): int => $this->compareGroups($left, $right));

        foreach ($memberships as &$memberGroups) {
            usort($memberGroups, fn (array $left, array $right): int => $this->compareGroups($left, $right));
        }
        unset($memberGroups);

        $students = $course->students
            ->map(function (User $student) use ($memberships): array {
                $studentGroups = $memberships[$student->id] ?? [];

                return [
                    'id' => $student->id,
                    'name' => $student->name,
                    'email' => $student->email,
                    'grouped' => $studentGroups !== [],
                    'groups' => array_values($studentGroups),
                ];
            })
            ->all();

        usort($students, fn (array $left, array $right): int => $this->compareStudents($left, $right));

        $missing = array_values(array_filter(
            $students,
            fn (array $student): bool => ! $student['grouped'],
        ));

        $sections = [];

        foreach ($groups as $group) {
            $ids = [];

            foreach ($students as $student) {
                foreach ($student['groups'] as $membership) {
                    if ($membership['id'] === $group['id']) {
                        $ids[] = $student['id'];
                        break;
                    }
                }
            }

            if ($ids === []) {
                continue;
            }

            $sections[] = [
                'key' => 'group-'.$group['id'],
                'group_id' => $group['id'],
                'name' => $group['name'],
                'project' => $group['project'],
                'ungrouped' => false,
                'student_ids' => $ids,
            ];
        }

        if ($missing !== []) {
            $sections[] = [
                'key' => 'ungrouped',
                'group_id' => null,
                'name' => null,
                'project' => null,
                'ungrouped' => true,
                'student_ids' => array_map(fn (array $student): int => $student['id'], $missing),
            ];
        }

        return [
            'coverage' => [
                'total' => count($students),
                'missing_count' => count($missing),
                'everyone_grouped' => $students !== [] && $missing === [],
                'missing' => array_map(fn (array $student): array => [
                    'id' => $student['id'],
                    'name' => $student['name'],
                ], $missing),
            ],
            'groups' => $groups,
            'students' => array_values($students),
            'sections' => $sections,
        ];
    }

    /**
     * @param  array{id: int, name: string, project: string}  $left
     * @param  array{id: int, name: string, project: string}  $right
     */
    private function compareGroups(array $left, array $right): int
    {
        $byProject = $this->names->compare($left['project'], $right['project']);

        if ($byProject !== 0) {
            return $byProject;
        }

        $byName = $this->names->compare($left['name'], $right['name']);

        return $byName !== 0 ? $byName : $left['id'] <=> $right['id'];
    }

    /**
     * @param  array{id: int, name: string}  $left
     * @param  array{id: int, name: string}  $right
     */
    private function compareStudents(array $left, array $right): int
    {
        $byName = $this->names->compare($left['name'], $right['name']);

        return $byName !== 0 ? $byName : $left['id'] <=> $right['id'];
    }
}
