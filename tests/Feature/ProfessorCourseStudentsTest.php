<?php

namespace Tests\Feature;

use App\Events\GroupMessageSent;
use App\Models\Course;
use App\Models\Group;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ProfessorCourseStudentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_professor_lists_students_alphabetically_and_flags_who_has_no_group(): void
    {
        $roster = $this->roster();

        $this->actingAs($roster['professor'])
            ->get(route('professor.courses.students', $roster['course']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Professor/CourseStudents')
                ->where('course.title', 'Management de projet digital')
                ->where('course.code', 'MPWD-2026')
                ->where('sort', 'alpha')
                ->where('sections', [])
                ->where('coverage.total', 4)
                ->where('coverage.missing_count', 2)
                ->where('coverage.everyone_grouped', false)
                ->where('coverage.missing', [
                    ['id' => $roster['chloe']->id, 'name' => 'Chloé Petit'],
                    ['id' => $roster['zoe']->id, 'name' => 'Zoé Martin'],
                ])
                ->where('students.0.name', 'alice bernard')
                ->where('students.0.email', 'alice@studentlink.test')
                ->where('students.0.grouped', true)
                ->where('students.0.groups.0.name', 'Équipe Sud')
                ->where('students.0.groups.0.project', 'Projet Alpha')
                ->where('students.1.name', 'Chloé Petit')
                ->where('students.1.grouped', false)
                ->where('students.1.groups', [])
                ->where('students.2.name', 'Émile Durand')
                ->where('students.2.grouped', true)
                ->has('students.2.groups', 2)
                ->where('students.2.groups.0.name', 'Équipe Nord')
                ->where('students.2.groups.0.project', 'Atelier Bêta')
                ->where('students.2.groups.1.name', 'Équipe Sud')
                ->where('students.2.groups.1.project', 'Projet Alpha')
                ->where('students.3.name', 'Zoé Martin')
                ->where('students.3.grouped', false)
                ->where('groups.0.name', 'Équipe Nord')
                ->where('groups.0.project', 'Atelier Bêta')
                ->where('groups.1.name', 'Équipe Vide')
                ->where('groups.1.project', 'Atelier Bêta')
                ->where('groups.2.name', 'Équipe Sud')
                ->where('groups.2.project', 'Projet Alpha')
                ->missing('groups.0.invite_code'));

        $this->actingAs($roster['professor'])
            ->get(route('professor.courses.students', ['course' => $roster['course'], 'sort' => 'nope']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sort', 'alpha')
                ->where('students.0.name', 'alice bernard')
                ->where('students.3.name', 'Zoé Martin'));
    }

    public function test_professor_sorts_students_by_group_and_keeps_ungrouped_students_visible(): void
    {
        $roster = $this->roster();

        $this->actingAs($roster['professor'])
            ->get(route('professor.courses.students', ['course' => $roster['course'], 'sort' => 'group']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sort', 'group')
                ->where('students.1.name', 'Chloé Petit')
                ->where('students.3.name', 'Zoé Martin')
                ->has('sections', 3)
                ->where('sections.0.name', 'Équipe Nord')
                ->where('sections.0.project', 'Atelier Bêta')
                ->where('sections.0.ungrouped', false)
                ->where('sections.0.student_ids', [$roster['emile']->id])
                ->where('sections.1.name', 'Équipe Sud')
                ->where('sections.1.project', 'Projet Alpha')
                ->where('sections.1.student_ids', [$roster['alice']->id, $roster['emile']->id])
                ->where('sections.2.ungrouped', true)
                ->where('sections.2.name', null)
                ->where('sections.2.student_ids', [$roster['chloe']->id, $roster['zoe']->id]));
    }

    public function test_professor_sees_when_every_student_has_a_group(): void
    {
        $professor = User::factory()->professor()->create();
        $student = User::factory()->create(['name' => 'Nina Leroy']);
        $course = $this->courseFor($professor, 'Cours complet', 'COMPLET', 'COMPLET1');
        $course->students()->attach($student->id);
        $project = Project::create(['course_id' => $course->id, 'title' => 'Projet Alpha']);
        $group = Group::create([
            'project_id' => $project->id,
            'created_by' => $student->id,
            'name' => 'Équipe Sud',
        ]);
        $group->members()->attach($student->id, ['is_leader' => true]);

        $this->actingAs($professor)
            ->get(route('professor.courses.students', ['course' => $course, 'sort' => 'group']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('coverage.everyone_grouped', true)
                ->where('coverage.missing_count', 0)
                ->where('coverage.missing', [])
                ->has('sections', 1)
                ->where('sections.0.ungrouped', false)
                ->where('sections.0.student_ids', [$student->id]));
    }

    public function test_course_without_students_has_nothing_to_check(): void
    {
        $professor = User::factory()->professor()->create();
        $course = $this->courseFor($professor, 'Cours vide', 'VIDE', 'VIDE01');

        $this->actingAs($professor)
            ->get(route('professor.courses.students', $course))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('coverage.total', 0)
                ->where('coverage.everyone_grouped', false)
                ->where('coverage.missing', [])
                ->where('students', [])
                ->where('sections', []));
    }

    public function test_other_professor_and_student_cannot_open_the_roster(): void
    {
        $roster = $this->roster();
        $intruder = User::factory()->professor()->create();

        $this->actingAs($intruder)
            ->get(route('professor.courses.students', $roster['course']))
            ->assertForbidden();

        $this->actingAs($roster['chloe'])
            ->get(route('professor.courses.students', $roster['course']))
            ->assertForbidden();

        $this->actingAs($intruder)
            ->post(route('professor.courses.messages.store', $roster['course']), [
                'audience' => 'class',
                'body' => 'Interdit',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('course_messages', 0);
    }

    public function test_professor_sends_a_class_message_that_enrolled_students_see(): void
    {
        $roster = $this->roster();
        $outsider = User::factory()->create(['name' => 'Oscar Extérieur']);

        $this->actingAs($roster['professor'])
            ->from(route('professor.courses.students', $roster['course']))
            ->post(route('professor.courses.messages.store', $roster['course']), [
                'audience' => 'class',
                'body' => '  Rendu vendredi.  ',
            ])
            ->assertRedirect(route('professor.courses.students', $roster['course']))
            ->assertSessionHas('success', 'Message envoyé à toute la classe.');

        $this->assertDatabaseHas('course_messages', [
            'course_id' => $roster['course']->id,
            'sender_id' => $roster['professor']->id,
            'recipient_id' => null,
            'body' => 'Rendu vendredi.',
        ]);
        $this->assertDatabaseCount('group_messages', 0);

        foreach ([$roster['alice'], $roster['chloe']] as $student) {
            $this->actingAs($student)
                ->get(route('dashboard'))
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->component('Student/Dashboard')
                    ->has('messages', 1)
                    ->where('messages.0.body', 'Rendu vendredi.')
                    ->where('messages.0.audience', 'class')
                    ->where('messages.0.course', 'Management de projet digital')
                    ->where('messages.0.sender', 'Marc Augier'));

            $this->actingAs($student)
                ->get(route('student.chat.index'))
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->component('Student/Chat/Index')
                    ->has('messages', 1)
                    ->where('messages.0.body', 'Rendu vendredi.')
                    ->where('messages.0.course', 'Management de projet digital'));
        }

        $this->actingAs($outsider)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('messages', 0));
    }

    public function test_professor_sends_a_direct_message_only_that_student_sees(): void
    {
        $roster = $this->roster();

        $this->actingAs($roster['professor'])
            ->post(route('professor.courses.messages.store', $roster['course']), [
                'audience' => 'student',
                'student_id' => $roster['chloe']->id,
                'body' => 'Il te manque un groupe.',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Message envoyé à Chloé Petit.');

        $this->actingAs($roster['chloe'])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('messages', 1)
                ->where('messages.0.audience', 'student')
                ->where('messages.0.body', 'Il te manque un groupe.')
                ->where('messages.0.course', 'Management de projet digital')
                ->where('messages.0.sender', 'Marc Augier'));

        $this->actingAs($roster['alice'])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('messages', 0));

        $this->actingAs($roster['zoe'])
            ->get(route('student.chat.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('messages', 0));
    }

    public function test_professor_sends_a_group_message_into_the_existing_chat(): void
    {
        Event::fake([GroupMessageSent::class]);

        $roster = $this->roster();

        $this->actingAs($roster['professor'])
            ->from(route('professor.courses.students', ['course' => $roster['course'], 'sort' => 'group']))
            ->post(route('professor.courses.messages.store', $roster['course']), [
                'audience' => 'group',
                'group_id' => $roster['sud']->id,
                'body' => 'Pensez au lien du livrable.',
            ])
            ->assertRedirect(route('professor.courses.students', ['course' => $roster['course'], 'sort' => 'group']))
            ->assertSessionHas('success', 'Message envoyé dans le chat du groupe « Équipe Sud ».');

        $this->assertDatabaseHas('group_messages', [
            'group_id' => $roster['sud']->id,
            'user_id' => $roster['professor']->id,
            'body' => 'Pensez au lien du livrable.',
        ]);
        $this->assertDatabaseCount('course_messages', 0);
        Event::assertDispatched(GroupMessageSent::class);

        $this->actingAs($roster['alice'])
            ->get(route('student.chat.show', $roster['sud']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('messages.0.body', 'Pensez au lien du livrable.')
                ->where('messages.0.user.name', 'Marc Augier'));

        $this->actingAs($roster['alice'])
            ->get(route('student.chat.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('groups.0.last_message', 'Pensez au lien du livrable.')
                ->has('messages', 0));

        $this->actingAs($roster['alice'])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('messages', 0));

        $this->actingAs($roster['chloe'])
            ->get(route('student.chat.show', $roster['sud']))
            ->assertForbidden();
    }

    public function test_professor_cannot_message_outside_the_course(): void
    {
        $roster = $this->roster();
        $stranger = User::factory()->create();

        $this->actingAs($roster['professor'])
            ->from(route('professor.courses.students', $roster['course']))
            ->post(route('professor.courses.messages.store', $roster['course']), [
                'audience' => 'student',
                'student_id' => $stranger->id,
                'body' => 'Mauvais étudiant',
            ])
            ->assertRedirect(route('professor.courses.students', $roster['course']))
            ->assertSessionHasErrors('student_id');

        $this->actingAs($roster['professor'])
            ->from(route('professor.courses.students', $roster['course']))
            ->post(route('professor.courses.messages.store', $roster['course']), [
                'audience' => 'group',
                'group_id' => $roster['hors']->id,
                'body' => 'Mauvais groupe',
            ])
            ->assertSessionHasErrors('group_id');

        $this->actingAs($roster['professor'])
            ->from(route('professor.courses.students', $roster['course']))
            ->post(route('professor.courses.messages.store', $roster['course']), [
                'audience' => 'class',
                'body' => '   ',
            ])
            ->assertSessionHasErrors('body');

        $this->actingAs($roster['professor'])
            ->from(route('professor.courses.students', $roster['course']))
            ->post(route('professor.courses.messages.store', $roster['course']), [
                'audience' => 'group',
                'body' => 'Sans cible',
            ])
            ->assertSessionHasErrors('group_id');

        $this->assertDatabaseCount('course_messages', 0);
        $this->assertDatabaseCount('group_messages', 0);
    }

    public function test_group_message_is_stored_when_broadcast_fails(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'queue.default' => 'sync',
        ]);

        $roster = $this->roster();

        $this->actingAs($roster['professor'])
            ->post(route('professor.courses.messages.store', $roster['course']), [
                'audience' => 'group',
                'group_id' => $roster['nord']->id,
                'body' => 'Sans Reverb',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('group_messages', [
            'group_id' => $roster['nord']->id,
            'body' => 'Sans Reverb',
        ]);
    }

    public function test_roster_labels_exist_in_every_locale(): void
    {
        $keys = [
            'Liste des étudiants',
            'Ordre alphabétique',
            'Par groupe',
            'Tous les étudiants ont un groupe.',
            ":count étudiants n'ont pas de groupe.",
            ":count étudiant n'a pas de groupe.",
            'Sans groupe',
            'Toute la classe',
            'Message envoyé à toute la classe.',
            'Message envoyé dans le chat du groupe « :name ».',
            'Message envoyé à :name.',
            'Messages du professeur',
            'Pour vous',
        ];

        foreach (['en', 'it', 'es'] as $locale) {
            $translations = json_decode((string) file_get_contents(lang_path($locale.'.json')), true);

            $this->assertIsArray($translations);

            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $translations);
                $this->assertNotSame('', $translations[$key]);
            }
        }
    }

    /**
     * @return array{
     *     professor: User,
     *     course: Course,
     *     alice: User,
     *     chloe: User,
     *     emile: User,
     *     zoe: User,
     *     nord: Group,
     *     sud: Group,
     *     hors: Group
     * }
     */
    private function roster(): array
    {
        $professor = User::factory()->professor()->create(['name' => 'Marc Augier']);
        $alice = User::factory()->create([
            'name' => 'alice bernard',
            'email' => 'alice@studentlink.test',
        ]);
        $chloe = User::factory()->create([
            'name' => 'Chloé Petit',
            'email' => 'chloe@studentlink.test',
        ]);
        $emile = User::factory()->create([
            'name' => 'Émile Durand',
            'email' => 'emile@studentlink.test',
        ]);
        $zoe = User::factory()->create([
            'name' => 'Zoé Martin',
            'email' => 'zoe@studentlink.test',
        ]);

        $course = $this->courseFor($professor, 'Management de projet digital', 'MPWD-2026', 'JOIN2026');
        $course->students()->attach([$alice->id, $chloe->id, $emile->id, $zoe->id]);

        $atelier = Project::create([
            'course_id' => $course->id,
            'title' => 'Atelier Bêta',
        ]);
        $projet = Project::create([
            'course_id' => $course->id,
            'title' => 'Projet Alpha',
        ]);

        $nord = Group::create([
            'project_id' => $atelier->id,
            'created_by' => $emile->id,
            'name' => 'Équipe Nord',
        ]);
        $nord->members()->attach($emile->id, ['is_leader' => true]);

        Group::create([
            'project_id' => $atelier->id,
            'created_by' => $professor->id,
            'name' => 'Équipe Vide',
        ]);

        $sud = Group::create([
            'project_id' => $projet->id,
            'created_by' => $alice->id,
            'name' => 'Équipe Sud',
        ]);
        $sud->members()->attach([
            $alice->id => ['is_leader' => true],
            $emile->id => ['is_leader' => false],
        ]);

        $other = User::factory()->professor()->create();
        $otherCourse = $this->courseFor($other, 'Autre cours', 'AUTRE-1', 'AUTRE1');
        $otherCourse->students()->attach($zoe->id);
        $otherProject = Project::create([
            'course_id' => $otherCourse->id,
            'title' => 'Hors sujet',
        ]);
        $hors = Group::create([
            'project_id' => $otherProject->id,
            'created_by' => $zoe->id,
            'name' => 'Hors cours',
        ]);
        $hors->members()->attach($zoe->id, ['is_leader' => true]);

        return compact('professor', 'course', 'alice', 'chloe', 'emile', 'zoe', 'nord', 'sud', 'hors');
    }

    private function courseFor(User $professor, string $title, string $code, string $joinCode): Course
    {
        return Course::create([
            'professor_id' => $professor->id,
            'title' => $title,
            'code' => $code,
            'join_code' => $joinCode,
        ]);
    }
}
