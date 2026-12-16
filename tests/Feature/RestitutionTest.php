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
        [$professor, $project, $consultant, $direction, $talvence, $orvella, , $alverne] = $this->scene();

        app(PeerEvaluationSyncService::class)->syncForProject($project);
        $this->assertDatabaseHas('peer_evaluations', [
            'project_id' => $project->id,
            'type' => EvaluationType::Inter->value,
        ]);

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
        $launchedAt = $plan->launched_at?->copy();
        $this->assertNotNull($launchedAt);

        $this->actingAs($professor)
            ->post(route('professor.restitutions.launch', $project), $this->payload($talvence, $orvella, [[
                'pairs' => [[
                    'consultant_group_id' => $orvella->id,
                    'direction_group_id' => $alverne->id,
                ]],
            ]]))
            ->assertSessionHasErrors('launch');

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), [
                ...$this->savedCriteria($project),
                'rounds' => [
                    ['pairs' => [[
                        'consultant_group_id' => $talvence->id,
                        'direction_group_id' => $orvella->id,
                    ]]],
                    ['pairs' => [[
                        'consultant_group_id' => $orvella->id,
                        'direction_group_id' => $alverne->id,
                    ]]],
                ],
            ])
            ->assertRedirect(route('professor.restitutions.edit', $project))
            ->assertSessionHas('success', 'Appariement mis à jour. Les étudiants voient la nouvelle répartition.');

        $plan->refresh();
        $this->assertSame(RestitutionStatus::Launched, $plan->status);
        $this->assertTrue($plan->launched_at?->eq($launchedAt));

        $roundOne = $plan->livePairs()->where('round', 1)->firstOrFail();
        $roundTwo = $plan->livePairs()->where('round', 2)->firstOrFail();
        $this->assertSame(1, $roundOne->active_round);
        $this->assertNull($roundOne->retired_at);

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

        $gridA->project->rubric()->update(['points_to_distribute' => 1]);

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

        $gridA->project->rubric()->update(['points_to_distribute' => null]);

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

    public function test_professor_can_change_pairing_after_launch_without_hiding_scores_that_still_apply(): void
    {
        [$professor, $project, $consultant, $direction, $talvence, $orvella, $talvenceAgain, $alverne] = $this->scene();

        $this->actingAs($professor)
            ->post(route('professor.restitutions.launch', $project), $this->payload($talvence, $orvella, [[
                'pairs' => [[
                    'consultant_group_id' => $orvella->id,
                    'direction_group_id' => $alverne->id,
                ]],
            ]]))
            ->assertRedirect(route('professor.restitutions.edit', $project));

        $plan = RestitutionPlan::query()->where('project_id', $project->id)->firstOrFail();
        $launchedAt = $plan->launched_at?->copy();
        $kept = $plan->livePairs()->where('round', 1)->firstOrFail();
        $broken = $plan->livePairs()->where('round', 2)->firstOrFail();

        $gridA = PeerEvaluation::query()
            ->where('reviewer_id', $direction->id)
            ->where('type', EvaluationType::Consultant)
            ->where('restitution_pair_id', $kept->id)
            ->firstOrFail();
        $diagnostic = $gridA->project->rubricFor(EvaluationType::Consultant)->criteria()->firstOrFail();
        $this->actingAs($direction)
            ->put(route('student.evaluations.update', $gridA), [
                'scores' => [$gridA->id => [$diagnostic->id => 4]],
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $gridB = PeerEvaluation::query()
            ->where('reviewer_id', $consultant->id)
            ->where('type', EvaluationType::Direction)
            ->where('restitution_pair_id', $kept->id)
            ->firstOrFail();
        $role = $gridB->project->rubricFor(EvaluationType::Direction)->criteria()->firstOrFail();
        $this->actingAs($consultant)
            ->put(route('student.evaluations.update', $gridB), [
                'scores' => [$gridB->id => [$role->id => 3]],
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $alverneMember = $alverne->members()->first();
        $brokenGrid = PeerEvaluation::query()
            ->where('reviewer_id', $alverneMember->id)
            ->where('type', EvaluationType::Consultant)
            ->where('restitution_pair_id', $broken->id)
            ->firstOrFail();
        $this->actingAs($alverneMember)
            ->put(route('student.evaluations.update', $brokenGrid), [
                'scores' => [$brokenGrid->id => [$diagnostic->id => 2]],
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $directionOnBrokenPair = PeerEvaluation::query()
            ->where('reviewer_id', $direction->id)
            ->where('type', EvaluationType::Direction)
            ->where('restitution_pair_id', $broken->id)
            ->firstOrFail();
        $this->actingAs($direction)
            ->put(route('student.evaluations.update', $directionOnBrokenPair), [
                'scores' => [$directionOnBrokenPair->id => [$role->id => 1]],
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $criteria = $this->savedCriteria($project);

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), [
                ...$criteria,
                'consultant_criteria' => [['id' => $diagnostic->id, 'label' => 'Autre diagnostic']],
                'rounds' => [
                    ['pairs' => [[
                        'consultant_group_id' => $talvence->id,
                        'direction_group_id' => $orvella->id,
                    ]]],
                    ['pairs' => [[
                        'consultant_group_id' => $orvella->id,
                        'direction_group_id' => $alverne->id,
                    ]]],
                ],
            ])
            ->assertSessionHasErrors('consultant_criteria');
        $this->assertSame('Diagnostic', $diagnostic->refresh()->label);

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), [
                ...$criteria,
                'rounds' => [],
            ])
            ->assertSessionHasErrors('rounds');

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), [
                ...$criteria,
                'rounds' => [
                    ['pairs' => [[
                        'consultant_group_id' => $orvella->id,
                        'direction_group_id' => $alverne->id,
                    ]]],
                    ['pairs' => [[
                        'consultant_group_id' => $talvence->id,
                        'direction_group_id' => $orvella->id,
                    ]]],
                ],
            ])
            ->assertRedirect(route('professor.restitutions.edit', $project));

        $kept->refresh();
        $broken->refresh();
        $plan->refresh();
        $this->assertSame(RestitutionStatus::Launched, $plan->status);
        $this->assertTrue($plan->launched_at?->eq($launchedAt));
        $this->assertSame(2, $kept->round);
        $this->assertSame(2, $kept->active_round);
        $this->assertNull($kept->retired_at);
        $this->assertSame(1, $broken->round);
        $this->assertSame(1, $broken->active_round);
        $this->assertNull($broken->retired_at);
        $this->assertSame(4, $gridA->scores()->firstOrFail()->score);
        $this->assertSame(2, $brokenGrid->scores()->firstOrFail()->score);

        $this->actingAs($direction)
            ->get(route('student.evaluations.show', $gridA))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('evaluation.round', 2)
                ->where('evaluation.subject.name', 'Talvence.pdf')
            );

        $this->actingAs($direction)
            ->get(route('student.restitutions.subject', $kept))
            ->assertOk()
            ->assertDownload('Talvence.pdf');

        $sameCase = $talvenceAgain->members()->first();
        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), [
                ...$criteria,
                'rounds' => [
                    ['pairs' => [[
                        'consultant_group_id' => $talvenceAgain->id,
                        'direction_group_id' => $alverne->id,
                    ]]],
                    ['pairs' => [[
                        'consultant_group_id' => $talvence->id,
                        'direction_group_id' => $orvella->id,
                    ]]],
                ],
            ])
            ->assertRedirect(route('professor.restitutions.edit', $project));

        $kept->refresh();
        $broken->refresh();
        $plan->refresh();
        $this->assertTrue($plan->launched_at?->eq($launchedAt));
        $this->assertNull($kept->retired_at);
        $this->assertSame(2, $kept->round);
        $this->assertNotNull($broken->retired_at);
        $this->assertNull($broken->active_round);
        $this->assertSame($kept->id, $gridA->refresh()->restitution_pair_id);
        $this->assertSame($broken->id, $brokenGrid->refresh()->restitution_pair_id);
        $this->assertSame(4, $gridA->scores()->firstOrFail()->score);
        $this->assertSame(3, $gridB->scores()->firstOrFail()->score);
        $this->assertSame(2, $brokenGrid->scores()->firstOrFail()->score);
        $this->assertSame(1, $directionOnBrokenPair->scores()->firstOrFail()->score);
        $this->assertSame(1, $plan->pairs()->whereNotNull('retired_at')->count());
        $this->assertSame(2, $plan->livePairs()->count());

        $replacement = $plan->livePairs()
            ->where('consultant_group_id', $talvenceAgain->id)
            ->where('direction_group_id', $alverne->id)
            ->firstOrFail();
        $this->assertNotSame($broken->id, $replacement->id);

        $this->actingAs($professor)
            ->get(route('professor.restitutions.edit', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Professor/Restitutions/Edit')
                ->where('project.launched', true)
                ->where('rounds', [
                    ['pairs' => [[
                        'consultant_group_id' => $talvenceAgain->id,
                        'direction_group_id' => $alverne->id,
                    ]]],
                    ['pairs' => [[
                        'consultant_group_id' => $talvence->id,
                        'direction_group_id' => $orvella->id,
                    ]]],
                ])
                ->where('consultant_criteria.0.label', 'Diagnostic')
            );

        $this->actingAs($direction)
            ->get(route('student.evaluations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('completed', fn ($completed) => collect($completed)->pluck('id')->contains($gridA->id)
                    && collect($completed)->contains(fn ($row) => $row['id'] === $gridA->id && $row['round'] === 2))
                ->where('completed', fn ($completed) => collect($completed)->pluck('id')->doesntContain($directionOnBrokenPair->id))
                ->where('pending', fn ($pending) => collect($pending)->pluck('id')->doesntContain($directionOnBrokenPair->id))
            );

        $this->actingAs($direction)
            ->get(route('student.evaluations.show', $directionOnBrokenPair))
            ->assertForbidden();
        $this->actingAs($direction)
            ->put(route('student.evaluations.update', $directionOnBrokenPair), [
                'scores' => [$directionOnBrokenPair->id => [$role->id => 4]],
            ])
            ->assertForbidden();
        $this->assertSame(1, $directionOnBrokenPair->scores()->firstOrFail()->score);

        $this->actingAs($alverneMember)
            ->get(route('student.restitutions.subject', $broken))
            ->assertForbidden();
        $this->actingAs($alverneMember)
            ->get(route('student.evaluations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('completed', fn ($completed) => collect($completed)->pluck('id')->doesntContain($brokenGrid->id))
                ->where('pending', fn ($pending) => collect($pending)->pluck('id')->doesntContain($brokenGrid->id))
            );

        $this->assertDatabaseHas('peer_evaluations', [
            'reviewer_id' => $alverneMember->id,
            'type' => EvaluationType::Consultant->value,
            'restitution_pair_id' => $replacement->id,
            'reviewee_group_id' => $talvenceAgain->id,
            'status' => PeerEvaluationStatus::Pending->value,
        ]);
        $this->assertDatabaseHas('peer_evaluations', [
            'reviewer_id' => $sameCase->id,
            'type' => EvaluationType::Direction->value,
            'restitution_pair_id' => $replacement->id,
            'reviewee_group_id' => $alverne->id,
        ]);

        $this->actingAs($alverneMember)
            ->get(route('student.restitutions.subject', $replacement))
            ->assertOk()
            ->assertDownload('Talvence.pdf');

        $csv = $this->actingAs($professor)
            ->get(route('professor.grades.export', $project))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('Manche 2 · Talvence 1', $csv);
        $this->assertStringContainsString('Dominique', $csv);
        $this->assertStringNotContainsString('Alex', $csv);

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), [
                ...$criteria,
                'rounds' => [
                    ['pairs' => [[
                        'consultant_group_id' => $orvella->id,
                        'direction_group_id' => $alverne->id,
                    ]]],
                    ['pairs' => [[
                        'consultant_group_id' => $talvence->id,
                        'direction_group_id' => $orvella->id,
                    ]]],
                ],
            ])
            ->assertRedirect(route('professor.restitutions.edit', $project));

        $broken->refresh();
        $this->assertNull($broken->retired_at);
        $this->assertSame(1, $broken->round);
        $this->assertSame($broken->id, $brokenGrid->refresh()->restitution_pair_id);
        $this->assertSame(2, $brokenGrid->scores()->firstOrFail()->score);

        $this->actingAs($alverneMember)
            ->get(route('student.evaluations.show', $brokenGrid))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('evaluation.round', 1));

        $csv = $this->actingAs($professor)
            ->get(route('professor.grades.export', $project))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('Alex', $csv);
        $this->assertStringContainsString('Manche 1 · Orvella 1', $csv);
    }

    public function test_from_round_two_a_team_that_already_presented_cannot_present_again_unless_authorized(): void
    {
        [$professor, $project, , , $talvence, $orvella, $talvenceAgain, $alverne] = $this->scene();
        $blocked = 'À partir de la 2e manche, une équipe qui a déjà présenté n\'est plus disponible comme équipe consultante, sauf autorisation.';

        $this->actingAs($professor)
            ->get(route('professor.restitutions.edit', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('allow_repeat_presenters', false));

        $repeat = [
            'rounds' => [
                ['pairs' => [[
                    'consultant_group_id' => $talvence->id,
                    'direction_group_id' => $orvella->id,
                ]]],
                ['pairs' => [[
                    'consultant_group_id' => $talvence->id,
                    'direction_group_id' => $alverne->id,
                ]]],
            ],
            'allow_repeat_presenters' => false,
            'consultant_criteria' => [['id' => null, 'label' => 'Diagnostic']],
            'direction_criteria' => [['id' => null, 'label' => 'Rôle']],
        ];

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), $repeat)
            ->assertSessionHasErrors(['rounds' => $blocked]);
        $this->assertDatabaseMissing('restitution_plans', ['project_id' => $project->id]);

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), $this->payload($talvence, $orvella, [[
                'pairs' => [[
                    'consultant_group_id' => $orvella->id,
                    'direction_group_id' => $alverne->id,
                ]],
            ]]))
            ->assertRedirect(route('professor.restitutions.edit', $project));

        $this->actingAs($professor)
            ->get(route('professor.restitutions.edit', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('allow_repeat_presenters', false));

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), [
                'rounds' => [
                    ['pairs' => [[
                        'consultant_group_id' => $talvence->id,
                        'direction_group_id' => $orvella->id,
                    ]]],
                    ['pairs' => [[
                        'consultant_group_id' => $alverne->id,
                        'direction_group_id' => $talvence->id,
                    ]]],
                ],
                'consultant_criteria' => [['id' => null, 'label' => 'Diagnostic']],
                'direction_criteria' => [['id' => null, 'label' => 'Rôle']],
            ])
            ->assertRedirect(route('professor.restitutions.edit', $project));

        $plan = RestitutionPlan::query()->where('project_id', $project->id)->firstOrFail();
        $kept = $this->pairRows($plan);

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), [
                'rounds' => [
                    ['pairs' => [[
                        'consultant_group_id' => $talvence->id,
                        'direction_group_id' => $orvella->id,
                    ]]],
                    ['pairs' => [[
                        'consultant_group_id' => $alverne->id,
                        'direction_group_id' => $talvenceAgain->id,
                    ]]],
                    ['pairs' => [[
                        'consultant_group_id' => $alverne->id,
                        'direction_group_id' => $orvella->id,
                    ]]],
                ],
                'consultant_criteria' => [['id' => null, 'label' => 'Diagnostic']],
                'direction_criteria' => [['id' => null, 'label' => 'Rôle']],
            ])
            ->assertSessionHasErrors(['rounds' => $blocked]);

        $plan->refresh();
        $this->assertSame(RestitutionStatus::Draft, $plan->status);
        $this->assertSame($kept, $this->pairRows($plan));

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), [
                'rounds' => [
                    ['pairs' => [[
                        'consultant_group_id' => $talvence->id,
                        'direction_group_id' => $orvella->id,
                    ]]],
                    ['pairs' => [[
                        'consultant_group_id' => $alverne->id,
                        'direction_group_id' => $talvence->id,
                    ]]],
                    ['pairs' => [[
                        'consultant_group_id' => $orvella->id,
                        'direction_group_id' => $alverne->id,
                    ]]],
                ],
                'consultant_criteria' => [['id' => null, 'label' => 'Diagnostic']],
                'direction_criteria' => [['id' => null, 'label' => 'Rôle']],
            ])
            ->assertRedirect(route('professor.restitutions.edit', $project));

        $plan->refresh();
        $this->assertSame($orvella->id, $plan->pairs()->where('round', 3)->firstOrFail()->consultant_group_id);

        $repeat['allow_repeat_presenters'] = true;

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), $repeat)
            ->assertRedirect(route('professor.restitutions.edit', $project));

        $plan->refresh();
        $this->assertSame(RestitutionStatus::Draft, $plan->status);
        $this->assertSame(
            [1, 2],
            $plan->pairs()->where('consultant_group_id', $talvence->id)->orderBy('round')->pluck('round')->all(),
        );

        $this->actingAs($professor)
            ->get(route('professor.restitutions.edit', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('allow_repeat_presenters', true));

        $saved = $this->pairRows($plan);
        $repeat['allow_repeat_presenters'] = false;

        $this->actingAs($professor)
            ->post(route('professor.restitutions.launch', $project), $repeat)
            ->assertSessionHasErrors(['rounds' => $blocked]);

        $plan->refresh();
        $this->assertSame(RestitutionStatus::Draft, $plan->status);
        $this->assertNull($plan->launched_at);
        $this->assertSame($saved, $this->pairRows($plan));

        $repeat['allow_repeat_presenters'] = true;

        $this->actingAs($professor)
            ->post(route('professor.restitutions.launch', $project), $repeat)
            ->assertRedirect(route('professor.restitutions.edit', $project));

        $plan->refresh();
        $this->assertSame(RestitutionStatus::Launched, $plan->status);
        $this->assertNotNull($plan->launched_at);
        $this->assertSame(
            [1, 2],
            $plan->livePairs()->where('consultant_group_id', $talvence->id)->orderBy('round')->pluck('round')->all(),
        );
    }

    public function test_after_launch_a_repeat_presenter_still_needs_authorization(): void
    {
        [$professor, $project, , , $talvence, $orvella, , $alverne] = $this->scene();
        $blocked = 'À partir de la 2e manche, une équipe qui a déjà présenté n\'est plus disponible comme équipe consultante, sauf autorisation.';

        $this->actingAs($professor)
            ->post(route('professor.restitutions.launch', $project), $this->payload($talvence, $orvella, [[
                'pairs' => [[
                    'consultant_group_id' => $orvella->id,
                    'direction_group_id' => $alverne->id,
                ]],
            ]]))
            ->assertRedirect(route('professor.restitutions.edit', $project));

        $plan = RestitutionPlan::query()->where('project_id', $project->id)->firstOrFail();
        $launchedAt = $plan->launched_at?->copy();
        $kept = $this->pairRows($plan);
        $criteria = $this->savedCriteria($project);

        $repeat = [
            ...$criteria,
            'allow_repeat_presenters' => false,
            'rounds' => [
                ['pairs' => [[
                    'consultant_group_id' => $talvence->id,
                    'direction_group_id' => $orvella->id,
                ]]],
                ['pairs' => [[
                    'consultant_group_id' => $talvence->id,
                    'direction_group_id' => $alverne->id,
                ]]],
            ],
        ];

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), $repeat)
            ->assertSessionHasErrors(['rounds' => $blocked]);

        $plan->refresh();
        $this->assertSame(RestitutionStatus::Launched, $plan->status);
        $this->assertTrue($plan->launched_at?->eq($launchedAt));
        $this->assertSame($kept, $this->pairRows($plan));

        $repeat['allow_repeat_presenters'] = true;

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), $repeat)
            ->assertRedirect(route('professor.restitutions.edit', $project));

        $plan->refresh();
        $this->assertSame(RestitutionStatus::Launched, $plan->status);
        $this->assertTrue($plan->launched_at?->eq($launchedAt));
        $this->assertSame(
            [1, 2],
            $plan->livePairs()->where('consultant_group_id', $talvence->id)->orderBy('round')->pluck('round')->all(),
        );

        $this->actingAs($professor)
            ->get(route('professor.restitutions.edit', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('allow_repeat_presenters', true)
                ->where('project.launched', true)
            );

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), [
                ...$criteria,
                'allow_repeat_presenters' => false,
                'rounds' => [
                    ['pairs' => [[
                        'consultant_group_id' => $talvence->id,
                        'direction_group_id' => $orvella->id,
                    ]]],
                    ['pairs' => [[
                        'consultant_group_id' => $alverne->id,
                        'direction_group_id' => $talvence->id,
                    ]]],
                ],
            ])
            ->assertRedirect(route('professor.restitutions.edit', $project));

        $this->actingAs($professor)
            ->get(route('professor.restitutions.edit', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('allow_repeat_presenters', false));
    }

    public function test_restitution_pairing_strings_exist_in_every_locale(): void
    {
        foreach (['en', 'it', 'es'] as $locale) {
            $translations = json_decode((string) file_get_contents(lang_path($locale.'.json')), true);

            $this->assertIsArray($translations);
            foreach ([
                'Restitution lancée le :date. Les étudiants voient leur rôle. Vous pouvez modifier quelle équipe consultante est appariée avec quelle équipe direction. Les grilles A et B restent figées. La grille intra-groupe reste modifiable.',
                'Une paire qui reste ensemble conserve ses notes, même si elle change de manche. Si vous séparez les deux équipes, cette paire sort de la restitution en cours : les notes déjà saisies restent en historique et ne s\'affichent plus.',
                'Le lancement montre à chaque équipe son rôle. La direction peut alors télécharger le sujet des consultants. Ensuite, les étudiants continuent de voir la restitution. Vous pourrez encore modifier l\'appariement. Les grilles A et B resteront figées.',
                'Appariement mis à jour. Les étudiants voient la nouvelle répartition.',
                'Les grilles A et B restent figées après le lancement.',
                'Gardez au moins une paire : les étudiants voient déjà la restitution.',
                'Cette paire ne fait plus partie de la restitution.',
                'Autoriser une équipe ayant déjà présenté à présenter une deuxième fois',
                'À partir de la 2e manche, une équipe déjà consultante n\'est plus proposée pour présenter. Une équipe qui n\'a joué que la direction peut encore être choisie.',
                'Déjà présentée',
                'Cette équipe a déjà présenté. Cochez l\'autorisation pour la sélectionner à nouveau, ou choisissez une autre équipe.',
                'À partir de la 2e manche, une équipe qui a déjà présenté n\'est plus disponible comme équipe consultante, sauf autorisation.',
            ] as $key) {
                $this->assertArrayHasKey($key, $translations, $locale);
                $this->assertNotSame('', $translations[$key], $locale);
            }

            $this->assertArrayNotHasKey('Il faut au moins deux équipes portant des sujets différents.', $translations, $locale);
            $this->assertArrayNotHasKey(
                'L\'équipe direction doit avoir travaillé sur un autre sujet que l\'équipe consultante.',
                $translations,
                $locale,
            );
        }
    }

    public function test_professor_can_pair_teams_that_received_the_same_subject_before_and_after_launch(): void
    {
        [$professor, $project, $consultant, , $talvence, $orvella, $talvenceAgain] = $this->scene();
        $sameCase = $talvenceAgain->members()->first();

        $this->assertSame($talvence->subject_file_path, $talvenceAgain->subject_file_path);
        $this->assertNotSame($talvence->id, $talvenceAgain->id);

        $orvella->update(['subject_file_path' => null]);

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), $this->payload($talvence, $orvella))
            ->assertSessionHasErrors([
                'rounds' => 'Chaque équipe de la restitution doit avoir un sujet.',
            ]);

        $orvella->update(['subject_file_path' => 'subjects/orvella.pdf']);

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), $this->payload($talvence, $talvence))
            ->assertSessionHasErrors([
                'rounds' => 'L\'équipe consultante et l\'équipe direction sont deux équipes différentes.',
            ]);

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), [
                'rounds' => [[
                    'pairs' => [
                        [
                            'consultant_group_id' => $talvence->id,
                            'direction_group_id' => $talvenceAgain->id,
                        ],
                        [
                            'consultant_group_id' => $talvence->id,
                            'direction_group_id' => $orvella->id,
                        ],
                    ],
                ]],
                'consultant_criteria' => [['id' => null, 'label' => 'Diagnostic']],
                'direction_criteria' => [['id' => null, 'label' => 'Rôle']],
            ])
            ->assertSessionHasErrors([
                'rounds' => 'Une équipe ne peut apparaître qu\'une fois dans une manche.',
            ]);

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), $this->payload($talvence, $talvenceAgain))
            ->assertRedirect(route('professor.restitutions.edit', $project))
            ->assertSessionHas('success', 'Appariement enregistré. Les étudiants ne le voient pas encore.');

        $plan = RestitutionPlan::query()->where('project_id', $project->id)->firstOrFail();
        $this->assertSame(RestitutionStatus::Draft, $plan->status);
        $draft = $plan->pairs()->firstOrFail();
        $this->assertSame($talvence->id, $draft->consultant_group_id);
        $this->assertSame($talvenceAgain->id, $draft->direction_group_id);

        $this->actingAs($sameCase)
            ->get(route('student.restitutions.subject', $draft))
            ->assertForbidden();

        $this->actingAs($professor)
            ->post(route('professor.restitutions.launch', $project), $this->payload($talvence, $orvella))
            ->assertRedirect(route('professor.restitutions.edit', $project));

        $criteria = $this->savedCriteria($project);

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), [
                ...$criteria,
                'rounds' => [[
                    'pairs' => [[
                        'consultant_group_id' => $talvence->id,
                        'direction_group_id' => $talvenceAgain->id,
                    ]],
                ]],
            ])
            ->assertRedirect(route('professor.restitutions.edit', $project))
            ->assertSessionHas('success', 'Appariement mis à jour. Les étudiants voient la nouvelle répartition.');

        $plan->refresh();
        $this->assertSame(RestitutionStatus::Launched, $plan->status);
        $pair = $plan->livePairs()->firstOrFail();
        $this->assertSame($talvence->id, $pair->consultant_group_id);
        $this->assertSame($talvenceAgain->id, $pair->direction_group_id);

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), [
                ...$criteria,
                'rounds' => [[
                    'pairs' => [
                        [
                            'consultant_group_id' => $talvence->id,
                            'direction_group_id' => $talvenceAgain->id,
                        ],
                        [
                            'consultant_group_id' => $talvence->id,
                            'direction_group_id' => $orvella->id,
                        ],
                    ],
                ]],
            ])
            ->assertSessionHasErrors([
                'rounds' => 'Une équipe ne peut apparaître qu\'une fois dans une manche.',
            ]);

        $gridA = PeerEvaluation::query()
            ->where('reviewer_id', $sameCase->id)
            ->where('type', EvaluationType::Consultant)
            ->where('restitution_pair_id', $pair->id)
            ->firstOrFail();
        $diagnostic = $gridA->project->rubricFor(EvaluationType::Consultant)->criteria()->firstOrFail();
        $this->actingAs($sameCase)
            ->put(route('student.evaluations.update', $gridA), [
                'scores' => [$gridA->id => [$diagnostic->id => 4]],
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $gridB = PeerEvaluation::query()
            ->where('reviewer_id', $consultant->id)
            ->where('type', EvaluationType::Direction)
            ->where('restitution_pair_id', $pair->id)
            ->firstOrFail();
        $role = $gridB->project->rubricFor(EvaluationType::Direction)->criteria()->firstOrFail();
        $this->actingAs($consultant)
            ->put(route('student.evaluations.update', $gridB), [
                'scores' => [$gridB->id => [$role->id => 3]],
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $this->actingAs($sameCase)
            ->get(route('student.restitutions.subject', $pair))
            ->assertOk()
            ->assertDownload('Talvence.pdf');

        $this->actingAs($professor)
            ->get(route('professor.restitutions.edit', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Professor/Restitutions/Edit')
                ->where('groups', function ($groups) {
                    $groups = collect($groups);

                    return $groups->every(fn ($group) => ! array_key_exists('subject_key', $group))
                        && $groups->firstWhere('name', 'Talvence 1')['subject_available'] === true
                        && $groups->firstWhere('name', 'Talvence 2')['subject_available'] === true;
                }));

        $csv = $this->actingAs($professor)
            ->get(route('professor.grades.export', $project))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('Sam', $csv);
        $this->assertStringContainsString('Camille', $csv);
        $this->assertStringContainsString('Manche 1 · Talvence 1', $csv);
        $this->assertStringContainsString('Manche 1 · Talvence 2', $csv);

        $this->actingAs($professor)
            ->put(route('professor.restitutions.update', $project), [
                ...$criteria,
                'consultant_criteria' => [['id' => $diagnostic->id, 'label' => 'Autre diagnostic']],
                'rounds' => [[
                    'pairs' => [[
                        'consultant_group_id' => $talvence->id,
                        'direction_group_id' => $talvenceAgain->id,
                    ]],
                ]],
            ])
            ->assertSessionHasErrors('consultant_criteria');
        $this->assertSame('Diagnostic', $diagnostic->refresh()->label);
        $this->assertSame(4, $gridA->scores()->firstOrFail()->score);
        $this->assertSame(3, $gridB->scores()->firstOrFail()->score);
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
     * @return list<array{id: int, round: int, active_round: int|null, consultant_group_id: int, direction_group_id: int, retired: bool}>
     */
    private function pairRows(RestitutionPlan $plan): array
    {
        return $plan->pairs()->get()->map(fn ($pair) => [
            'id' => $pair->id,
            'round' => $pair->round,
            'active_round' => $pair->active_round,
            'consultant_group_id' => $pair->consultant_group_id,
            'direction_group_id' => $pair->direction_group_id,
            'retired' => $pair->retired_at !== null,
        ])->all();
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
     * @return array{consultant_criteria: list<array{id: int, label: string}>, direction_criteria: list<array{id: int, label: string}>}
     */
    private function savedCriteria(Project $project): array
    {
        $project->unsetRelation('rubrics');
        $project->load('rubrics.criteria');

        $map = function (RubricKind $kind) use ($project): array {
            $rubric = $project->rubrics->first(fn (Rubric $item) => $item->kind === $kind);

            return $rubric->criteria
                ->map(fn (RubricCriterion $criterion) => [
                    'id' => $criterion->id,
                    'label' => $criterion->label,
                ])
                ->values()
                ->all();
        };

        return [
            'consultant_criteria' => $map(RubricKind::Consultant),
            'direction_criteria' => $map(RubricKind::Direction),
        ];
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
