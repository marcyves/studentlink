<?php

namespace Tests\Feature;

use App\Enums\DeliverableType;
use App\Enums\InterfaceLocale;
use App\Enums\SubjectMode;
use App\Enums\SubmissionStatus;
use App\Models\Course;
use App\Models\Group;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectSubjectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_professor_can_create_a_shared_subject_and_every_group_downloads_it(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $professor = User::factory()->professor()->create();
        $course = $this->course($professor);
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $outsider = User::factory()->create();
        $course->students()->attach([$alice->id, $bob->id]);

        $this->actingAs($professor)
            ->post(route('professor.courses.projects.store', $course), [
                'title' => 'Étude de cas',
                'description' => 'Même sujet pour tous.',
                'deliverable_type' => DeliverableType::File->value,
                'subject_mode' => SubjectMode::Shared->value,
                'subject' => UploadedFile::fake()->createWithContent('sujet-commun.pdf', 'brief-partage'),
                'starts_at' => '2026-09-01',
                'ends_at' => '2026-10-15',
            ])
            ->assertRedirect(route('dashboard', absolute: false));

        $project = Project::query()->where('title', 'Étude de cas')->firstOrFail();
        $this->assertSame(SubjectMode::Shared, $project->subject_mode);
        $this->assertSame('sujet-commun.pdf', $project->subject_original_name);
        Storage::disk('local')->assertExists($project->subject_file_path);
        $this->assertStringStartsWith('subjects/projects/', $project->subject_file_path);
        Storage::disk('public')->assertMissing($project->subject_file_path);

        $groupA = $this->studentGroup($project, $alice, 'Alpha');
        $groupB = $this->studentGroup($project, $bob, 'Beta');

        $this->actingAs($professor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('courses.0.projects.0.subject_mode', 'shared')
                ->where('courses.0.projects.0.subject_label', 'Sujet unique')
                ->where('courses.0.projects.0.subject.available', true)
                ->where('courses.0.projects.0.subject.name', 'sujet-commun.pdf')
                ->where('courses.0.projects.0.deliverable_type', 'file'))
            ->assertDontSee('subjects/projects', false);

        $this->actingAs($alice)
            ->get(route('student.groups.subject', $groupA))
            ->assertOk()
            ->assertDownload('sujet-commun.pdf');

        $this->assertSame(
            'brief-partage',
            $this->actingAs($bob)->get(route('student.groups.subject', $groupB))->streamedContent(),
        );

        $this->actingAs($outsider)
            ->get(route('student.groups.subject', $groupA))
            ->assertForbidden();

        $this->actingAs($alice)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('sujet-commun.pdf', false)
            ->assertDontSee('subjects/projects', false);
    }

    public function test_shared_subject_can_be_replaced_and_deleted_without_touching_the_deliverable(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $professor = User::factory()->professor()->create();
        $course = $this->course($professor);
        $project = $this->project($course, SubjectMode::Shared, DeliverableType::Link);
        $student = User::factory()->create();
        $course->students()->attach($student->id);
        $group = $this->studentGroup($project, $student, 'Alpha');
        Storage::disk('public')->put('submissions/'.$group->id.'/rendu.pdf', 'rendu');
        $group->submission->update([
            'status' => SubmissionStatus::Submitted,
            'file_path' => 'submissions/'.$group->id.'/rendu.pdf',
            'original_name' => 'rendu.pdf',
            'submitted_at' => now(),
        ]);

        $this->actingAs($professor)
            ->post(route('professor.projects.subject.store', $project), [
                'subject' => UploadedFile::fake()->createWithContent('v1.pdf', 'version-1'),
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Sujet déposé.');

        $firstPath = $project->fresh()->subject_file_path;

        $this->actingAs($professor)
            ->post(route('professor.projects.subject.store', $project), [
                'subject' => UploadedFile::fake()->createWithContent('v2.pdf', 'version-2'),
            ])
            ->assertSessionHas('success', 'Sujet remplacé.');

        $project->refresh();
        Storage::disk('local')->assertMissing($firstPath);
        Storage::disk('local')->assertExists($project->subject_file_path);
        $this->assertSame('version-2', Storage::disk('local')->get($project->subject_file_path));

        $this->actingAs($professor)
            ->delete(route('professor.projects.subject.destroy', $project))
            ->assertSessionHasErrors('confirm');

        Storage::disk('local')->assertExists($project->subject_file_path);

        $this->actingAs($professor)
            ->delete(route('professor.projects.subject.destroy', $project), ['confirm' => true])
            ->assertSessionHas('success', 'Sujet effacé.');

        $this->assertNull($project->fresh()->subject_file_path);
        Storage::disk('local')->assertMissing($project->subject_file_path);
        Storage::disk('public')->assertExists('submissions/'.$group->id.'/rendu.pdf');
        $this->assertSame(SubmissionStatus::Submitted, $group->submission->fresh()->status);
    }

    public function test_professor_creates_groups_and_each_student_sees_only_that_subject(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $professor = User::factory()->professor()->create();
        $intruder = User::factory()->professor()->create();
        $course = $this->course($professor);
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $course->students()->attach([$alice->id, $bob->id]);

        $this->actingAs($professor)
            ->post(route('professor.courses.projects.store', $course), [
                'title' => 'Sujets distincts',
                'deliverable_type' => DeliverableType::Link->value,
                'subject_mode' => SubjectMode::PerGroup->value,
                'subject' => UploadedFile::fake()->create('trop-tot.pdf', 10, 'application/pdf'),
                'starts_at' => '2026-09-01',
                'ends_at' => '2026-12-01',
            ])
            ->assertSessionHasErrors('subject');

        $this->assertDatabaseCount('projects', 0);

        $this->actingAs($professor)
            ->post(route('professor.courses.projects.store', $course), [
                'title' => 'Sujets distincts',
                'deliverable_type' => DeliverableType::Link->value,
                'subject_mode' => SubjectMode::PerGroup->value,
                'starts_at' => '2026-09-01',
                'ends_at' => '2026-12-01',
            ])
            ->assertRedirect();

        $project = Project::query()->firstOrFail();
        $this->assertSame(SubjectMode::PerGroup, $project->subject_mode);

        $this->actingAs($professor)
            ->post(route('professor.projects.subject.store', $project), [
                'subject' => UploadedFile::fake()->createWithContent('projet.pdf', 'non'),
            ])
            ->assertSessionHasErrors('subject');

        $this->actingAs($alice)
            ->from(route('student.groups.index'))
            ->post(route('student.groups.store'), [
                'project_id' => $project->id,
                'name' => 'Groupe pirate',
            ])
            ->assertRedirect(route('student.groups.index'))
            ->assertSessionHasErrors([
                'project_id' => 'Le professeur crée les groupes de ce projet.',
            ]);

        $this->assertDatabaseCount('groups', 0);

        $this->actingAs($professor)
            ->post(route('professor.projects.groups.store', $project), ['name' => 'Groupe A'])
            ->assertSessionHas('success', 'Groupe créé.');

        $this->actingAs($professor)
            ->post(route('professor.projects.groups.store', $project), ['name' => 'Groupe A'])
            ->assertSessionHasErrors('name');

        $this->actingAs($professor)
            ->post(route('professor.projects.groups.store', $project), ['name' => 'Groupe B'])
            ->assertRedirect();

        $groupA = Group::query()->where('name', 'Groupe A')->firstOrFail();
        $groupB = Group::query()->where('name', 'Groupe B')->firstOrFail();
        $this->assertSame($professor->id, $groupA->created_by);
        $this->assertNotNull($groupA->submission);
        $this->assertSame(SubmissionStatus::Pending, $groupA->submission->status);
        $this->assertSame(0, $groupA->members()->count());

        $this->actingAs($intruder)
            ->post(route('professor.projects.groups.subject.store', [$project, $groupA]), [
                'subject' => UploadedFile::fake()->createWithContent('intrus.pdf', 'non'),
            ])
            ->assertForbidden();

        $this->actingAs($professor)
            ->post(route('professor.projects.groups.subject.store', [$project, $groupA]), [
                'subject' => UploadedFile::fake()->createWithContent('sujet-a.pdf', 'alpha-subject'),
            ])
            ->assertSessionHas('success', 'Sujet déposé.');

        $this->actingAs($professor)
            ->post(route('professor.projects.groups.subject.store', [$project, $groupB]), [
                'subject' => UploadedFile::fake()->createWithContent('sujet-b.pdf', 'beta-subject'),
            ])
            ->assertRedirect();

        $groupA->refresh();
        $groupB->refresh();
        Storage::disk('local')->assertExists($groupA->subject_file_path);
        Storage::disk('public')->assertMissing($groupA->subject_file_path);

        $this->actingAs($alice)
            ->get(route('student.groups.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Student/Groups')
                ->where('showCreateOrJoinGroup', true)
                ->has('openProjects', 0)
                ->has('professorProjects', 1)
                ->where('professorProjects.0.title', 'Sujets distincts')
                ->has('professorProjects.0.groups', 2)
                ->where('professorProjects.0.groups.0.name', 'Groupe A')
                ->where('professorProjects.0.groups.0.has_subject', true))
            ->assertDontSee('sujet-a.pdf', false)
            ->assertDontSee('subjects/groups', false);

        $this->actingAs($alice)
            ->post(route('student.groups.join-assigned'), ['group_id' => $groupA->id])
            ->assertRedirect()
            ->assertSessionHas('success', 'Vous avez rejoint « Groupe A ».');

        $this->actingAs($alice)
            ->post(route('student.groups.join'), ['invite_code' => $groupB->invite_code])
            ->assertSessionHasErrors('invite_code');

        $this->actingAs($bob)
            ->post(route('student.groups.join'), ['invite_code' => $groupB->invite_code])
            ->assertSessionHas('success', 'Vous avez rejoint « Groupe B ».');

        $this->assertSame(
            'alpha-subject',
            $this->actingAs($alice)->get(route('student.groups.subject', $groupA))->streamedContent(),
        );

        $this->actingAs($alice)
            ->get(route('student.groups.subject', $groupB))
            ->assertForbidden();

        $this->assertSame(
            'beta-subject',
            $this->actingAs($bob)->get(route('student.groups.subject', $groupB))->streamedContent(),
        );

        $this->actingAs($alice)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('sujet-a.pdf', false)
            ->assertDontSee('sujet-b.pdf', false)
            ->assertDontSee('subjects/groups', false);

        $this->actingAs($professor)
            ->get(route('professor.projects.groups.subject.download', [$project, $groupB]))
            ->assertOk()
            ->assertDownload('sujet-b.pdf');

        $this->actingAs($professor)
            ->put(route('professor.projects.update', $project), [
                'title' => 'Sujets distincts',
                'deliverable_type' => DeliverableType::Youtube->value,
                'subject_mode' => SubjectMode::Shared->value,
                'starts_at' => '2026-09-01',
                'ends_at' => '2026-12-01',
            ])
            ->assertRedirect();

        $project->refresh();
        $this->assertSame(SubjectMode::PerGroup, $project->subject_mode);
        $this->assertSame(DeliverableType::Youtube, $project->deliverable_type);
    }

    public function test_student_group_flow_stays_available_on_a_single_subject_project(): void
    {
        $professor = User::factory()->professor()->create();
        $course = $this->course($professor);
        $shared = $this->project($course, SubjectMode::Shared);
        $perGroup = $this->project($course, SubjectMode::PerGroup);
        $perGroup->groups()->create([
            'created_by' => $professor->id,
            'name' => 'Déjà là',
        ]);
        $student = User::factory()->create();
        $course->students()->attach($student->id);

        $this->actingAs($professor)
            ->post(route('professor.projects.groups.store', $shared), ['name' => 'Imposé'])
            ->assertForbidden();

        $this->actingAs($student)
            ->post(route('student.groups.store'), [
                'project_id' => $shared->id,
                'name' => 'Libre',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Groupe créé.');

        $this->actingAs($student)
            ->post(route('student.groups.join-assigned'), [
                'group_id' => Group::query()->where('project_id', $shared->id)->value('id'),
            ])
            ->assertSessionHasErrors('group_id');

        $this->actingAs($student)
            ->get(route('student.groups.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('openProjects', 0)
                ->has('professorProjects', 1)
                ->where('professorProjects.0.id', $perGroup->id)
                ->where('showCreateOrJoinGroup', true));
    }

    public function test_deleting_a_professor_group_removes_only_that_subject_and_deliverable(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $professor = User::factory()->professor()->create();
        $course = $this->course($professor);
        $project = $this->project($course, SubjectMode::PerGroup);
        $student = User::factory()->create();
        $course->students()->attach($student->id);

        $groupA = Group::create([
            'project_id' => $project->id,
            'created_by' => $professor->id,
            'name' => 'Groupe A',
            'subject_file_path' => 'subjects/groups/a/sujet-a.pdf',
            'subject_original_name' => 'sujet-a.pdf',
        ]);
        $groupB = Group::create([
            'project_id' => $project->id,
            'created_by' => $professor->id,
            'name' => 'Groupe B',
            'subject_file_path' => 'subjects/groups/b/sujet-b.pdf',
            'subject_original_name' => 'sujet-b.pdf',
        ]);
        Storage::disk('local')->put($groupA->subject_file_path, 'alpha');
        Storage::disk('local')->put($groupB->subject_file_path, 'beta');
        Storage::disk('public')->put('submissions/a/rendu.pdf', 'rendu');
        $groupA->submission()->create([
            'status' => SubmissionStatus::Submitted,
            'file_path' => 'submissions/a/rendu.pdf',
            'original_name' => 'rendu.pdf',
        ]);
        $groupA->members()->attach($student->id, ['is_leader' => false]);

        $this->actingAs($professor)
            ->delete(route('professor.projects.groups.destroy', [$project, $groupA]))
            ->assertSessionHasErrors('confirm');

        $this->assertDatabaseHas('groups', ['id' => $groupA->id]);

        $this->actingAs($professor)
            ->delete(route('professor.projects.groups.destroy', [$project, $groupA]), [
                'confirm' => true,
            ])
            ->assertSessionHas('success', 'Groupe effacé.');

        $this->assertDatabaseMissing('groups', ['id' => $groupA->id]);
        $this->assertDatabaseHas('groups', ['id' => $groupB->id]);
        $this->assertDatabaseHas('users', ['id' => $student->id]);
        $this->assertDatabaseHas('course_user', [
            'course_id' => $course->id,
            'user_id' => $student->id,
        ]);
        Storage::disk('local')->assertMissing('subjects/groups/a/sujet-a.pdf');
        Storage::disk('local')->assertExists('subjects/groups/b/sujet-b.pdf');
        Storage::disk('public')->assertMissing('submissions/a/rendu.pdf');
    }

    public function test_deleting_a_project_removes_its_subject_files(): void
    {
        Storage::fake('local');

        $professor = User::factory()->professor()->create();
        $course = $this->course($professor);
        $project = $this->project($course, SubjectMode::PerGroup);
        $project->update([
            'subject_file_path' => 'subjects/projects/leftover.pdf',
            'subject_original_name' => 'leftover.pdf',
        ]);
        $group = Group::create([
            'project_id' => $project->id,
            'created_by' => $professor->id,
            'name' => 'Groupe A',
            'subject_file_path' => 'subjects/groups/a/sujet.pdf',
            'subject_original_name' => 'sujet.pdf',
        ]);
        Storage::disk('local')->put('subjects/projects/leftover.pdf', 'projet');
        Storage::disk('local')->put($group->subject_file_path, 'groupe');

        $this->actingAs($professor)
            ->delete(route('professor.projects.destroy', $project), ['purge' => true])
            ->assertSessionHas('success', 'Projet et livrables effacés.');

        $this->assertDatabaseMissing('projects', ['id' => $project->id]);
        Storage::disk('local')->assertMissing('subjects/projects/leftover.pdf');
        Storage::disk('local')->assertMissing('subjects/groups/a/sujet.pdf');
    }

    public function test_professor_can_store_a_subject_pdf_larger_than_php_default_two_megabytes(): void
    {
        Storage::fake('local');

        $professor = User::factory()->professor()->create();
        $course = $this->course($professor);
        $path = $this->subjectPdfLargerThanTwoMegabytes();

        try {
            $this->actingAs($professor)
                ->post(route('professor.courses.projects.store', $course), [
                    'title' => 'TD logistique',
                    'description' => 'Brief au-dessus de 2 Mio.',
                    'deliverable_type' => DeliverableType::File->value,
                    'subject_mode' => SubjectMode::Shared->value,
                    'subject' => new UploadedFile($path, 'brief-td1-logistique.pdf', 'application/pdf', UPLOAD_ERR_OK, true),
                    'starts_at' => '2026-09-01',
                    'ends_at' => '2026-10-15',
                ])
                ->assertRedirect(route('dashboard', absolute: false));
        } finally {
            @unlink($path);
        }

        $project = Project::query()->where('title', 'TD logistique')->firstOrFail();
        $this->assertSame('brief-td1-logistique.pdf', $project->subject_original_name);
        Storage::disk('local')->assertExists($project->subject_file_path);
        $this->assertGreaterThan(2 * 1024 * 1024, Storage::disk('local')->size($project->subject_file_path));
    }

    public function test_subject_rejected_by_php_explains_the_upload_limit(): void
    {
        Storage::fake('local');

        $professor = User::factory()->professor()->create([
            'locale' => InterfaceLocale::English,
        ]);
        $course = $this->course($professor);
        $path = tempnam(sys_get_temp_dir(), 'subject');
        file_put_contents($path, '%PDF-1.7');

        try {
            $this->actingAs($professor)
                ->post(route('professor.projects.subject.store', $this->project($course, SubjectMode::Shared)), [
                    'subject' => new UploadedFile($path, 'brief-td1-logistique.pdf', 'application/pdf', UPLOAD_ERR_INI_SIZE, true),
                ])
                ->assertInvalid([
                    'subject' => 'The server rejected the subject file before it could be saved. Its upload limit is too low for this file.',
                ]);
        } finally {
            @unlink($path);
        }
    }

    public function test_subject_strings_exist_in_every_locale(): void
    {
        foreach (['en', 'it', 'es'] as $locale) {
            $translations = json_decode((string) file_get_contents(lang_path($locale.'.json')), true);

            $this->assertIsArray($translations);
            foreach ([
                'Sujet unique',
                'Sujets par groupe',
                'Déposer le sujet',
                'Le professeur crée les groupes de ce projet.',
                "Seul ce groupe voit ce fichier. Ce n'est pas le livrable.",
                "Tous les groupes de ce projet voient ce fichier. Ce n'est pas le livrable.",
                "Le serveur a refusé le fichier de sujet avant l'enregistrement. Sa limite d'envoi est trop basse pour ce fichier.",
                'Le fichier de sujet dépasse la taille autorisée (:limit Mo).',
                'Taille maximale : :limit Mo.',
            ] as $key) {
                $this->assertArrayHasKey($key, $translations);
                $this->assertNotSame('', $translations[$key]);
            }
        }
    }

    private function subjectPdfLargerThanTwoMegabytes(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'subject');
        $handle = fopen($path, 'wb');
        fwrite($handle, "%PDF-1.7\n");
        $remaining = 2_198_686 - 9;
        fwrite($handle, str_repeat("\0", $remaining - 6));
        fwrite($handle, "\n%%EOF");
        fclose($handle);

        return $path;
    }

    private function course(User $professor): Course
    {
        return Course::create([
            'professor_id' => $professor->id,
            'title' => 'Cours',
            'code' => 'SUBJ-'.$professor->id,
            'join_code' => 'SUB'.$professor->id,
        ]);
    }

    private function project(Course $course, SubjectMode $mode, DeliverableType $deliverable = DeliverableType::None): Project
    {
        return $course->projects()->create([
            'title' => $mode === SubjectMode::Shared ? 'Sujet partagé' : 'Sujets distincts',
            'deliverable_type' => $deliverable,
            'subject_mode' => $mode,
            'starts_at' => '2026-09-01',
            'ends_at' => '2026-12-01',
        ]);
    }

    private function studentGroup(Project $project, User $student, string $name): Group
    {
        $group = Group::create([
            'project_id' => $project->id,
            'created_by' => $student->id,
            'name' => $name,
        ]);
        $group->members()->attach($student->id, ['is_leader' => true]);
        $group->submission()->create(['status' => SubmissionStatus::Pending]);

        return $group;
    }
}
