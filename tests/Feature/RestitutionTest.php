<?php

namespace Tests\Feature;

use App\Enums\EvaluationType;
use App\Enums\PeerEvaluationStatus;
use App\Enums\RestitutionStatus;
use App\Enums\RubricKind;
use App\Enums\SubjectMode;
use App\Models\Course;
use App\Models\Group;
use App\Models\PeerEvaluation;
use App\Models\Project;
use App\Models\RestitutionPlan;
use App\Models\Rubric;
use App\Models\RubricCriterion;
use App\Models\User;
use App\Services\PeerEvaluationSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RestitutionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('local');
    }

    public function test_restitution_is_only_for_the_professor_of_a_multi_subject_project(): void
    {
        [$professor, $project] = $this->scene();
        $project->update(['subject_mode' => SubjectMode::Shared]);
        $other = User::factory()->professor()->create();

        $this->actingAs($professor)
            ->get(route('professor.restitutions.edit', $project))
            ->assertNotFound();

        $project->update(['subject_mode' => SubjectMode::PerGroup]);

        $this->actingAs($other)
            ->get(route('professor.restitutions.edit', $project))
            ->assertForbidden();
    }

    public function test_professor_prepares_rounds_that_students_cannot_see_until_launch(): void
    {
        [$professor, $project, $consultant, $direction, $talvence, $orvella, $talvenceAgain, $alverne] = $this->scene();

        app(PeerEvaluationSyncService::class)->syncForProject($project);
        $this->assertDatabaseHas('peer_evaluations', [
            'project_id' => $project->id,
            'type' => EvaluationType::Inter->value,
        ]);

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), $this->payload($talvence, $talvenceAgain))
            ->assertSessionHasErrors('rounds');

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), [
                'rounds' => [[
                    'pairs' => [
                        [
                            'consultant_group_id' => $talvence->id,
                            'direction_group_id' => $orvella->id,
                        ],
                        [
                            'consultant_group_id' => $talvence->id,
                            'direction_group_id' => $alverne->id,
                        ],
                    ],
                ]],
                'consultant_criteria' => [['id' => null, 'label' => 'Diagnostic']],
                'direction_criteria' => [['id' => null, 'label' => 'Rôle']],
            ])
            ->assertSessionHasErrors('rounds');

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), $this->payload($talvence, $orvella, [[
                'pairs' => [[
                    'consultant_group_id' => $orvella->id,
                    'direction_group_id' => $alverne->id,
                ]],
            ]]))
            ->assertRedirect(route('professor.restitutions.edit', $project));

        $plan = RestitutionPlan::query()->where('project_id', $project->id)->firstOrFail();
        $this->assertSame(RestitutionStatus::Draft, $plan->status);
        $this->assertNull($plan->launched_at);
        $this->assertSame(2, $plan->pairs()->count());
        $this->assertDatabaseMissing('peer_evaluations', [
            'project_id' => $project->id,
            'type' => EvaluationType::Inter->value,
        ]);
        $this->assertDatabaseMissing('peer_evaluations', [
            'project_id' => $project->id,
            'type' => EvaluationType::Consultant->value,
        ]);

        $pair = $plan->pairs()->where('round', 1)->firstOrFail();

        $this->actingAs($direction)
            ->get(route('student.restitutions.subject', $pair))
            ->assertForbidden();

        $this->actingAs($direction)
            ->get(route('student.evaluations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Student/Evaluations/Index')
                ->where('pending', fn ($pending) => collect($pending)->pluck('type')->intersect(['consultant', 'direction', 'inter'])->isEmpty())
            );

        $this->actingAs($consultant)
            ->get(route('student.groups.subject', $talvence))
            ->assertOk();

        $this->actingAs($direction)
            ->get(route('student.groups.subject', $talvence))
            ->assertForbidden();
    }

    public function test_launch_reveals_roles_subjects_and_the_two_crossed_grids(): void
    {
        [$professor, $project, $consultant, $direction, $talvence, $orvella, $talvenceAgain, $alverne, $partner, $intra] = $this->scene();

        $intra->delete();

        $this->actingAs($professor)
            ->post(route('professor.restitutions.launch', $project), [
                'rounds' => [[
                    'pairs' => [[
                        'consultant_group_id' => $talvence->id,
                        'direction_group_id' => $orvella->id,
                    ]],
                ]],
                'consultant_criteria' => [['id' => null, 'label' => 'Diagnostic']],
                'direction_criteria' => [['id' => null, 'label' => 'Rôle']],
            ])
            ->assertSessionHasErrors('launch');

        $intra = Rubric::query()->where('project_id', $project->id)->where('kind', RubricKind::Peer)->first()
            ->criteria()->create([
                'label' => 'Implication',
                'weight' => 100,
                'max_score' => 5,
                'sort_order' => 0,
            ]);

        $this->actingAs($professor)
            ->post(route('professor.restitutions.launch', $project), $this->payload($talvence, $orvella, [[
                'pairs' => [[
                    'consultant_group_id' => $orvella->id,
                    'direction_group_id' => $alverne->id,
                ]],
            ]]))
            ->assertRedirect(route('professor.restitutions.edit', $project));

        $plan = RestitutionPlan::query()->where('project_id', $project->id)->firstOrFail();
        $this->assertSame(RestitutionStatus::Launched, $plan->status);
        $this->assertNotNull($plan->launched_at);

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), $this->payload($talvence, $orvella))
            ->assertSessionHasErrors('launch');

        $roundOne = $plan->pairs()->where('round', 1)->firstOrFail();
        $roundTwo = $plan->pairs()->where('round', 2)->firstOrFail();

        $this->actingAs($direction)
            ->get(route('student.restitutions.subject', $roundOne))
            ->assertOk()
            ->assertDownload('Talvence.pdf');

        $this->actingAs($consultant)
            ->get(route('student.restitutions.subject', $roundOne))
            ->assertForbidden();

        $this->actingAs($direction)
            ->get(route('student.restitutions.subject', $roundTwo))
            ->assertForbidden();

        $alverneMember = $alverne->members()->first();
        $this->actingAs($alverneMember)
            ->get(route('student.restitutions.subject', $roundTwo))
            ->assertOk()
            ->assertDownload('Orvella.pdf');

        $gridA = PeerEvaluation::query()
            ->where('reviewer_id', $direction->id)
            ->where('type', EvaluationType::Consultant)
            ->where('restitution_pair_id', $roundOne->id)
            ->firstOrFail();
        $diagnostic = $gridA->project->rubricFor(EvaluationType::Consultant)->criteria()->firstOrFail();
        $this->assertSame(RubricKind::Consultant, $diagnostic->rubric->kind);
        $this->assertSame(4, $diagnostic->max_score);

        $this->actingAs($direction)
            ->get(route('student.evaluations.show', $gridA))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('evaluation.mode', 'scale')
                ->where('evaluation.reviewer_role', 'direction')
                ->where('evaluation.round', 1)
                ->where('evaluation.subject.name', 'Talvence.pdf')
            );

        $this->actingAs($direction)
            ->put(route('student.evaluations.update', $gridA), [
                'scores' => [$gridA->id => [$diagnostic->id => 4]],
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $this->assertDatabaseHas('peer_evaluation_scores', [
            'peer_evaluation_id' => $gridA->id,
            'rubric_criterion_id' => $diagnostic->id,
            'score' => 4,
        ]);

        $gridB = PeerEvaluation::query()
            ->where('reviewer_id', $consultant->id)
            ->where('type', EvaluationType::Direction)
            ->where('restitution_pair_id', $roundOne->id)
            ->firstOrFail();
        $role = $gridB->project->rubricFor(EvaluationType::Direction)->criteria()->firstOrFail();

        $this->actingAs($consultant)
            ->get(route('student.evaluations.show', $gridB))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('evaluation.reviewer_role', 'consultant')
                ->missing('evaluation.subject')
            );

        $this->actingAs($consultant)
            ->put(route('student.evaluations.update', $gridB), [
                'scores' => [$gridB->id => [$role->id => 0]],
            ])
            ->assertSessionHasErrors();

        $this->actingAs($consultant)
            ->put(route('student.evaluations.update', $gridB), [
                'scores' => [$gridB->id => [$role->id => 5]],
            ])
            ->assertSessionHasErrors();

        $this->actingAs($consultant)
            ->put(route('student.evaluations.update', $gridB), [
                'scores' => [$gridB->id => [$role->id => 3]],
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $intraEvaluation = PeerEvaluation::query()
            ->where('reviewer_id', $partner->id)
            ->where('type', EvaluationType::Intra)
            ->where('reviewee_user_id', $consultant->id)
            ->firstOrFail();

        $this->actingAs($partner)
            ->put(route('student.evaluations.update', $intraEvaluation), [
                'scores' => [$intraEvaluation->id => [$intra->id => 4]],
            ])
            ->assertSessionHasErrors('scores');

        $this->actingAs($partner)
            ->put(route('student.evaluations.update', $intraEvaluation), [
                'scores' => [$intraEvaluation->id => [$intra->id => 2]],
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $this->assertSame(PeerEvaluationStatus::Completed, $intraEvaluation->refresh()->status);
        $this->assertDatabaseMissing('peer_evaluations', [
            'project_id' => $project->id,
            'type' => EvaluationType::Inter->value,
        ]);

        $late = User::factory()->create();
        $orvella->members()->attach($late->id);

        $this->actingAs($late)
            ->get(route('student.evaluations.index'))
            ->assertOk();

        $this->assertDatabaseHas('peer_evaluations', [
            'reviewer_id' => $late->id,
            'type' => EvaluationType::Consultant->value,
            'restitution_pair_id' => $roundOne->id,
            'reviewee_group_id' => $talvence->id,
        ]);

        $this->actingAs($professor)
            ->delete(route('professor.projects.groups.destroy', [$project, $talvence]), [
                'confirm' => true,
            ])
            ->assertSessionHasErrors('confirm');

        $this->assertModelExists($talvence);

        $this->assertNotSame($talvenceAgain->id, $orvella->id);
    }

    /**
     * @return array{0: User, 1: Project, 2: User, 3: User, 4: Group, 5: Group, 6: Group, 7: Group, 8: User, 9: RubricCriterion}
     */
    private function scene(): array
    {
        $professor = User::factory()->professor()->create();
        $consultant = User::factory()->create(['name' => 'Camille']);
        $partner = User::factory()->create(['name' => 'Paul']);
        $direction = User::factory()->create(['name' => 'Dominique']);
        $alverneMember = User::factory()->create(['name' => 'Alex']);
        $sameCase = User::factory()->create(['name' => 'Sam']);

        $course = Course::create([
            'professor_id' => $professor->id,
            'title' => 'ISM',
            'code' => 'ISM-1',
            'join_code' => 'ISMJOIN',
        ]);
        $course->students()->attach([
            $consultant->id,
            $partner->id,
            $direction->id,
            $alverneMember->id,
            $sameCase->id,
        ]);

        $project = Project::create([
            'course_id' => $course->id,
            'title' => 'Consultants face à la direction',
            'subject_mode' => SubjectMode::PerGroup,
            'groups_per_subject' => 2,
        ]);

        $rubric = Rubric::create([
            'project_id' => $project->id,
            'name' => 'Intra',
            'kind' => RubricKind::Peer,
        ]);
        $intra = $rubric->criteria()->create([
            'label' => 'Implication',
            'weight' => 100,
            'max_score' => 5,
            'sort_order' => 0,
        ]);

        $talvence = $this->group($project, $professor, 'Talvence 1', 'subjects/talvence.pdf', 'Talvence.pdf', [$consultant, $partner]);
        $orvella = $this->group($project, $professor, 'Orvella 1', 'subjects/orvella.pdf', 'Orvella.pdf', [$direction]);
        $talvenceAgain = $this->group($project, $professor, 'Talvence 2', 'subjects/talvence.pdf', 'Talvence.pdf', [$sameCase]);
        $alverne = $this->group($project, $professor, 'Alverne 1', 'subjects/alverne.pdf', 'Alverne.pdf', [$alverneMember]);

        return [$professor, $project, $consultant, $direction, $talvence, $orvella, $talvenceAgain, $alverne, $partner, $intra];
    }

    /**
     * @param  list<User>  $members
     */
    private function group(Project $project, User $professor, string $name, string $path, string $original, array $members): Group
    {
        Storage::disk('local')->put($path, 'brief '.$original);

        $group = Group::create([
            'project_id' => $project->id,
            'created_by' => $professor->id,
            'name' => $name,
            'subject_file_path' => $path,
            'subject_original_name' => $original,
        ]);

        foreach ($members as $index => $member) {
            $group->members()->attach($member->id, ['is_leader' => $index === 0]);
        }

        return $group;
    }

    /**
     * @param  list<array{pairs: list<array{consultant_group_id: int, direction_group_id: int}>}>  $laterRounds
     * @return array<string, mixed>
     */
    private function payload(Group $consultant, Group $direction, array $laterRounds = []): array
    {
        return [
            'rounds' => array_merge([[
                'pairs' => [[
                    'consultant_group_id' => $consultant->id,
                    'direction_group_id' => $direction->id,
                ]],
            ]], $laterRounds),
            'consultant_criteria' => [['id' => null, 'label' => 'Diagnostic']],
            'direction_criteria' => [['id' => null, 'label' => 'Rôle']],
        ];
    }
}
