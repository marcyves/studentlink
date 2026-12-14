<?php

namespace Tests\Feature;

use App\Enums\DeliverableType;
use App\Enums\SubmissionStatus;
use App\Models\Course;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Project;
use App\Models\Rubric;
use App\Models\User;
use App\Support\HtmlDescription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CourseProjectManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_professor_can_update_a_project_they_own(): void
    {
        $professor = User::factory()->professor()->create();
        [$course, $project] = $this->courseAndProject($professor);

        $this->actingAs($professor)
            ->put(route('professor.projects.update', $project), [
                'title' => 'Nouveau titre',
                'description' => 'Nouvelle description',
                'deliverable_type' => DeliverableType::Link->value,
                'starts_at' => '2026-09-02',
                'ends_at' => '2026-11-01',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Projet mis à jour.');

        $project->refresh();
        $this->assertSame('Nouveau titre', $project->title);
        $this->assertSame('Nouvelle description', $project->description);
        $this->assertSame(DeliverableType::Link, $project->deliverable_type);
        $this->assertSame('2026-09-02', $project->starts_at->toDateString());
        $this->assertSame('2026-11-01', $project->ends_at->toDateString());
        $this->assertSame($course->id, $project->course_id);
    }

    public function test_empty_project_can_be_deleted_without_touching_the_course(): void
    {
        $professor = User::factory()->professor()->create();
        [$course, $project] = $this->courseAndProject($professor);
        $student = User::factory()->create();
        $course->students()->attach($student->id);

        $this->actingAs($professor)
            ->delete(route('professor.projects.destroy', $project))
            ->assertRedirect()
            ->assertSessionHas('success', 'Projet effacé.');

        $this->assertDatabaseMissing('projects', ['id' => $project->id]);
        $this->assertDatabaseHas('courses', ['id' => $course->id]);
        $this->assertDatabaseHas('course_user', [
            'course_id' => $course->id,
            'user_id' => $student->id,
        ]);
        $this->assertDatabaseHas('users', ['id' => $student->id]);
    }

    public function test_a_project_with_groups_is_kept_until_the_purge_is_confirmed(): void
    {
        $professor = User::factory()->professor()->create();
        [$course, $project] = $this->courseAndProject($professor);
        $this->groupOn($project, User::factory()->create());

        $this->actingAs($professor)
            ->delete(route('professor.projects.destroy', $project))
            ->assertSessionHasErrors('purge');

        $this->assertDatabaseHas('projects', ['id' => $project->id]);
        $this->assertDatabaseHas('courses', ['id' => $course->id]);
    }

    public function test_confirming_purge_removes_the_project_and_deliverables_only(): void
    {
        Storage::fake('public');

        $professor = User::factory()->professor()->create();
        [$course, $project] = $this->courseAndProject($professor, 'Projet A');
        $other = Project::create([
            'course_id' => $course->id,
            'title' => 'Projet B',
            'deliverable_type' => DeliverableType::None,
            'starts_at' => '2026-09-01',
            'ends_at' => '2026-10-01',
        ]);

        $student = User::factory()->create();
        $course->students()->attach($student->id);
        $group = $this->groupOn($project, $student);
        $otherGroup = $this->groupOn($other, $student);

        Storage::disk('public')->put('submissions/'.$group->id.'/rendu.pdf', 'pdf');
        $submission = $group->submission()->create([
            'status' => SubmissionStatus::Submitted,
            'file_path' => 'submissions/'.$group->id.'/rendu.pdf',
            'original_name' => 'rendu.pdf',
            'submitted_at' => now(),
        ]);
        $message = GroupMessage::create([
            'group_id' => $group->id,
            'user_id' => $student->id,
            'body' => 'Bonjour',
        ]);
        $rubric = Rubric::create([
            'project_id' => $project->id,
            'name' => 'Grille',
        ]);

        $this->actingAs($professor)
            ->delete(route('professor.projects.destroy', $project), [
                'purge' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Projet et livrables effacés.');

        $this->assertDatabaseMissing('projects', ['id' => $project->id]);
        $this->assertDatabaseMissing('groups', ['id' => $group->id]);
        $this->assertDatabaseMissing('submissions', ['id' => $submission->id]);
        $this->assertDatabaseMissing('group_messages', ['id' => $message->id]);
        $this->assertDatabaseMissing('rubrics', ['id' => $rubric->id]);
        Storage::disk('public')->assertMissing('submissions/'.$group->id.'/rendu.pdf');

        $this->assertDatabaseHas('projects', ['id' => $other->id]);
        $this->assertDatabaseHas('groups', ['id' => $otherGroup->id]);
        $this->assertDatabaseHas('group_user', [
            'group_id' => $otherGroup->id,
            'user_id' => $student->id,
        ]);
        $this->assertDatabaseHas('course_user', [
            'course_id' => $course->id,
            'user_id' => $student->id,
        ]);
        $this->assertDatabaseHas('users', ['id' => $student->id]);
    }

    public function test_professor_can_update_a_course_they_own(): void
    {
        $professor = User::factory()->professor()->create();
        [$course] = $this->courseAndProject($professor);

        $this->actingAs($professor)
            ->put(route('professor.courses.update', $course), [
                'title' => 'Cours renommé',
                'description' => 'Description mise à jour',
                'code' => 'new-code',
                'join_code' => 'newjoin',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Cours mis à jour.');

        $course->refresh();
        $this->assertSame('Cours renommé', $course->title);
        $this->assertSame('Description mise à jour', $course->description);
        $this->assertSame('NEW-CODE', $course->code);
        $this->assertSame('NEWJOIN', $course->join_code);
    }

    public function test_a_course_with_projects_is_not_deleted(): void
    {
        $professor = User::factory()->professor()->create();
        [$course, $project] = $this->courseAndProject($professor);
        $student = User::factory()->create();
        $course->students()->attach($student->id);

        $this->actingAs($professor)
            ->delete(route('professor.courses.destroy', $course), [
                'delete_students' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'Supprimez d\'abord les projets de ce cours.');

        $this->assertDatabaseHas('courses', ['id' => $course->id]);
        $this->assertDatabaseHas('projects', ['id' => $project->id]);
        $this->assertDatabaseHas('users', ['id' => $student->id]);
    }

    public function test_an_empty_course_can_be_deleted_while_keeping_students(): void
    {
        $professor = User::factory()->professor()->create();
        $course = $this->emptyCourse($professor);
        $student = User::factory()->create();
        $course->students()->attach($student->id);

        $this->actingAs($professor)
            ->delete(route('professor.courses.destroy', $course), [
                'delete_students' => false,
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Cours effacé.');

        $this->assertDatabaseMissing('courses', ['id' => $course->id]);
        $this->assertDatabaseMissing('course_user', ['course_id' => $course->id]);
        $this->assertDatabaseHas('users', ['id' => $student->id]);
    }

    public function test_an_empty_course_can_delete_students_who_belong_only_to_it(): void
    {
        $professor = User::factory()->professor()->create();
        $course = $this->emptyCourse($professor, 'C-EMPTY', 'EMPTY1');
        $other = $this->emptyCourse($professor, 'C-OTHER', 'OTHER1');
        $onlyHere = User::factory()->create();
        $alsoElsewhere = User::factory()->create();
        $course->students()->attach([$onlyHere->id, $alsoElsewhere->id]);
        $other->students()->attach($alsoElsewhere->id);

        $this->actingAs($professor)
            ->delete(route('professor.courses.destroy', $course), [
                'delete_students' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('courses', ['id' => $course->id]);
        $this->assertDatabaseMissing('users', ['id' => $onlyHere->id]);
        $this->assertDatabaseHas('users', ['id' => $alsoElsewhere->id]);
        $this->assertDatabaseHas('courses', ['id' => $other->id]);
        $this->assertDatabaseHas('course_user', [
            'course_id' => $other->id,
            'user_id' => $alsoElsewhere->id,
        ]);
    }

    public function test_another_professor_cannot_edit_or_delete(): void
    {
        $owner = User::factory()->professor()->create();
        $other = User::factory()->professor()->create();
        [$course, $project] = $this->courseAndProject($owner);

        $this->actingAs($other)
            ->put(route('professor.projects.update', $project), [
                'title' => 'Intrusion',
                'deliverable_type' => DeliverableType::File->value,
                'starts_at' => '2026-09-01',
                'ends_at' => '2026-10-01',
            ])
            ->assertForbidden();

        $this->actingAs($other)
            ->delete(route('professor.projects.destroy', $project), ['purge' => true])
            ->assertForbidden();

        $this->actingAs($other)
            ->put(route('professor.courses.update', $course), [
                'title' => 'Intrusion',
                'code' => 'HACK',
                'join_code' => 'HACK1',
            ])
            ->assertForbidden();

        $this->actingAs($other)
            ->delete(route('professor.courses.destroy', $course), [
                'delete_students' => false,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('projects', ['id' => $project->id, 'title' => 'Projet']);
        $this->assertDatabaseHas('courses', ['id' => $course->id]);
    }

    public function test_project_description_keeps_formatting_and_drops_scripts(): void
    {
        $professor = User::factory()->professor()->create();
        $student = User::factory()->create();
        $course = $this->emptyCourse($professor, 'HTML-1', 'HTML1');
        $course->students()->attach($student->id);
        $html = '<h2>Objectif</h2><p>Un <strong>texte</strong> et <a href="https://exemple.fr/guide">un lien</a>.</p><ul><li>Premier point</li></ul><script>alert(1)</script><img src=x onerror="alert(1)">';
        $payload = [
            'title' => 'Brief',
            'description' => $html,
            'deliverable_type' => DeliverableType::None->value,
            'starts_at' => '2026-09-01',
            'ends_at' => '2026-10-01',
        ];

        $this->actingAs($professor)
            ->post(route('professor.courses.projects.store', $course), $payload)
            ->assertRedirect();

        $project = Project::query()->where('title', 'Brief')->firstOrFail();
        $clean = HtmlDescription::sanitize($html);

        $this->assertNotNull($clean);
        $this->assertSame($clean, $project->description);
        $this->assertStringContainsString('<h2>Objectif</h2>', $project->description);
        $this->assertStringContainsString('<strong>texte</strong>', $project->description);
        $this->assertStringContainsString('https://exemple.fr/guide', $project->description);
        $this->assertStringNotContainsString('<script', strtolower($project->description));
        $this->assertStringNotContainsString('onerror', strtolower($project->description));

        $this->actingAs($professor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('courses.0.projects.0.description', $clean));

        $this->actingAs($student)
            ->get(route('student.groups.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('openProjects.0.description', $clean));

        $this->groupOn($project, $student);

        $this->actingAs($student)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('groups.0.project.description', $clean));

        $this->actingAs($professor)
            ->put(route('professor.projects.update', $project), [
                ...$payload,
                'description' => '<p onclick="alert(1)">Texte propre</p><a href="javascript:alert(1)">non</a>',
            ])
            ->assertRedirect();

        $project->refresh();
        $this->assertStringContainsString('Texte propre', $project->description);
        $this->assertStringNotContainsString('onclick', strtolower($project->description));
        $this->assertStringNotContainsString('javascript:', strtolower($project->description));

        $this->actingAs($professor)
            ->put(route('professor.projects.update', $project), [
                ...$payload,
                'description' => '<p></p><script>alert(1)</script>',
            ])
            ->assertRedirect();

        $this->assertNull($project->fresh()->description);
    }

    public function test_course_description_keeps_formatting_and_drops_scripts(): void
    {
        $professor = User::factory()->professor()->create();
        $student = User::factory()->create();
        $html = '<h2>Objectifs</h2><p>Un <strong>parcours</strong> et <a href="https://exemple.fr/cours">un lien</a>.</p><ul><li>Séance 1</li></ul><script>alert(1)</script><img src=x onerror="alert(1)">';
        $payload = [
            'title' => 'Management',
            'description' => $html,
            'code' => 'HTML-C',
            'join_code' => 'HTMLC',
        ];

        $this->actingAs($professor)
            ->post(route('professor.courses.store'), $payload)
            ->assertRedirect();

        $course = Course::query()->where('code', 'HTML-C')->firstOrFail();
        $clean = HtmlDescription::sanitize($html);

        $this->assertNotNull($clean);
        $this->assertSame($clean, $course->description);
        $this->assertStringContainsString('<h2>Objectifs</h2>', $course->description);
        $this->assertStringContainsString('<strong>parcours</strong>', $course->description);
        $this->assertStringContainsString('https://exemple.fr/cours', $course->description);
        $this->assertStringNotContainsString('<script', strtolower($course->description));
        $this->assertStringNotContainsString('onerror', strtolower($course->description));

        $project = Project::create([
            'course_id' => $course->id,
            'title' => 'Brief',
            'deliverable_type' => DeliverableType::None,
            'starts_at' => '2026-09-01',
            'ends_at' => '2026-10-01',
        ]);
        $course->students()->attach($student->id);

        $this->actingAs($professor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('courses.0.description', $clean));

        $this->actingAs($student)
            ->get(route('student.groups.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('openProjects.0.course_description', $clean));

        $this->groupOn($project, $student);

        $this->actingAs($student)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('groups.0.project.course_description', $clean));

        $this->actingAs($professor)
            ->put(route('professor.courses.update', $course), [
                ...$payload,
                'description' => '<p onclick="alert(1)">Texte propre</p><a href="javascript:alert(1)">non</a>',
            ])
            ->assertRedirect();

        $course->refresh();
        $this->assertStringContainsString('Texte propre', $course->description);
        $this->assertStringNotContainsString('onclick', strtolower($course->description));
        $this->assertStringNotContainsString('javascript:', strtolower($course->description));

        $this->actingAs($professor)
            ->put(route('professor.courses.update', $course), [
                ...$payload,
                'description' => '<p></p><script>alert(1)</script>',
            ])
            ->assertRedirect();

        $this->assertNull($course->fresh()->description);

        $long = str_repeat('Cours ', 900);

        $this->actingAs($professor)
            ->put(route('professor.courses.update', $course), [
                ...$payload,
                'description' => $long,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $stored = $course->fresh()->description;
        $this->assertGreaterThan(5000, strlen($stored));
        $this->assertSame(trim($long), $stored);
    }

    /**
     * @return array{0: Course, 1: Project}
     */
    private function courseAndProject(User $professor, string $title = 'Projet'): array
    {
        $course = $this->emptyCourse($professor);
        $project = Project::create([
            'course_id' => $course->id,
            'title' => $title,
            'deliverable_type' => DeliverableType::None,
            'starts_at' => '2026-09-01',
            'ends_at' => '2026-10-01',
        ]);

        return [$course, $project];
    }

    private function emptyCourse(User $professor, string $code = 'C-1', string $join = 'JOIN1'): Course
    {
        return Course::create([
            'professor_id' => $professor->id,
            'title' => 'Cours',
            'code' => $code,
            'join_code' => $join,
        ]);
    }

    private function groupOn(Project $project, User $student): Group
    {
        $group = Group::create([
            'project_id' => $project->id,
            'created_by' => $student->id,
            'name' => 'Groupe '.$project->id,
        ]);
        $group->members()->attach($student->id, ['is_leader' => true]);

        return $group;
    }
}
