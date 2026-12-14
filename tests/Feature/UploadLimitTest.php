<?php

namespace Tests\Feature;

use App\Enums\DeliverableType;
use App\Enums\InterfaceLocale;
use App\Enums\SubjectMode;
use App\Enums\SubmissionStatus;
use App\Models\Course;
use App\Models\Group;
use App\Models\Project;
use App\Models\StudentLinkSetting;
use App\Models\User;
use App\Support\UploadLimit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UploadLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_administrator_sets_the_upload_limit_from_the_settings_page(): void
    {
        $admin = User::factory()->admin()->create();

        $this->assertSame(UploadLimit::DEFAULT_MEGABYTES, StudentLinkSetting::current()->max_upload_megabytes);
        $this->assertSame(20, UploadLimit::megabytes());

        $this->actingAs($admin)
            ->get(route('admin.settings.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('settings.max_upload_megabytes', 20)
                ->where('settings.default_upload_megabytes', 20)
                ->where('settings.max_upload_megabytes_ceiling', UploadLimit::MAX_MEGABYTES)
                ->where('settings.server_upload_megabytes', 64));

        $this->actingAs($admin)
            ->patch(route('admin.settings.update'), [
                'require_registration_domain' => true,
                'max_upload_megabytes' => 32,
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Paramètres enregistrés.');

        $this->assertSame(32, UploadLimit::megabytes());

        $this->actingAs($admin)
            ->from(route('admin.settings.edit'))
            ->patch(route('admin.settings.update'), [
                'require_registration_domain' => true,
                'max_upload_megabytes' => 64,
            ])
            ->assertInvalid([
                'max_upload_megabytes' => 'La taille maximale doit être entre 1 et 50 Mo.',
            ]);

        $this->assertSame(32, StudentLinkSetting::current()->refresh()->max_upload_megabytes);

        $this->actingAs(User::factory()->professor()->create())
            ->patch(route('admin.settings.update'), [
                'require_registration_domain' => true,
                'max_upload_megabytes' => 10,
            ])
            ->assertForbidden();
    }

    public function test_subject_and_deliverable_uploads_follow_the_administrator_limit(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $professor = User::factory()->professor()->create();
        $course = Course::create([
            'professor_id' => $professor->id,
            'title' => 'Cours',
            'code' => 'LIM-1',
            'join_code' => 'LIM1',
        ]);

        $this->actingAs($professor)
            ->post(route('professor.courses.projects.store', $course), [
                'title' => 'Sous la limite',
                'deliverable_type' => DeliverableType::File->value,
                'subject_mode' => SubjectMode::Shared->value,
                'subject' => UploadedFile::fake()->create('brief.pdf', 12 * 1024, 'application/pdf'),
                'starts_at' => '2026-09-01',
                'ends_at' => '2026-10-15',
            ])
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertSame('brief.pdf', Project::query()->where('title', 'Sous la limite')->firstOrFail()->subject_original_name);

        $professor->update(['locale' => InterfaceLocale::English]);

        $this->actingAs($professor)
            ->post(route('professor.courses.projects.store', $course), [
                'title' => 'Au-dessus de la limite',
                'deliverable_type' => DeliverableType::File->value,
                'subject_mode' => SubjectMode::Shared->value,
                'subject' => UploadedFile::fake()->create('trop-gros.pdf', 21 * 1024, 'application/pdf'),
                'starts_at' => '2026-09-01',
                'ends_at' => '2026-10-15',
            ])
            ->assertInvalid([
                'subject' => 'The subject file is larger than the allowed size (20 MB).',
            ]);

        $professor->update(['locale' => InterfaceLocale::French]);
        StudentLinkSetting::current()->update(['max_upload_megabytes' => 5]);

        $student = User::factory()->create();
        $course->students()->attach($student->id);
        $project = $course->projects()->where('title', 'Sous la limite')->firstOrFail();
        $group = Group::create([
            'project_id' => $project->id,
            'created_by' => $student->id,
            'name' => 'Alpha',
        ]);
        $group->members()->attach($student->id, ['is_leader' => true]);
        $group->submission()->create(['status' => SubmissionStatus::Pending]);

        $this->actingAs($student)
            ->post(route('student.groups.submission.store', $group), [
                'file' => UploadedFile::fake()->create('rapport.pdf', 6 * 1024, 'application/pdf'),
            ])
            ->assertInvalid([
                'file' => 'Le fichier dépasse la taille autorisée (5 Mo).',
            ]);

        $this->actingAs($student)
            ->post(route('student.groups.submission.store', $group), [
                'file' => UploadedFile::fake()->create('rapport.pdf', 4 * 1024, 'application/pdf'),
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Livrable enregistré.');
    }
}
