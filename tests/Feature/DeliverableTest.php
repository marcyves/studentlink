<?php

namespace Tests\Feature;

use App\Enums\DeliverableType;
use App\Enums\EvaluationType;
use App\Enums\PeerEvaluationStatus;
use App\Enums\SubmissionStatus;
use App\Models\Course;
use App\Models\Group;
use App\Models\PeerEvaluation;
use App\Models\Project;
use App\Models\Submission;
use App\Models\SubmissionArchive;
use App\Models\SubmissionChangeRequest;
use App\Models\User;
use App\Services\PeerEvaluationSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DeliverableTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('public');
    }

    public function test_professor_sets_the_deliverable_type_when_creating_a_project(): void
    {
        $professor = User::factory()->professor()->create();
        $course = Course::create([
            'professor_id' => $professor->id,
            'title' => 'Cours',
            'code' => 'C-1',
            'join_code' => 'JOIN1',
        ]);

        $this->actingAs($professor)
            ->post(route('professor.courses.projects.store', $course), [
                'title' => 'Projet vidéo',
                'deliverable_type' => DeliverableType::Youtube->value,
                'starts_at' => '2026-09-01',
                'ends_at' => '2026-10-01',
            ])
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertDatabaseHas('projects', [
            'course_id' => $course->id,
            'title' => 'Projet vidéo',
            'deliverable_type' => DeliverableType::Youtube->value,
        ]);
    }

    public function test_only_the_course_professor_can_change_the_deliverable_type(): void
    {
        $owner = User::factory()->professor()->create();
        $other = User::factory()->professor()->create();
        $student = User::factory()->create();

        $project = Project::create([
            'course_id' => Course::create([
                'professor_id' => $owner->id,
                'title' => 'Cours',
                'code' => 'C-1',
                'join_code' => 'JOIN1',
            ])->id,
            'title' => 'Projet',
            'deliverable_type' => DeliverableType::None,
        ]);

        $this->actingAs($owner)
            ->put(route('professor.projects.deliverable.update', $project), [
                'deliverable_type' => DeliverableType::Image->value,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(DeliverableType::Image, $project->fresh()->deliverable_type);

        $this->actingAs($other)
            ->put(route('professor.projects.deliverable.update', $project), [
                'deliverable_type' => DeliverableType::Video->value,
            ])
            ->assertForbidden();

        $this->actingAs($student)
            ->put(route('professor.projects.deliverable.update', $project), [
                'deliverable_type' => DeliverableType::File->value,
            ])
            ->assertForbidden();

        $this->actingAs($owner)
            ->put(route('professor.projects.deliverable.update', $project), [
                'deliverable_type' => 'audio',
            ])
            ->assertSessionHasErrors('deliverable_type');

        $this->assertSame(DeliverableType::Image, $project->fresh()->deliverable_type);
    }

    public function test_professor_can_require_a_deliverable_on_a_project_that_already_has_groups(): void
    {
        $professor = User::factory()->professor()->create();
        $lea = User::factory()->create(['name' => 'Léa']);
        $camille = User::factory()->create(['name' => 'Camille']);

        $project = Project::create([
            'course_id' => Course::create([
                'professor_id' => $professor->id,
                'title' => 'Tutoriel',
                'code' => 'TUT-1',
                'join_code' => 'TUT00001',
            ])->id,
            'title' => 'Tutorial 1',
            'deliverable_type' => DeliverableType::None,
        ]);
        $this->assertNull($project->starts_at);
        $this->assertNull($project->ends_at);

        $logistics = Group::create([
            'project_id' => $project->id,
            'created_by' => $lea->id,
            'name' => 'Logistics Velrta 1',
            'subject_file_path' => 'subjects/projects/4/logistics.pdf',
            'subject_original_name' => 'Logistics Velrta.pdf',
        ]);
        $logistics->members()->attach($lea->id, ['is_leader' => true]);
        $logistics->submission()->create(['status' => SubmissionStatus::Pending]);

        $other = Group::create([
            'project_id' => $project->id,
            'created_by' => $camille->id,
            'name' => 'Mutuelle Alverne 1',
        ]);
        $other->members()->attach($camille->id, ['is_leader' => true]);
        $other->submission()->create(['status' => SubmissionStatus::Pending]);

        $dashboard = file_get_contents(resource_path('js/Pages/Professor/Dashboard.jsx'));
        $this->assertIsString($dashboard);
        $this->assertStringContainsString('Modifier le livrable', $dashboard);
        $this->assertStringContainsString('Livrable demandé', $dashboard);
        $this->assertStringContainsString('Les groupes déjà enregistrés utilisent ce type.', $dashboard);
        $this->assertStringContainsString("route('professor.projects.deliverable.update', project.id)", $dashboard);

        $this->actingAs($lea)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('groups.0.project.deliverable_type', 'none')
                ->where('groups.0.project.deliverable_label', 'Rien')
                ->where('groups.0.can_submit', true));

        $this->actingAs($professor)
            ->put(route('professor.projects.deliverable.update', $project), [
                'deliverable_type' => DeliverableType::File->value,
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Type de livrable mis à jour.');

        $project->refresh();
        $logistics->refresh();
        $this->assertSame(DeliverableType::File, $project->deliverable_type);
        $this->assertNull($project->starts_at);
        $this->assertNull($project->ends_at);
        $this->assertSame('Logistics Velrta 1', $logistics->name);
        $this->assertSame('subjects/projects/4/logistics.pdf', $logistics->subject_file_path);
        $this->assertSame('Logistics Velrta.pdf', $logistics->subject_original_name);
        $this->assertSame(SubmissionStatus::Pending, $logistics->submission->status);
        $this->assertSame('Mutuelle Alverne 1', $other->fresh()->name);
        $this->assertSame(2, $project->groups()->count());

        $this->actingAs($professor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('courses.0.projects.0.title', 'Tutorial 1')
                ->where('courses.0.projects.0.deliverable_type', 'file')
                ->where('courses.0.projects.0.deliverable_label', 'Fichier')
                ->where('courses.0.projects.0.groups_count', 2)
                ->where('courses.0.projects.0.groups.0.name', 'Logistics Velrta 1')
                ->where('courses.0.projects.0.groups.1.name', 'Mutuelle Alverne 1'));

        $this->actingAs($lea)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('groups.0.name', 'Logistics Velrta 1')
                ->where('groups.0.project.deliverable_type', 'file')
                ->where('groups.0.project.deliverable_label', 'Fichier')
                ->where('groups.0.can_submit', true)
                ->where('groups.0.deliverable.message', "Ce groupe n'a pas encore rendu son livrable."));

        $this->actingAs($professor)
            ->put(route('professor.projects.deliverable.update', $project), [
                'deliverable_type' => DeliverableType::Link->value,
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Type de livrable mis à jour.');

        $this->actingAs($camille)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('groups.0.name', 'Mutuelle Alverne 1')
                ->where('groups.0.project.deliverable_type', 'link')
                ->where('groups.0.project.deliverable_label', 'Lien')
                ->where('groups.0.can_submit', true));

        foreach (['en', 'it', 'es'] as $locale) {
            $translations = json_decode((string) file_get_contents(lang_path($locale.'.json')), true);
            $this->assertIsArray($translations);
            foreach ([
                'Modifier le livrable',
                'Livrable demandé',
                'Les groupes déjà enregistrés utilisent ce type.',
            ] as $key) {
                $this->assertArrayHasKey($key, $translations);
                $this->assertNotSame('', $translations[$key]);
            }
        }
    }

    #[DataProvider('deliverableTypes')]
    public function test_group_member_can_submit_each_deliverable_type(DeliverableType $type): void
    {
        [$author, $reviewer, $group] = $this->seedProject($type);

        $submission = $group->submission;
        $this->assertSame(SubmissionStatus::Pending, $submission->status);
        $this->assertNull($submission->submitted_at);

        $this->postSubmission($author, $group, $type)
            ->assertRedirect()
            ->assertSessionHas('success');

        $submission->refresh();

        $this->assertSame(1, $group->submission()->count());
        $this->assertSame(SubmissionStatus::Submitted, $submission->status);
        $this->assertNotNull($submission->submitted_at);
        $this->assertStoredContent($type, $submission);

        $evaluation = PeerEvaluation::query()
            ->where('reviewer_id', $reviewer->id)
            ->where('type', EvaluationType::Inter)
            ->where('reviewee_group_id', $group->id)
            ->firstOrFail();

        $this->actingAs($reviewer)
            ->get(route('student.evaluations.show', $evaluation))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/Evaluations/Show')
                ->where('evaluation.deliverable.type', $type->value)
                ->where('evaluation.deliverable.type_label', $type->label())
                ->where('evaluation.deliverable.submitted', $type !== DeliverableType::None)
                ->where('evaluation.deliverable.message', $this->expectedMessage($type))
                ->where('evaluation.deliverable.url', $this->expectedUrl($type, $submission))
                ->where('evaluation.deliverable.link', $this->expectedLink($type))
                ->where('evaluation.deliverable.embed_url', $this->expectedEmbed($type))
                ->where('evaluation.deliverable.original_name', $this->expectedOriginalName($type)));
    }

    public function test_submission_rejects_content_of_the_wrong_type(): void
    {
        [$author, , $imageGroup] = $this->seedProject(DeliverableType::Image);

        $this->actingAs($author)
            ->post(route('student.groups.submission.store', $imageGroup), [
                'file' => UploadedFile::fake()->create('notes.pdf', 40, 'application/pdf'),
            ])
            ->assertSessionHasErrors('file');

        $imageGroup->submission->refresh();
        $this->assertSame(SubmissionStatus::Pending, $imageGroup->submission->status);
        $this->assertNull($imageGroup->submission->submitted_at);
        $this->assertNull($imageGroup->submission->file_path);

        [, , $videoGroup] = $this->seedProject(DeliverableType::Video);
        $videoAuthor = $videoGroup->members()->first();

        $this->actingAs($videoAuthor)
            ->post(route('student.groups.submission.store', $videoGroup), [
                'file' => UploadedFile::fake()->image('photo.jpg'),
            ])
            ->assertSessionHasErrors('file');

        $this->assertSame(SubmissionStatus::Pending, $videoGroup->submission->fresh()->status);

        [, , $youtubeGroup] = $this->seedProject(DeliverableType::Youtube);
        $youtubeAuthor = $youtubeGroup->members()->first();

        $this->actingAs($youtubeAuthor)
            ->post(route('student.groups.submission.store', $youtubeGroup), [
                'url' => 'https://vimeo.com/123456789',
            ])
            ->assertSessionHasErrors('url');

        $youtubeGroup->submission->refresh();
        $this->assertSame(SubmissionStatus::Pending, $youtubeGroup->submission->status);
        $this->assertNull($youtubeGroup->submission->url);
        $this->assertNull($youtubeGroup->submission->submitted_at);

        Storage::disk('public')->assertDirectoryEmpty('submissions');
    }

    public function test_only_group_members_can_submit(): void
    {
        [$author, $reviewer, $group] = $this->seedProject(DeliverableType::None);
        $outsider = User::factory()->create();

        $this->actingAs($outsider)
            ->post(route('student.groups.submission.store', $group))
            ->assertForbidden();

        $this->actingAs($reviewer)
            ->post(route('student.groups.submission.store', $group))
            ->assertForbidden();

        $this->assertSame(SubmissionStatus::Pending, $group->submission->fresh()->status);

        $this->actingAs($author)
            ->post(route('student.groups.submission.store', $group))
            ->assertRedirect();

        $this->assertSame(SubmissionStatus::Submitted, $group->submission->fresh()->status);

        $group->load('project.course');

        $this->actingAs($author)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('groups.0.submission.status', 'pending')
                ->where('groups.0.submission.label', 'En cours')
                ->where('groups.0.can_submit', true)
                ->where('groups.0.deliverable.submitted', false)
                ->where('groups.0.deliverable.message', "Aucun livrable n'a été demandé."));

        $this->actingAs($group->project->course->professor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('courses.0.stats.submitted', 0)
                ->where('courses.0.projects.0.groups.0.submission_status', 'pending')
                ->where('courses.0.projects.0.groups.0.submission_label', 'En cours')
                ->where('courses.0.projects.0.groups.0.deliverable.submitted', false));
    }

    public function test_a_second_post_is_refused(): void
    {
        [$author, , $group] = $this->seedProject(DeliverableType::Link);
        $member = User::factory()->create();
        $group->members()->attach($member->id, ['is_leader' => false]);

        $this->actingAs($member)
            ->post(route('student.groups.submission.store', $group), [
                'url' => 'https://example.com/premier',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->actingAs($author)
            ->post(route('student.groups.submission.store', $group), [
                'url' => 'https://example.com/second',
            ])
            ->assertForbidden();

        $this->actingAs($member)
            ->post(route('student.groups.submission.store', $group), [
                'url' => 'https://example.com/encore',
            ])
            ->assertForbidden();

        $submission = $group->submission->fresh();
        $this->assertSame(SubmissionStatus::Submitted, $submission->status);
        $this->assertSame('https://example.com/premier', $submission->url);
        $this->assertSame($member->id, $submission->submitted_by);
        $this->assertSame(0, SubmissionArchive::query()->count());
    }

    public function test_a_partial_set_of_change_requests_does_not_archive(): void
    {
        [$poster, , $group] = $this->seedProject(DeliverableType::Link);
        $first = User::factory()->create();
        $second = User::factory()->create();
        $outsider = User::factory()->create();
        $group->members()->attach([
            $first->id => ['is_leader' => false],
            $second->id => ['is_leader' => false],
        ]);

        $this->actingAs($poster)
            ->post(route('student.groups.submission.store', $group), [
                'url' => 'https://example.com/livrable',
            ])
            ->assertRedirect();

        $this->actingAs($poster)
            ->post(route('student.groups.submission.change-request', $group))
            ->assertForbidden();

        $this->actingAs($outsider)
            ->post(route('student.groups.submission.change-request', $group))
            ->assertForbidden();

        $this->actingAs($first)
            ->post(route('student.groups.submission.change-request', $group))
            ->assertRedirect()
            ->assertSessionHas('success', 'Votre demande de changement a été enregistrée.');

        $this->actingAs($first)
            ->post(route('student.groups.submission.store', $group), [
                'url' => 'https://example.com/remplace',
            ])
            ->assertForbidden();

        $submission = $group->submission->fresh();
        $this->assertSame(SubmissionStatus::Submitted, $submission->status);
        $this->assertSame('https://example.com/livrable', $submission->url);
        $this->assertNull($submission->file_path);
        $this->assertSame(0, SubmissionArchive::query()->count());
        $this->assertSame(1, SubmissionChangeRequest::query()->count());

        $this->actingAs($second)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('groups.0.can_submit', false)
                ->where('groups.0.can_request_change', true)
                ->where('groups.0.change_requests_count', 1)
                ->where('groups.0.change_requests_required', 2));
    }

    public function test_a_full_set_of_change_requests_archives_and_allows_a_new_post(): void
    {
        [$poster, , $group] = $this->seedProject(DeliverableType::File);
        $first = User::factory()->create();
        $second = User::factory()->create();
        $group->members()->attach([
            $first->id => ['is_leader' => false],
            $second->id => ['is_leader' => false],
        ]);

        $this->postSubmission($poster, $group, DeliverableType::File)
            ->assertRedirect()
            ->assertSessionHas('success');

        $posted = $group->submission->fresh();
        $archivedPath = $posted->file_path;
        $this->assertNotNull($archivedPath);
        Storage::disk('public')->assertExists($archivedPath);

        $this->actingAs($first)
            ->post(route('student.groups.submission.change-request', $group))
            ->assertRedirect()
            ->assertSessionHas('success', 'Votre demande de changement a été enregistrée.');

        $this->assertSame(0, SubmissionArchive::query()->count());
        $this->assertSame(SubmissionStatus::Submitted, $group->submission->fresh()->status);

        $this->actingAs($second)
            ->post(route('student.groups.submission.change-request', $group))
            ->assertRedirect()
            ->assertSessionHas('success', 'Le livrable a été archivé. Le groupe peut en déposer un nouveau.');

        $archive = SubmissionArchive::query()->firstOrFail();
        $this->assertSame($group->id, $archive->group_id);
        $this->assertSame($poster->id, $archive->submitted_by);
        $this->assertSame(SubmissionStatus::Archived, $archive->status);
        $this->assertSame($archivedPath, $archive->file_path);
        $this->assertSame('rapport.pdf', $archive->original_name);
        Storage::disk('public')->assertExists($archivedPath);

        $current = $group->submission->fresh();
        $this->assertSame(SubmissionStatus::Pending, $current->status);
        $this->assertNull($current->file_path);
        $this->assertNull($current->url);
        $this->assertNull($current->submitted_by);
        $this->assertSame(0, SubmissionChangeRequest::query()->count());

        $this->actingAs($first)
            ->post(route('student.groups.submission.store', $group), [
                'file' => UploadedFile::fake()->create('notes.pdf', 80, 'application/pdf'),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $current->refresh();
        $this->assertSame(SubmissionStatus::Submitted, $current->status);
        $this->assertSame($first->id, $current->submitted_by);
        $this->assertSame('notes.pdf', $current->original_name);
        $this->assertNotSame($archivedPath, $current->file_path);
        Storage::disk('public')->assertExists($archivedPath);
        Storage::disk('public')->assertExists($current->file_path);
        $this->assertSame(1, SubmissionArchive::query()->count());

        $this->actingAs($poster)
            ->post(route('student.groups.submission.store', $group), [
                'file' => UploadedFile::fake()->create('autre.pdf', 40, 'application/pdf'),
            ])
            ->assertForbidden();

        $this->assertSame('notes.pdf', $current->fresh()->original_name);
        Storage::disk('public')->assertExists($archivedPath);
    }

    public function test_an_open_dashboard_partial_reload_shows_the_deposit_after_cancellation(): void
    {
        [$poster, , $group] = $this->seedProject(DeliverableType::File);
        $first = User::factory()->create();
        $second = User::factory()->create();
        $group->members()->attach([
            $first->id => ['is_leader' => false],
            $second->id => ['is_leader' => false],
        ]);

        $this->postSubmission($poster, $group, DeliverableType::File)->assertRedirect();

        $this->actingAs($first)
            ->post(route('student.groups.submission.change-request', $group))
            ->assertRedirect()
            ->assertSessionHas('success', 'Votre demande de changement a été enregistrée.');

        $watching = $this->actingAs($first)->get(route('dashboard'));
        $watching->assertOk()->assertInertia(fn ($page) => $page
            ->where('groups.0.can_submit', false)
            ->where('groups.0.change_requests_count', 1)
            ->where('groups.0.deliverable.submitted', true));

        $revisionWhileWaiting = $watching->inertiaProps('groups.0.revision');
        $this->assertCount(3, $revisionWhileWaiting);
        $this->assertSame(0, $revisionWhileWaiting[1]);

        $version = $watching->inertiaPage()['version'];

        $this->actingAs($second)
            ->post(route('student.groups.submission.change-request', $group))
            ->assertRedirect()
            ->assertSessionHas('success', 'Le livrable a été archivé. Le groupe peut en déposer un nouveau.');

        $reload = $this->actingAs($first)
            ->get(route('dashboard'), [
                'X-Inertia' => 'true',
                'X-Inertia-Version' => (string) $version,
                'X-Inertia-Partial-Component' => 'Student/Dashboard',
                'X-Inertia-Partial-Data' => 'groups,stats',
            ]);

        $reload->assertOk();
        $reload->assertJsonPath('component', 'Student/Dashboard');
        $reload->assertJsonPath('props.groups.0.can_submit', true);
        $reload->assertJsonPath('props.groups.0.can_request_change', false);
        $reload->assertJsonPath('props.groups.0.change_requested', false);
        $reload->assertJsonPath('props.groups.0.is_poster', false);
        $reload->assertJsonPath('props.groups.0.submission.status', 'pending');
        $reload->assertJsonPath('props.groups.0.deliverable.submitted', false);
        $reload->assertJsonPath('props.groups.0.deliverable.url', null);
        $reload->assertJsonPath('props.groups.0.deliverable.message', "Ce groupe n'a pas encore rendu son livrable.");
        $reload->assertJsonPath('props.groups.0.project.deliverable_type', 'file');

        $revisionAfter = $reload->json('props.groups.0.revision');
        $this->assertCount(3, $revisionAfter);
        $this->assertGreaterThan($revisionWhileWaiting[1], $revisionAfter[1]);

        $posterReload = $this->actingAs($poster)
            ->get(route('dashboard'), [
                'X-Inertia' => 'true',
                'X-Inertia-Version' => (string) $version,
                'X-Inertia-Partial-Component' => 'Student/Dashboard',
                'X-Inertia-Partial-Data' => 'groups,stats',
            ]);

        $posterReload->assertOk();
        $posterReload->assertJsonPath('props.groups.0.can_submit', true);
        $posterReload->assertJsonPath('props.groups.0.is_poster', false);
        $posterReload->assertJsonPath('props.groups.0.deliverable.submitted', false);
        $posterReload->assertJsonPath('props.groups.0.project.deliverable_type', 'file');
    }

    public function test_the_only_member_cannot_cancel_the_deliverable(): void
    {
        [$author, , $group] = $this->seedProject(DeliverableType::Link);

        $this->actingAs($author)
            ->post(route('student.groups.submission.store', $group), [
                'url' => 'https://example.com/seul',
            ])
            ->assertRedirect();

        $this->actingAs($author)
            ->post(route('student.groups.submission.change-request', $group))
            ->assertForbidden();

        $this->actingAs($author)
            ->post(route('student.groups.submission.store', $group), [
                'url' => 'https://example.com/autre',
            ])
            ->assertForbidden();

        $submission = $group->submission->fresh();
        $this->assertSame(SubmissionStatus::Submitted, $submission->status);
        $this->assertSame('https://example.com/seul', $submission->url);
        $this->assertSame(0, SubmissionArchive::query()->count());

        $this->actingAs($author)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('groups.0.can_submit', false)
                ->where('groups.0.is_poster', true)
                ->where('groups.0.can_request_change', false)
                ->where('groups.0.change_requests_required', 0));
    }

    public function test_a_departure_completes_the_vote_when_every_remaining_member_has_requested(): void
    {
        [$poster, , $group] = $this->seedProject(DeliverableType::Youtube);
        $first = User::factory()->create();
        $second = User::factory()->create();
        $group->members()->attach([
            $first->id => ['is_leader' => false],
            $second->id => ['is_leader' => false],
        ]);

        $this->postSubmission($poster, $group, DeliverableType::Youtube)->assertRedirect();

        $this->actingAs($first)
            ->post(route('student.groups.submission.change-request', $group))
            ->assertSessionHas('success', 'Votre demande de changement a été enregistrée.');

        $this->assertSame(0, SubmissionArchive::query()->count());

        $this->actingAs($second)
            ->post(route('student.groups.leave', $group))
            ->assertRedirect();

        $archive = SubmissionArchive::query()->firstOrFail();
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $archive->url);
        $this->assertSame(SubmissionStatus::Pending, $group->submission->fresh()->status);

        $this->actingAs($first)
            ->post(route('student.groups.submission.store', $group), [
                'url' => 'https://youtu.be/dQw4w9WgXcQ',
            ])
            ->assertRedirect();

        $this->assertSame(SubmissionStatus::Submitted, $group->submission->fresh()->status);
    }

    public function test_a_deliverable_is_visible_only_when_the_current_row_has_a_file_or_link(): void
    {
        Storage::fake('local');

        $professor = User::factory()->professor()->create();
        $otherProfessor = User::factory()->professor()->create();
        $member = User::factory()->create(['name' => 'Léa']);
        $emptyMember = User::factory()->create(['name' => 'Camille']);
        $linkMember = User::factory()->create(['name' => 'Nina']);
        $reviewer = User::factory()->create();
        $outsider = User::factory()->create();

        $project = Project::create([
            'course_id' => Course::create([
                'professor_id' => $professor->id,
                'title' => 'Cours',
                'code' => 'C-'.str()->random(6),
                'join_code' => strtoupper(str()->random(8)),
            ])->id,
            'title' => 'Projet',
            'deliverable_type' => DeliverableType::File,
        ]);

        $withFile = $this->groupWithMember($project, $member, 'Dossier');
        Storage::disk('local')->put('submissions/'.$withFile->id.'/rapport.pdf', 'contenu-local');
        $withFile->submission()->create([
            'status' => SubmissionStatus::Submitted,
            'file_path' => 'submissions/'.$withFile->id.'/rapport.pdf',
            'original_name' => 'rapport.pdf',
            'submitted_by' => $member->id,
            'submitted_at' => now(),
        ]);

        $empty = $this->groupWithMember($project, $emptyMember, 'Vide');
        Storage::disk('public')->put('submissions/'.$empty->id.'/archive.pdf', 'ancien');
        $emptySubmission = $empty->submission()->create([
            'status' => SubmissionStatus::Submitted,
            'file_path' => 'submissions/'.$empty->id.'/manquant.pdf',
            'submitted_by' => $emptyMember->id,
            'submitted_at' => now(),
        ]);
        SubmissionArchive::query()->create([
            'group_id' => $empty->id,
            'submission_id' => $emptySubmission->id,
            'submitted_by' => $emptyMember->id,
            'status' => SubmissionStatus::Archived,
            'file_path' => 'submissions/'.$empty->id.'/archive.pdf',
            'original_name' => 'archive.pdf',
            'submitted_at' => now()->subHour(),
            'archived_at' => now(),
        ]);

        $linked = $this->groupWithMember($project, $linkMember, 'Lien');
        $linked->submission()->create([
            'status' => SubmissionStatus::Submitted,
            'url' => 'https://example.com/dossier',
            'submitted_by' => $linkMember->id,
            'submitted_at' => now(),
        ]);

        PeerEvaluation::query()->create([
            'project_id' => $project->id,
            'reviewer_id' => $reviewer->id,
            'type' => EvaluationType::Inter,
            'reviewee_group_id' => $withFile->id,
            'status' => PeerEvaluationStatus::Pending,
        ]);

        $download = route('groups.deliverable', $withFile);

        $this->actingAs($professor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('courses.0.stats.submitted', 2)
                ->where('courses.0.projects.0.groups.0.name', 'Dossier')
                ->where('courses.0.projects.0.groups.0.submission_status', 'submitted')
                ->where('courses.0.projects.0.groups.0.submission_label', 'Rendu')
                ->where('courses.0.projects.0.groups.0.deliverable.submitted', true)
                ->where('courses.0.projects.0.groups.0.deliverable.url', $download)
                ->where('courses.0.projects.0.groups.0.deliverable.original_name', 'rapport.pdf')
                ->where('courses.0.projects.0.groups.1.name', 'Vide')
                ->where('courses.0.projects.0.groups.1.submission_status', 'pending')
                ->where('courses.0.projects.0.groups.1.submission_label', 'En cours')
                ->where('courses.0.projects.0.groups.1.deliverable.submitted', false)
                ->where('courses.0.projects.0.groups.1.deliverable.url', null)
                ->where('courses.0.projects.0.groups.1.deliverable.link', null)
                ->where('courses.0.projects.0.groups.1.deliverable.message', "Ce groupe n'a pas encore rendu son livrable.")
                ->where('courses.0.projects.0.groups.2.name', 'Lien')
                ->where('courses.0.projects.0.groups.2.submission_label', 'Rendu')
                ->where('courses.0.projects.0.groups.2.deliverable.submitted', true)
                ->where('courses.0.projects.0.groups.2.deliverable.type', 'link')
                ->where('courses.0.projects.0.groups.2.deliverable.link', 'https://example.com/dossier')
                ->where('courses.0.projects.0.groups.2.deliverable.url', null));

        $this->actingAs($member)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('groups.0.submission.label', 'Rendu')
                ->where('groups.0.can_submit', false)
                ->where('groups.0.deliverable.submitted', true)
                ->where('groups.0.deliverable.url', $download));

        $this->actingAs($linkMember)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('groups.0.submission.label', 'Rendu')
                ->where('groups.0.deliverable.submitted', true)
                ->where('groups.0.deliverable.link', 'https://example.com/dossier'));

        $this->actingAs($emptyMember)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('groups.0.submission.status', 'pending')
                ->where('groups.0.submission.label', 'En cours')
                ->where('groups.0.can_submit', true)
                ->where('groups.0.deliverable.submitted', false)
                ->where('groups.0.deliverable.url', null));

        foreach ([$professor, $member, $reviewer] as $viewer) {
            $response = $this->actingAs($viewer)->get($download);
            $response->assertOk();
            $this->assertSame('contenu-local', $response->streamedContent());
            $this->assertStringContainsString('rapport.pdf', (string) $response->headers->get('content-disposition'));
        }

        $this->actingAs($outsider)->get($download)->assertForbidden();
        $this->actingAs($otherProfessor)->get($download)->assertForbidden();
        $this->actingAs($professor)->get(route('groups.deliverable', $empty))->assertNotFound();

        $this->actingAs($emptyMember)
            ->post(route('student.groups.submission.store', $empty), [
                'file' => UploadedFile::fake()->create('notes.pdf', 20, 'application/pdf'),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $empty->unsetRelation('submission');
        $fresh = $empty->submission()->firstOrFail();
        $this->assertSame(SubmissionStatus::Submitted, $fresh->status);
        $this->assertSame('notes.pdf', $fresh->original_name);
        Storage::disk('public')->assertExists($fresh->file_path);
        Storage::disk('public')->assertExists('submissions/'.$empty->id.'/archive.pdf');

        $this->actingAs($emptyMember)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('groups.0.submission.label', 'Rendu')
                ->where('groups.0.can_submit', false)
                ->where('groups.0.deliverable.submitted', true)
                ->where('groups.0.deliverable.url', route('groups.deliverable', $empty))
                ->where('groups.0.deliverable.original_name', 'notes.pdf'));

        $replaced = $this->actingAs($professor)->get(route('groups.deliverable', $empty));
        $replaced->assertOk();
        $this->assertStringContainsString('notes.pdf', (string) $replaced->headers->get('content-disposition'));
    }

    /**
     * @return array<string, array{0: DeliverableType}>
     */
    public static function deliverableTypes(): array
    {
        return [
            'rien' => [DeliverableType::None],
            'fichier' => [DeliverableType::File],
            'lien' => [DeliverableType::Link],
            'image' => [DeliverableType::Image],
            'vidéo' => [DeliverableType::Video],
            'vidéo youtube' => [DeliverableType::Youtube],
        ];
    }

    private function groupWithMember(Project $project, User $member, string $name): Group
    {
        $group = Group::create([
            'project_id' => $project->id,
            'created_by' => $member->id,
            'name' => $name,
        ]);
        $group->members()->attach($member->id, ['is_leader' => true]);

        return $group;
    }

    /**
     * @return array{0: User, 1: User, 2: Group}
     */
    private function seedProject(DeliverableType $type): array
    {
        $professor = User::factory()->professor()->create();
        $author = User::factory()->create();
        $reviewer = User::factory()->create();

        $project = Project::create([
            'course_id' => Course::create([
                'professor_id' => $professor->id,
                'title' => 'Cours',
                'code' => 'C-'.str()->random(6),
                'join_code' => strtoupper(str()->random(8)),
            ])->id,
            'title' => 'Projet',
            'deliverable_type' => $type,
        ]);

        $group = Group::create([
            'project_id' => $project->id,
            'created_by' => $author->id,
            'name' => 'Auteurs',
        ]);
        $group->members()->attach($author->id, ['is_leader' => true]);
        $group->submission()->create(['status' => SubmissionStatus::Pending]);

        $readers = Group::create([
            'project_id' => $project->id,
            'created_by' => $reviewer->id,
            'name' => 'Lecteurs',
        ]);
        $readers->members()->attach($reviewer->id, ['is_leader' => true]);
        $readers->submission()->create(['status' => SubmissionStatus::Pending]);

        app(PeerEvaluationSyncService::class)->syncForProject($project);

        return [$author, $reviewer, $group->fresh('submission')];
    }

    private function postSubmission(User $user, Group $group, DeliverableType $type): TestResponse
    {
        $payload = match ($type) {
            DeliverableType::None => [],
            DeliverableType::File => [
                'file' => UploadedFile::fake()->create('rapport.pdf', 120, 'application/pdf'),
            ],
            DeliverableType::Link => [
                'url' => 'https://example.com/livrable',
            ],
            DeliverableType::Image => [
                'file' => UploadedFile::fake()->image('schema.png'),
            ],
            DeliverableType::Video => [
                'file' => UploadedFile::fake()->create('demo.mp4', 200, 'video/mp4'),
            ],
            DeliverableType::Youtube => [
                'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            ],
        };

        return $this->actingAs($user)->post(
            route('student.groups.submission.store', $group),
            $payload,
        );
    }

    private function assertStoredContent(DeliverableType $type, Submission $submission): void
    {
        if ($type->storesFile()) {
            $this->assertFileStored($submission, $this->expectedOriginalName($type));

            return;
        }

        $this->assertNull($submission->file_path);
        $this->assertSame($this->expectedLink($type), $submission->url);
    }

    private function assertFileStored(Submission $submission, string $originalName): void
    {
        $this->assertNotNull($submission->file_path);
        $this->assertNull($submission->url);
        $this->assertSame($originalName, $submission->original_name);
        Storage::disk('public')->assertExists($submission->file_path);
        $this->assertStringStartsWith('submissions/', $submission->file_path);
    }

    private function expectedMessage(DeliverableType $type): ?string
    {
        return $type === DeliverableType::None
            ? 'Aucun livrable n\'a été demandé.'
            : null;
    }

    private function expectedUrl(DeliverableType $type, Submission $submission): ?string
    {
        if (! $type->storesFile()) {
            return null;
        }

        return route('groups.deliverable', $submission->group_id);
    }

    private function expectedLink(DeliverableType $type): ?string
    {
        return match ($type) {
            DeliverableType::Link => 'https://example.com/livrable',
            DeliverableType::Youtube => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            default => null,
        };
    }

    private function expectedEmbed(DeliverableType $type): ?string
    {
        return $type === DeliverableType::Youtube
            ? 'https://www.youtube.com/embed/dQw4w9WgXcQ'
            : null;
    }

    private function expectedOriginalName(DeliverableType $type): ?string
    {
        return match ($type) {
            DeliverableType::File => 'rapport.pdf',
            DeliverableType::Image => 'schema.png',
            DeliverableType::Video => 'demo.mp4',
            default => null,
        };
    }
}
