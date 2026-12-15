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
        $this->assertNull($project->groups_per_subject);
        $this->assertSame(0, $project->groups()->count());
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
                ->where('courses.0.projects.0.groups_per_subject', null)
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
                'groups_per_subject' => 1,
                'subjects' => [UploadedFile::fake()->createWithContent('ignore.pdf', 'non')],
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
            ->assertSessionHasErrors(['groups_per_subject', 'subjects']);

        $this->assertDatabaseCount('projects', 0);

        $this->actingAs($professor)
            ->post(route('professor.courses.projects.store', $course), [
                'title' => 'Sujets distincts',
                'deliverable_type' => DeliverableType::Link->value,
                'subject_mode' => SubjectMode::PerGroup->value,
                'groups_per_subject' => 21,
                'subjects' => [UploadedFile::fake()->create('gros.pdf', (20 * 1024) + 1)],
                'starts_at' => '2026-09-01',
                'ends_at' => '2026-12-01',
            ])
            ->assertSessionHasErrors(['groups_per_subject', 'subjects.0']);

        $this->assertDatabaseCount('projects', 0);

        $this->actingAs($professor)
            ->post(route('professor.courses.projects.store', $course), [
                'title' => 'Sujets distincts',
                'deliverable_type' => DeliverableType::Link->value,
                'subject_mode' => SubjectMode::PerGroup->value,
                'groups_per_subject' => 1,
                'subjects' => [
                    UploadedFile::fake()->createWithContent('sujet-a.pdf', 'alpha-subject'),
                    UploadedFile::fake()->createWithContent('sujet-b.pdf', 'beta-subject'),
                ],
                'starts_at' => '2026-09-01',
                'ends_at' => '2026-12-01',
            ])
            ->assertRedirect()
            ->assertSessionHas(
                'success',
                'Projet créé. 2 groupes ont été créés. Chaque sujet est utilisé par un seul groupe.',
            );

        $project = Project::query()->firstOrFail();
        $this->assertSame(SubjectMode::PerGroup, $project->subject_mode);
        $this->assertSame(1, $project->groups_per_subject);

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

        $groupA = Group::query()->where('name', 'sujet-a')->firstOrFail();
        $groupB = Group::query()->where('name', 'sujet-b')->firstOrFail();
        $this->assertSame($professor->id, $groupA->created_by);
        $this->assertNotNull($groupA->submission);
        $this->assertSame(SubmissionStatus::Pending, $groupA->submission->status);
        $this->assertSame(0, $groupA->members()->count());
        $this->assertNotSame($groupA->subject_file_path, $groupB->subject_file_path);
        Storage::disk('local')->assertExists($groupA->subject_file_path);
        Storage::disk('public')->assertMissing($groupA->subject_file_path);

        $this->actingAs($intruder)
            ->post(route('professor.projects.groups.subject.store', [$project, $groupA]), [
                'subject' => UploadedFile::fake()->createWithContent('intrus.pdf', 'non'),
            ])
            ->assertForbidden();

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
                ->where('professorProjects.0.course', 'Cours')
                ->where('professorProjects.0.groups.0.name', 'sujet-a')
                ->missing('professorProjects.0.groups.0.has_subject')
                ->where('professorProjects.0.has_claimed_groups', false))
            ->assertDontSee('sujet-a.pdf', false)
            ->assertDontSee('subjects/projects', false);

        $this->actingAs($alice)
            ->post(route('student.groups.join-assigned'), ['group_id' => $groupA->id])
            ->assertRedirect()
            ->assertSessionHas('success', 'Vous avez rejoint « sujet-a ».');

        $this->actingAs($alice)
            ->post(route('student.groups.join'), ['invite_code' => $groupB->invite_code])
            ->assertSessionHasErrors('invite_code');

        $this->actingAs($bob)
            ->post(route('student.groups.join'), ['invite_code' => $groupB->invite_code])
            ->assertSessionHas('success', 'Vous avez rejoint « sujet-b ».');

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
            ->assertDontSee('subjects/projects', false);

        $this->actingAs($professor)
            ->get(route('professor.projects.groups.subject.download', [$project, $groupB]))
            ->assertOk()
            ->assertDownload('sujet-b.pdf');

        $this->actingAs($professor)
            ->put(route('professor.projects.update', $project), [
                'title' => 'Sujets distincts',
                'deliverable_type' => DeliverableType::Youtube->value,
                'subject_mode' => SubjectMode::Shared->value,
                'groups_per_subject' => 4,
                'starts_at' => '2026-09-01',
                'ends_at' => '2026-12-01',
            ])
            ->assertRedirect();

        $project->refresh();
        $this->assertSame(SubjectMode::PerGroup, $project->subject_mode);
        $this->assertSame(1, $project->groups_per_subject);
        $this->assertSame(DeliverableType::Youtube, $project->deliverable_type);
    }

    public function test_four_subject_files_shared_by_two_groups_create_eight_groups(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $professor = User::factory()->professor()->create();
        $course = $this->course($professor);
        $students = User::factory()->count(3)->create();
        $course->students()->attach($students->pluck('id'));

        $this->actingAs($professor)
            ->post(route('professor.courses.projects.store', $course), [
                'title' => 'Projet multi sujets',
                'description' => 'Quatre briefs, deux groupes chacun.',
                'deliverable_type' => DeliverableType::File->value,
                'subject_mode' => SubjectMode::PerGroup->value,
                'groups_per_subject' => 2,
                'subjects' => [
                    UploadedFile::fake()->createWithContent('talvence.pdf', 'sujet-talvence'),
                    UploadedFile::fake()->createWithContent('mutuelle.pdf', 'sujet-mutuelle'),
                    UploadedFile::fake()->createWithContent('distribution.pdf', 'sujet-distribution'),
                    UploadedFile::fake()->createWithContent('logistique.pdf', 'sujet-logistique'),
                ],
                'starts_at' => '2026-09-01',
                'ends_at' => '2026-12-01',
            ])
            ->assertRedirect(route('dashboard', absolute: false))
            ->assertSessionHas(
                'success',
                'Projet créé. 8 groupes ont été créés. Chaque sujet est partagé par 2 groupes.',
            );

        $project = Project::query()->where('title', 'Projet multi sujets')->firstOrFail();
        $this->assertSame(2, $project->groups_per_subject);
        $this->assertSame(8, $project->groups()->count());
        $this->assertNull($project->subject_file_path);

        $byPath = $project->groups()->orderBy('id')->get()->groupBy('subject_file_path');
        $this->assertCount(4, $byPath);

        $contents = [];
        foreach ($byPath as $path => $groups) {
            $this->assertCount(2, $groups);
            $this->assertSame($groups[0]->subject_original_name, $groups[1]->subject_original_name);
            Storage::disk('local')->assertExists($path);
            Storage::disk('public')->assertMissing($path);
            $contents[] = Storage::disk('local')->get($path);
        }

        $this->assertEqualsCanonicalizing(
            ['sujet-talvence', 'sujet-mutuelle', 'sujet-distribution', 'sujet-logistique'],
            $contents,
        );

        $talvence = $project->groups()->where('subject_original_name', 'talvence.pdf')->orderBy('id')->get();
        $this->assertSame(['talvence 1', 'talvence 2'], $talvence->pluck('name')->all());
        $this->assertSame($talvence[0]->subject_file_path, $talvence[1]->subject_file_path);
        $talvenceShare = substr(hash('sha256', $talvence[0]->subject_file_path), 0, 12);
        $mutuelleShare = substr(hash('sha256', $project->groups()->where('name', 'mutuelle 1')->value('subject_file_path')), 0, 12);
        $this->assertNotSame($talvenceShare, $mutuelleShare);

        $this->actingAs($professor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('courses.0.projects.0.groups_per_subject', 2)
                ->where('courses.0.projects.0.groups_count', 8)
                ->has('courses.0.projects.0.groups', 8)
                ->where('courses.0.projects.0.groups.0.name', 'talvence 1')
                ->where('courses.0.projects.0.groups.0.subject.name', 'talvence.pdf')
                ->where('courses.0.projects.0.groups.0.subject_share', $talvenceShare)
                ->where('courses.0.projects.0.groups.1.subject_share', $talvenceShare)
                ->where('courses.0.projects.0.groups.2.subject_share', $mutuelleShare))
            ->assertDontSee('subjects/projects', false);

        $alice = $students[0];
        $bob = $students[1];
        $chloe = $students[2];
        $other = $project->groups()->where('subject_original_name', 'mutuelle.pdf')->firstOrFail();

        $this->actingAs($alice)
            ->post(route('student.groups.join-assigned'), ['group_id' => $talvence[0]->id])
            ->assertSessionHas('success', 'Vous avez rejoint « talvence 1 ».');
        $this->actingAs($bob)
            ->post(route('student.groups.join-assigned'), ['group_id' => $talvence[1]->id])
            ->assertSessionHas('success', 'Vous avez rejoint « talvence 2 ».');
        $this->actingAs($chloe)
            ->post(route('student.groups.join-assigned'), ['group_id' => $other->id])
            ->assertRedirect();

        $this->assertSame(
            'sujet-talvence',
            $this->actingAs($alice)->get(route('student.groups.subject', $talvence[0]))->streamedContent(),
        );
        $this->assertSame(
            'sujet-talvence',
            $this->actingAs($bob)->get(route('student.groups.subject', $talvence[1]))->streamedContent(),
        );
        $this->actingAs($alice)
            ->get(route('student.groups.subject', $other))
            ->assertForbidden();
        $this->actingAs($chloe)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('mutuelle.pdf', false)
            ->assertDontSee('talvence.pdf', false);

        $this->actingAs($professor)
            ->post(route('professor.projects.subjects.store', $project), [
                'groups_per_subject' => 5,
                'subjects' => [
                    UploadedFile::fake()->createWithContent('talvence.pdf', 'sujet-talvence-bis'),
                ],
            ])
            ->assertSessionHas('success', '2 groupes ont été créés. Chaque sujet est partagé par 2 groupes.');

        $project->refresh();
        $this->assertSame(2, $project->groups_per_subject);
        $this->assertSame(10, $project->groups()->count());
        $extra = $project->groups()->where('name', 'talvence (2) 1')->firstOrFail();
        $extraTwin = $project->groups()->where('name', 'talvence (2) 2')->firstOrFail();
        $this->assertSame($extra->subject_file_path, $extraTwin->subject_file_path);
        $this->assertNotSame($extra->subject_file_path, $talvence[0]->subject_file_path);
        $this->assertSame('sujet-talvence-bis', Storage::disk('local')->get($extra->subject_file_path));

        $firstPath = $talvence[0]->subject_file_path;
        $this->actingAs($professor)
            ->post(route('professor.projects.groups.subject.store', [$project, $talvence[0]]), [
                'subject' => UploadedFile::fake()->createWithContent('talvence-v2.pdf', 'sujet-talvence-v2'),
            ])
            ->assertSessionHas('success', 'Sujet remplacé pour 2 groupes.');

        $talvence[0]->refresh();
        $talvence[1]->refresh();
        $this->assertSame($talvence[0]->subject_file_path, $talvence[1]->subject_file_path);
        $this->assertNotSame($firstPath, $talvence[0]->subject_file_path);
        Storage::disk('local')->assertMissing($firstPath);
        $this->assertSame('sujet-talvence-v2', Storage::disk('local')->get($talvence[0]->subject_file_path));
        $this->assertSame('talvence-v2.pdf', $talvence[1]->subject_original_name);

        $this->actingAs($professor)
            ->delete(route('professor.projects.groups.destroy', [$project, $talvence[0]]), [
                'confirm' => true,
            ])
            ->assertSessionHas('success', 'Groupe effacé.');

        $this->assertDatabaseMissing('groups', ['id' => $talvence[0]->id]);
        $talvence[1]->refresh();
        Storage::disk('local')->assertExists($talvence[1]->subject_file_path);
        $this->assertSame('sujet-talvence-v2', Storage::disk('local')->get($talvence[1]->subject_file_path));

        $this->actingAs($professor)
            ->delete(route('professor.projects.groups.subject.destroy', [$project, $talvence[1]]), [
                'confirm' => true,
            ])
            ->assertSessionHas('success', 'Sujet effacé.');

        $this->assertDatabaseHas('groups', ['id' => $talvence[1]->id]);
        $this->assertNull($talvence[1]->fresh()->subject_file_path);
        Storage::disk('local')->assertMissing($talvence[1]->subject_file_path);
    }

    public function test_claimed_professor_group_leaves_the_list_but_stays_joinable_by_code(): void
    {
        $professor = User::factory()->professor()->create();
        $course = $this->course($professor);
        $course->update(['title' => 'Logistique']);
        $project = $this->project($course, SubjectMode::PerGroup);
        $project->update(['title' => 'Étude Talvence']);
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $course->students()->attach([$alice->id, $bob->id]);

        $open = Group::create([
            'project_id' => $project->id,
            'created_by' => $professor->id,
            'name' => 'Talvence 1',
            'invite_code' => 'TALV0001',
        ]);
        $taken = Group::create([
            'project_id' => $project->id,
            'created_by' => $professor->id,
            'name' => 'Talvence 2',
            'invite_code' => 'TALV0002',
            'subject_file_path' => 'subjects/groups/x/brief.pdf',
            'subject_original_name' => 'brief.pdf',
        ]);
        $taken->members()->attach($alice->id, ['is_leader' => false]);

        $this->actingAs($bob)
            ->get(route('student.groups.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('professorProjects', 1)
                ->where('professorProjects.0.course', 'Logistique')
                ->where('professorProjects.0.title', 'Étude Talvence')
                ->has('professorProjects.0.groups', 1)
                ->where('professorProjects.0.groups.0.id', $open->id)
                ->where('professorProjects.0.groups.0.name', 'Talvence 1')
                ->missing('professorProjects.0.groups.0.has_subject')
                ->where('professorProjects.0.has_claimed_groups', true));

        $this->actingAs($bob)
            ->from(route('student.groups.index'))
            ->post(route('student.groups.join-assigned'), ['group_id' => $taken->id])
            ->assertRedirect(route('student.groups.index'))
            ->assertSessionHasErrors([
                'group_id' => 'Ce groupe a déjà un membre. Rejoignez-le avec son code.',
            ]);

        $this->assertFalse($taken->members()->where('users.id', $bob->id)->exists());

        $this->actingAs($bob)
            ->post(route('student.groups.join'), ['invite_code' => 'talv0002'])
            ->assertRedirect()
            ->assertSessionHas('success', 'Vous avez rejoint « Talvence 2 ».');

        $this->assertTrue($taken->members()->where('users.id', $bob->id)->exists());

        $claire = User::factory()->create();
        $course->students()->attach($claire->id);
        $open->members()->attach($claire->id, ['is_leader' => false]);

        $david = User::factory()->create();
        $course->students()->attach($david->id);

        $this->actingAs($david)
            ->get(route('student.groups.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('professorProjects', 1)
                ->has('professorProjects.0.groups', 0)
                ->where('professorProjects.0.has_claimed_groups', true));

        $this->actingAs($alice)
            ->post(route('student.groups.leave', $taken))
            ->assertRedirect();
        $this->actingAs($claire)
            ->post(route('student.groups.leave', $open))
            ->assertRedirect();

        $this->actingAs($david)
            ->get(route('student.groups.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('professorProjects.0.groups', 1)
                ->where('professorProjects.0.groups.0.name', 'Talvence 1')
                ->where('professorProjects.0.has_claimed_groups', true));

        $this->actingAs($bob)
            ->post(route('student.groups.leave', $taken))
            ->assertRedirect();

        $this->actingAs($david)
            ->get(route('student.groups.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('professorProjects.0.groups', 2)
                ->where('professorProjects.0.groups.0.name', 'Talvence 1')
                ->where('professorProjects.0.groups.1.name', 'Talvence 2')
                ->where('professorProjects.0.has_claimed_groups', false));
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
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertNotNull(
            Group::query()->where('project_id', $shared->id)->where('name', 'Imposé')->value('invite_code'),
        );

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

        $this->assertSame(
            ['Imposé', 'Libre'],
            $shared->groups()->orderBy('name')->pluck('name')->all(),
        );
        $this->assertTrue($perGroup->groups()->where('name', 'Déjà là')->exists());
    }

    public function test_professor_adds_one_group_to_a_shared_project_without_wiping_the_others(): void
    {
        Storage::fake('local');

        $professor = User::factory()->professor()->create();
        $intruder = User::factory()->professor()->create();
        $course = $this->course($professor);
        $project = $this->project($course, SubjectMode::Shared);
        $projectPath = 'subjects/projects/'.$project->id.'/sujet.pdf';
        $project->update([
            'subject_file_path' => $projectPath,
            'subject_original_name' => 'sujet-commun.pdf',
        ]);
        Storage::disk('local')->put($projectPath, 'brief-projet');

        $student = User::factory()->create();
        $course->students()->attach($student->id);
        $existing = $this->studentGroup($project, $student, 'Déjà là');
        $existingCode = $existing->invite_code;

        $this->actingAs($intruder)
            ->post(route('professor.projects.groups.store', $project), ['name' => 'Intrus'])
            ->assertForbidden();

        $this->assertSame(1, $project->groups()->count());

        $this->actingAs($professor)
            ->post(route('professor.projects.groups.store', $project), ['name' => ''])
            ->assertSessionHasErrors('name')
            ->assertSessionHas('add_group_project_id', $project->id);

        $this->actingAs($professor)
            ->post(route('professor.projects.groups.store', $project), [
                'name' => 'Déjà là',
                'subject' => UploadedFile::fake()->createWithContent('autre.pdf', 'ne-pas-stocker'),
            ])
            ->assertSessionHasErrors('name');

        $response = $this->actingAs($professor)
            ->post(route('professor.projects.groups.store', $project), [
                'name' => 'Groupe C',
                'subject' => UploadedFile::fake()->createWithContent('ignore.pdf', 'ignore-moi'),
            ]);

        $created = Group::query()->where('name', 'Groupe C')->firstOrFail();
        $response
            ->assertRedirect()
            ->assertSessionHas('success', 'Groupe créé. Code : '.$created->invite_code);

        $existing->refresh();
        $project->refresh();
        $this->assertSame(2, $project->groups()->count());
        $this->assertSame('Déjà là', $existing->name);
        $this->assertSame($existingCode, $existing->invite_code);
        $this->assertSame($projectPath, $project->subject_file_path);
        $this->assertSame('sujet-commun.pdf', $project->subject_original_name);
        $this->assertNull($created->subject_file_path);
        $this->assertNull($created->subject_original_name);
        $this->assertSame($professor->id, $created->created_by);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{8}$/', $created->invite_code);
        $this->assertNotSame($existingCode, $created->invite_code);
        $this->assertSame(SubmissionStatus::Pending, $created->submission->status);
        $this->assertSame(['brief-projet'], collect(Storage::disk('local')->allFiles())->map(
            fn (string $path) => Storage::disk('local')->get($path),
        )->all());

        $joiner = User::factory()->create();
        $course->students()->attach($joiner->id);
        $this->actingAs($joiner)
            ->post(route('student.groups.join'), ['invite_code' => strtolower($created->invite_code)])
            ->assertSessionHas('success', 'Vous avez rejoint « Groupe C ».');

        $this->assertSame(
            'brief-projet',
            $this->actingAs($joiner)->get(route('student.groups.subject', $created))->streamedContent(),
        );

        $this->actingAs($professor)
            ->delete(route('professor.projects.groups.destroy', [$project, $existing]))
            ->assertForbidden();

        $this->actingAs($professor)
            ->delete(route('professor.projects.groups.destroy', [$project, $created]), [
                'confirm' => true,
            ])
            ->assertSessionHas('success', 'Groupe effacé.');

        $this->assertDatabaseMissing('groups', ['id' => $created->id]);
        $this->assertDatabaseHas('groups', ['id' => $existing->id]);
        $this->assertSame('brief-projet', Storage::disk('local')->get($projectPath));
        $this->assertDatabaseHas('users', ['id' => $joiner->id]);
    }

    public function test_professor_adds_one_group_to_a_multi_subject_project(): void
    {
        Storage::fake('local');

        $professor = User::factory()->professor()->create();
        $course = $this->course($professor);
        $project = $this->project($course, SubjectMode::PerGroup);
        $project->update(['groups_per_subject' => 2]);
        $subjectPath = 'subjects/projects/'.$project->id.'/talvence.pdf';
        Storage::disk('local')->put($subjectPath, 'brief-talvence');

        $alpha = Group::create([
            'project_id' => $project->id,
            'created_by' => $professor->id,
            'name' => 'Talvence 1',
            'invite_code' => 'TALV0001',
            'subject_file_path' => $subjectPath,
            'subject_original_name' => 'talvence.pdf',
        ]);
        $beta = Group::create([
            'project_id' => $project->id,
            'created_by' => $professor->id,
            'name' => 'Talvence 2',
            'invite_code' => 'TALV0002',
            'subject_file_path' => $subjectPath,
            'subject_original_name' => 'talvence.pdf',
        ]);
        $alpha->submission()->create(['status' => SubmissionStatus::Pending]);
        $beta->submission()->create(['status' => SubmissionStatus::Pending]);
        $member = User::factory()->create();
        $course->students()->attach($member->id);
        $alpha->members()->attach($member->id, ['is_leader' => false]);

        $empty = Group::create([
            'project_id' => $project->id,
            'created_by' => $professor->id,
            'name' => 'Sans sujet',
            'invite_code' => 'SANS0001',
        ]);
        $foreignProject = $this->project($course, SubjectMode::PerGroup);
        $foreign = Group::create([
            'project_id' => $foreignProject->id,
            'created_by' => $professor->id,
            'name' => 'Ailleurs',
            'subject_file_path' => 'subjects/projects/ailleurs.pdf',
            'subject_original_name' => 'ailleurs.pdf',
        ]);

        $this->actingAs($professor)
            ->post(route('professor.projects.groups.store', $project), ['name' => 'Sans fichier'])
            ->assertSessionHasErrors('subject')
            ->assertSessionHas('add_group_project_id', $project->id);

        $this->actingAs($professor)
            ->post(route('professor.projects.groups.store', $project), [
                'name' => 'Les deux',
                'existing_group_id' => $alpha->id,
                'subject' => UploadedFile::fake()->createWithContent('les-deux.pdf', 'trop'),
            ])
            ->assertSessionHasErrors('subject');

        $this->actingAs($professor)
            ->post(route('professor.projects.groups.store', $project), [
                'name' => 'Mauvais projet',
                'existing_group_id' => $foreign->id,
            ])
            ->assertSessionHasErrors('existing_group_id');

        $this->actingAs($professor)
            ->post(route('professor.projects.groups.store', $project), [
                'name' => 'Sujet vide',
                'existing_group_id' => $empty->id,
            ])
            ->assertSessionHasErrors('existing_group_id');

        $this->assertSame(3, $project->groups()->count());
        $this->assertSame(
            ['brief-talvence'],
            collect(Storage::disk('local')->allFiles())->map(
                fn (string $path) => Storage::disk('local')->get($path),
            )->all(),
        );

        $response = $this->actingAs($professor)
            ->post(route('professor.projects.groups.store', $project), [
                'name' => 'Relais',
                'existing_group_id' => $alpha->id,
            ]);

        $relay = Group::query()->where('name', 'Relais')->firstOrFail();
        $response->assertSessionHas('success', 'Groupe créé. Code : '.$relay->invite_code);
        $this->assertSame($subjectPath, $relay->subject_file_path);
        $this->assertSame('talvence.pdf', $relay->subject_original_name);
        $this->assertSame($professor->id, $relay->created_by);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{8}$/', $relay->invite_code);
        $this->assertSame(SubmissionStatus::Pending, $relay->submission->status);
        $this->assertSame(2, $project->fresh()->groups_per_subject);
        $alpha->refresh();
        $beta->refresh();
        $this->assertSame('TALV0001', $alpha->invite_code);
        $this->assertSame('TALV0002', $beta->invite_code);
        $this->assertSame($subjectPath, $alpha->subject_file_path);
        $this->assertSame($subjectPath, $beta->subject_file_path);

        $claire = User::factory()->create();
        $course->students()->attach($claire->id);

        $this->actingAs($claire)
            ->get(route('student.groups.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('professorProjects', 2)
                ->where('professorProjects', fn ($projects) => collect($projects)->contains(
                    fn ($entry) => $entry['id'] === $project->id
                        && collect($entry['groups'])->pluck('name')->all() === ['Relais', 'Sans sujet', 'Talvence 2'],
                )));

        $this->actingAs($claire)
            ->post(route('student.groups.join-assigned'), ['group_id' => $relay->id])
            ->assertSessionHas('success', 'Vous avez rejoint « Relais ».');

        $david = User::factory()->create();
        $course->students()->attach($david->id);

        $this->actingAs($david)
            ->get(route('student.groups.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('professorProjects', fn ($projects) => collect($projects)->contains(
                    fn ($entry) => $entry['id'] === $project->id
                        && $entry['has_claimed_groups'] === true
                        && collect($entry['groups'])->pluck('name')->all() === ['Sans sujet', 'Talvence 2'],
                )));

        $this->actingAs($david)
            ->post(route('student.groups.join'), ['invite_code' => strtolower($relay->invite_code)])
            ->assertSessionHas('success', 'Vous avez rejoint « Relais ».');

        $this->assertSame(
            'brief-talvence',
            $this->actingAs($claire)->get(route('student.groups.subject', $relay))->streamedContent(),
        );

        $upload = $this->actingAs($professor)
            ->post(route('professor.projects.groups.store', $project), [
                'name' => 'Horizon',
                'subject' => UploadedFile::fake()->createWithContent('horizon.pdf', 'brief-horizon'),
            ]);

        $horizon = Group::query()->where('name', 'Horizon')->firstOrFail();
        $upload->assertSessionHas('success', 'Groupe créé. Code : '.$horizon->invite_code);
        $this->assertSame('horizon.pdf', $horizon->subject_original_name);
        $this->assertNotSame($subjectPath, $horizon->subject_file_path);
        $this->assertSame('brief-horizon', Storage::disk('local')->get($horizon->subject_file_path));
        $this->assertSame('brief-talvence', Storage::disk('local')->get($subjectPath));
        $this->assertSame(5, $project->groups()->count());
        $this->assertSame(2, $project->fresh()->groups_per_subject);
        $this->assertSame('TALV0001', $alpha->fresh()->invite_code);
        $this->assertSame($subjectPath, $relay->fresh()->subject_file_path);
        $this->assertDatabaseHas('groups', ['id' => $foreign->id, 'project_id' => $foreignProject->id]);

        $this->actingAs($professor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('courses.0.projects.0.groups', fn ($groups) => collect($groups)
                    ->firstWhere('name', 'Horizon')['created_by'] === $professor->id
                    && collect($groups)->firstWhere('name', 'Horizon')['invite_code'] === $horizon->invite_code
                    && collect($groups)->firstWhere('name', 'Talvence 1')['invite_code'] === 'TALV0001'));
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

    public function test_multi_subject_project_accepts_a_pdf_larger_than_php_default_two_megabytes(): void
    {
        Storage::fake('local');

        $professor = User::factory()->professor()->create();
        $course = $this->course($professor);
        $path = $this->subjectPdfLargerThanTwoMegabytes();

        try {
            $this->actingAs($professor)
                ->post(route('professor.courses.projects.store', $course), [
                    'title' => 'TD logistique partagé',
                    'deliverable_type' => DeliverableType::File->value,
                    'subject_mode' => SubjectMode::PerGroup->value,
                    'groups_per_subject' => 2,
                    'subjects' => [
                        new UploadedFile($path, 'brief-td1-logistique.pdf', 'application/pdf', UPLOAD_ERR_OK, true),
                    ],
                    'starts_at' => '2026-09-01',
                    'ends_at' => '2026-10-15',
                ])
                ->assertRedirect(route('dashboard', absolute: false))
                ->assertSessionHas(
                    'success',
                    'Projet créé. 2 groupes ont été créés. Chaque sujet est partagé par 2 groupes.',
                );
        } finally {
            @unlink($path);
        }

        $project = Project::query()->where('title', 'TD logistique partagé')->firstOrFail();
        $groups = $project->groups()->orderBy('id')->get();
        $this->assertCount(2, $groups);
        $this->assertSame($groups[0]->subject_file_path, $groups[1]->subject_file_path);
        $this->assertSame('brief-td1-logistique.pdf', $groups[0]->subject_original_name);
        $this->assertGreaterThan(2 * 1024 * 1024, Storage::disk('local')->size($groups[0]->subject_file_path));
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
                'Ce groupe a déjà un membre. Rejoignez-le avec son code.',
                'Les groupes ont déjà un membre. Demandez le code à un partenaire.',
                "Seul ce groupe voit ce fichier. Ce n'est pas le livrable.",
                "Tous les groupes de ce projet voient ce fichier. Ce n'est pas le livrable.",
                "Le serveur a refusé le fichier de sujet avant l'enregistrement. Sa limite d'envoi est trop basse pour ce fichier.",
                'Le fichier de sujet dépasse la taille autorisée (:limit Mo).',
                'Taille maximale : :limit Mo.',
                'Groupes par sujet',
                'Combien de groupes sont créés avec chaque sujet. 4 fichiers et 2 groupes par sujet créent 8 groupes : chaque fichier est utilisé par 2 groupes.',
                ':count groupes ont été créés. Chaque sujet est partagé par :per groupes.',
                "Ce fichier est partagé par :count groupes. Ce n'est pas le livrable.",
                '1 groupe par sujet',
                'Ce groupe partage le fichier du projet. Les groupes déjà créés restent.',
                'Déposez un nouveau fichier ou choisissez un sujet déjà utilisé. Un seul groupe est ajouté. Les groupes déjà créés restent.',
                'Déposez le fichier de sujet de ce groupe. Un seul groupe est ajouté. Les groupes déjà créés restent.',
                'Nouveau fichier',
                'Sujet déjà utilisé',
                'Déposez un fichier ou choisissez un sujet déjà utilisé.',
                'Indiquez un seul sujet : un nouveau fichier, ou un sujet déjà utilisé.',
                'Choisissez un sujet de ce projet.',
                "Ce groupe n'a pas de fichier de sujet.",
                'Groupe créé. Code : :code',
                'Ce groupe sera effacé. Le fichier du projet reste. Les étudiants restent inscrits au cours.',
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
