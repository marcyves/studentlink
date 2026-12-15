<?php

namespace Tests\Feature;

use App\Enums\DeliverableType;
use App\Enums\SubmissionStatus;
use App\Models\Course;
use App\Models\Group;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfessorGroupRosterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_professor_sees_each_groups_members_and_deliverable_link(): void
    {
        $professor = User::factory()->professor()->create();
        $other = User::factory()->professor()->create();
        $alice = User::factory()->create(['name' => 'Alice Bernard']);
        $camille = User::factory()->create(['name' => 'Camille Duval']);
        $marc = User::factory()->create(['name' => 'Marc Augier']);
        $nina = User::factory()->create(['name' => 'Nina Leroy']);
        $leo = User::factory()->create(['name' => 'Léo Martin']);

        $project = $this->projectFor($professor, DeliverableType::Link);

        $alpha = $this->groupOn($project, $alice, 'Équipe Alpha');
        $alpha->members()->attach([
            $camille->id => ['is_leader' => false],
            $marc->id => ['is_leader' => false],
        ]);
        $alpha->submission()->create([
            'status' => SubmissionStatus::Submitted,
            'url' => 'https://example.com/alpha',
            'submitted_by' => $alice->id,
            'submitted_at' => now(),
        ]);

        $beta = $this->groupOn($project, $nina, 'Équipe Beta');
        $beta->submission()->create(['status' => SubmissionStatus::Pending]);

        $unsafe = $this->groupOn($project, $leo, 'Équipe Gamma');
        $unsafe->submission()->create([
            'status' => SubmissionStatus::Submitted,
            'url' => 'javascript:alert(1)',
            'submitted_by' => $leo->id,
            'submitted_at' => now(),
        ]);

        $empty = Group::create([
            'project_id' => $project->id,
            'created_by' => $professor->id,
            'name' => 'Équipe Delta',
        ]);
        $empty->submission()->create(['status' => SubmissionStatus::Pending]);

        $this->actingAs($professor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Professor/Dashboard')
                ->has('courses.0.projects.0.groups', 4)
                ->where('courses.0.projects.0.groups.0.name', 'Équipe Alpha')
                ->where('courses.0.projects.0.groups.0.members_count', 3)
                ->where('courses.0.projects.0.groups.0.members', [
                    ['id' => $alice->id, 'name' => 'Alice Bernard'],
                    ['id' => $camille->id, 'name' => 'Camille Duval'],
                    ['id' => $marc->id, 'name' => 'Marc Augier'],
                ])
                ->missing('courses.0.projects.0.groups.0.members.0.email')
                ->where('courses.0.projects.0.groups.0.deliverable.submitted', true)
                ->where('courses.0.projects.0.groups.0.submission_status', 'submitted')
                ->where('courses.0.projects.0.groups.0.submission_label', 'Rendu')
                ->where('courses.0.projects.0.groups.0.deliverable.type', 'link')
                ->where('courses.0.projects.0.groups.0.deliverable.link', 'https://example.com/alpha')
                ->where('courses.0.projects.0.groups.0.deliverable.url', null)
                ->where('courses.0.projects.0.groups.1.name', 'Équipe Beta')
                ->where('courses.0.projects.0.groups.1.members_count', 1)
                ->where('courses.0.projects.0.groups.1.members.0.name', 'Nina Leroy')
                ->where('courses.0.projects.0.groups.1.deliverable.submitted', false)
                ->where('courses.0.projects.0.groups.1.deliverable.link', null)
                ->where('courses.0.projects.0.groups.2.members_count', 1)
                ->where('courses.0.projects.0.groups.2.members.0.name', 'Léo Martin')
                ->where('courses.0.projects.0.groups.2.deliverable.submitted', false)
                ->where('courses.0.projects.0.groups.2.submission_status', 'pending')
                ->where('courses.0.projects.0.groups.2.submission_label', 'En cours')
                ->where('courses.0.projects.0.groups.2.deliverable.link', null)
                ->where('courses.0.projects.0.groups.2.deliverable.url', null)
                ->where('courses.0.stats.submitted', 1)
                ->where('courses.0.projects.0.groups.3.name', 'Équipe Delta')
                ->where('courses.0.projects.0.groups.3.members_count', 0)
                ->where('courses.0.projects.0.groups.3.members', [])
                ->where('courses.0.projects.0.groups.3.deliverable.link', null));

        $this->actingAs($other)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Professor/Dashboard')
                ->has('courses', 0)
                ->missing('courses.0'));
    }

    public function test_professor_sees_a_file_deliverable_link(): void
    {
        Storage::fake('public');

        $professor = User::factory()->professor()->create();
        $author = User::factory()->create(['name' => 'Alice Bernard']);
        $project = $this->projectFor($professor, DeliverableType::File);
        $group = $this->groupOn($project, $author, 'Équipe Alpha');

        $path = UploadedFile::fake()
            ->create('rapport.pdf', 20, 'application/pdf')
            ->store('submissions/'.$group->id, 'public');

        $group->submission()->create([
            'status' => SubmissionStatus::Submitted,
            'file_path' => $path,
            'original_name' => 'rapport.pdf',
            'submitted_by' => $author->id,
            'submitted_at' => now(),
        ]);

        $this->actingAs($professor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('courses.0.projects.0.groups.0.members_count', 1)
                ->where('courses.0.projects.0.groups.0.members.0.name', 'Alice Bernard')
                ->where('courses.0.projects.0.groups.0.deliverable.submitted', true)
                ->where('courses.0.projects.0.groups.0.deliverable.type', 'file')
                ->where('courses.0.projects.0.groups.0.deliverable.original_name', 'rapport.pdf')
                ->where('courses.0.projects.0.groups.0.deliverable.url', route('groups.deliverable', $group))
                ->where('courses.0.projects.0.groups.0.deliverable.link', null));
    }

    public function test_professor_groups_are_laid_out_as_responsive_cards(): void
    {
        $dashboard = file_get_contents(resource_path('js/Pages/Professor/Dashboard.jsx'));

        $this->assertIsString($dashboard);
        $this->assertStringContainsString('function ProfessorGroupCard', $dashboard);
        $this->assertMatchesRegularExpression(
            '/<ul className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">/',
            $dashboard,
        );
        $this->assertStringContainsString('border-t-rose bg-surface-container', $dashboard);
        $this->assertStringContainsString('shadow-ipag', $dashboard);
        $this->assertDoesNotMatchRegularExpression(
            '/<div className="divide-y divide-line">/',
            $dashboard,
        );
    }

    private function projectFor(User $professor, DeliverableType $type): Project
    {
        return Project::create([
            'course_id' => Course::create([
                'professor_id' => $professor->id,
                'title' => 'Management de projet',
                'code' => 'MP-'.str()->upper(str()->random(4)),
                'join_code' => str()->upper(str()->random(8)),
            ])->id,
            'title' => 'Plateforme collaborative',
            'deliverable_type' => $type,
        ]);
    }

    private function groupOn(Project $project, User $leader, string $name): Group
    {
        $group = Group::create([
            'project_id' => $project->id,
            'created_by' => $leader->id,
            'name' => $name,
        ]);
        $group->members()->attach($leader->id, ['is_leader' => true]);

        return $group;
    }
}
