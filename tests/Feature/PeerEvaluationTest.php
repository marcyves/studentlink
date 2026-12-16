<?php

namespace Tests\Feature;

use App\Enums\EvaluationType;
use App\Enums\InterfaceLocale;
use App\Enums\PeerEvaluationStatus;
use App\Enums\SubjectMode;
use App\Models\Course;
use App\Models\Group;
use App\Models\PeerEvaluation;
use App\Models\Project;
use App\Models\Rubric;
use App\Models\RubricCriterion;
use App\Models\User;
use App\Services\PeerEvaluationSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PeerEvaluationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_student_can_submit_inter_group_evaluation(): void
    {
        $professor = User::factory()->professor()->create();
        $student = User::factory()->create(['email' => 'reviewer@test.com']);
        $otherStudent = User::factory()->create();

        $course = Course::create([
            'professor_id' => $professor->id,
            'title' => 'Cours',
            'code' => 'C-1',
            'join_code' => 'JOIN1',
        ]);
        $course->students()->attach([$student->id, $otherStudent->id]);

        $project = Project::create([
            'course_id' => $course->id,
            'title' => 'Projet',
        ]);

        $rubric = Rubric::create(['project_id' => $project->id, 'name' => 'Grille']);
        $criterion = $rubric->criteria()->create([
            'label' => 'Qualité',
            'weight' => 100,
            'max_score' => 5,
            'sort_order' => 0,
        ]);

        $groupA = Group::create([
            'project_id' => $project->id,
            'created_by' => $student->id,
            'name' => 'Groupe A',
            'invite_code' => 'GRPA',
        ]);
        $groupA->members()->attach($student->id, ['is_leader' => true]);

        $groupB = Group::create([
            'project_id' => $project->id,
            'created_by' => $otherStudent->id,
            'name' => 'Groupe B',
            'invite_code' => 'GRPB',
        ]);
        $groupB->members()->attach($otherStudent->id, ['is_leader' => true]);

        app(PeerEvaluationSyncService::class)->syncForProject($project);

        $evaluation = PeerEvaluation::query()
            ->where('reviewer_id', $student->id)
            ->where('type', EvaluationType::Inter)
            ->where('reviewee_group_id', $groupB->id)
            ->firstOrFail();

        $this->actingAs($student)
            ->put(route('student.evaluations.update', $evaluation), [
                'scores' => [
                    $evaluation->id => [$criterion->id => 2],
                ],
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $evaluation->refresh();
        $this->assertSame(PeerEvaluationStatus::Completed, $evaluation->status);
        $this->assertDatabaseHas('peer_evaluation_scores', [
            'peer_evaluation_id' => $evaluation->id,
            'rubric_criterion_id' => $criterion->id,
            'score' => 2,
        ]);
    }

    public function test_over_budget_intra_save_is_rejected(): void
    {
        [$reviewer, $criterion, $evaluations] = $this->intraSet(teammates: 4, maxScore: 10);

        $this->actingAs($reviewer)
            ->from(route('student.evaluations.show', $evaluations->first()))
            ->put(route('student.evaluations.update', $evaluations->first()), [
                'scores' => $this->allocation($evaluations, $criterion->id, [10, 10, 10, 10]),
            ])
            ->assertSessionHasErrors([
                'scores' => 'Le total des points dépasse le budget de 20 pour « Qualité ».',
            ]);

        foreach ($evaluations as $evaluation) {
            $this->assertSame(PeerEvaluationStatus::Pending, $evaluation->fresh()->status);
            $this->assertDatabaseMissing('peer_evaluation_scores', [
                'peer_evaluation_id' => $evaluation->id,
            ]);
        }
    }

    public function test_over_budget_inter_save_is_rejected(): void
    {
        [$reviewer, $criterion, $evaluations] = $this->interSet(otherGroups: 4, maxScore: 10);

        $this->actingAs($reviewer)
            ->from(route('student.evaluations.show', $evaluations->first()))
            ->put(route('student.evaluations.update', $evaluations->first()), [
                'scores' => $this->allocation($evaluations, $criterion->id, [10, 10, 10, 10]),
            ])
            ->assertSessionHasErrors([
                'scores' => 'Le total des points dépasse le budget de 20 pour « Qualité ».',
            ]);

        foreach ($evaluations as $evaluation) {
            $this->assertSame(PeerEvaluationStatus::Pending, $evaluation->fresh()->status);
            $this->assertDatabaseMissing('peer_evaluation_scores', [
                'peer_evaluation_id' => $evaluation->id,
            ]);
        }
    }

    public function test_distribution_inside_the_pool_is_stored(): void
    {
        [$reviewer, $criterion, $evaluations] = $this->intraSet(teammates: 4, maxScore: 10);

        $this->actingAs($reviewer)
            ->get(route('student.evaluations.show', $evaluations->first()))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Student/Evaluations/Show')
                ->where('evaluation.criteria.0.score', 0)
                ->where('evaluation.criteria.0.pool', 20)
                ->where('evaluation.criteria.0.max_score', 10)
                ->has('evaluation.targets', 4));

        $this->actingAs($reviewer)
            ->get(route('student.evaluations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('pending', 1)
                ->where('pending.0.type', 'intra')
                ->where('pending.0.target_count', 4)
                ->where('stats.pending', 1));

        $scores = [10, 6, 4, 0];

        $this->actingAs($reviewer)
            ->put(route('student.evaluations.update', $evaluations->first()), [
                'scores' => $this->allocation($evaluations, $criterion->id, $scores),
            ])
            ->assertRedirect(route('student.evaluations.index'));

        foreach ($evaluations->values() as $index => $evaluation) {
            $this->assertSame(PeerEvaluationStatus::Completed, $evaluation->fresh()->status);
            $this->assertDatabaseHas('peer_evaluation_scores', [
                'peer_evaluation_id' => $evaluation->id,
                'rubric_criterion_id' => $criterion->id,
                'score' => $scores[$index],
            ]);
        }

        $this->actingAs($reviewer)
            ->from(route('student.evaluations.show', $evaluations->first()))
            ->put(route('student.evaluations.update', $evaluations->first()), [
                'scores' => $this->allocation($evaluations, $criterion->id, [10, 10, 10, 10]),
            ])
            ->assertSessionHas('success', 'Cette évaluation est déjà enregistrée.');

        $this->assertDatabaseHas('peer_evaluation_scores', [
            'peer_evaluation_id' => $evaluations->last()->id,
            'score' => 0,
        ]);
    }

    public function test_student_cannot_rate_themselves(): void
    {
        [$reviewer, $criterion] = $this->intraSet(teammates: 2, maxScore: 10);

        $this->assertDatabaseMissing('peer_evaluations', [
            'reviewer_id' => $reviewer->id,
            'type' => EvaluationType::Intra->value,
            'reviewee_user_id' => $reviewer->id,
        ]);

        $evaluation = PeerEvaluation::create([
            'project_id' => $criterion->rubric->project_id,
            'reviewer_id' => $reviewer->id,
            'type' => EvaluationType::Intra,
            'reviewee_user_id' => $reviewer->id,
            'status' => PeerEvaluationStatus::Pending,
        ]);

        $this->actingAs($reviewer)
            ->get(route('student.evaluations.show', $evaluation))
            ->assertForbidden();

        $this->actingAs($reviewer)
            ->put(route('student.evaluations.update', $evaluation), [
                'scores' => [
                    $evaluation->id => [$criterion->id => 5],
                ],
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('peer_evaluation_scores', [
            'peer_evaluation_id' => $evaluation->id,
        ]);
    }

    public function test_student_cannot_rate_their_own_group(): void
    {
        [$reviewer, $criterion, $evaluations, $ownGroup] = $this->interSet(
            otherGroups: 1,
            maxScore: 10,
        );

        $evaluation = PeerEvaluation::create([
            'project_id' => $criterion->rubric->project_id,
            'reviewer_id' => $reviewer->id,
            'type' => EvaluationType::Inter,
            'reviewee_group_id' => $ownGroup->id,
            'status' => PeerEvaluationStatus::Pending,
        ]);

        $this->actingAs($reviewer)
            ->put(route('student.evaluations.update', $evaluation), [
                'scores' => [
                    $evaluation->id => [$criterion->id => 5],
                ],
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('peer_evaluation_scores', [
            'peer_evaluation_id' => $evaluation->id,
        ]);
        $this->assertCount(1, $evaluations);
    }

    public function test_student_cannot_submit_someone_elses_evaluation(): void
    {
        $student = User::factory()->create();
        $other = User::factory()->create();

        $evaluation = PeerEvaluation::create([
            'project_id' => Project::create([
                'course_id' => Course::create([
                    'professor_id' => User::factory()->professor()->create()->id,
                    'title' => 'C',
                    'code' => 'X',
                    'join_code' => 'J',
                ])->id,
                'title' => 'P',
            ])->id,
            'reviewer_id' => $other->id,
            'type' => EvaluationType::Intra,
            'reviewee_user_id' => $student->id,
            'status' => PeerEvaluationStatus::Pending,
        ]);

        $this->actingAs($student)
            ->put(route('student.evaluations.update', $evaluation), ['scores' => []])
            ->assertForbidden();
    }

    public function test_same_subject_groups_are_hidden_from_inter_evaluation(): void
    {
        [$alice, $criterion, $groups] = $this->multiSubjectClass();
        $project = $criterion->rubric->project;

        app(PeerEvaluationSyncService::class)->syncForProject($project);

        foreach (['Talvence 2', 'Talvence 3'] as $hidden) {
            $this->assertDatabaseMissing('peer_evaluations', [
                'reviewer_id' => $alice->id,
                'type' => EvaluationType::Inter->value,
                'reviewee_group_id' => $groups[$hidden]->id,
            ]);
        }

        foreach (['Mutuelle 1', 'Logistique'] as $visible) {
            $this->assertDatabaseHas('peer_evaluations', [
                'reviewer_id' => $alice->id,
                'type' => EvaluationType::Inter->value,
                'reviewee_group_id' => $groups[$visible]->id,
            ]);
        }

        $this->assertDatabaseMissing('peer_evaluations', [
            'reviewer_id' => $groups['Talvence 2']->members()->first()->id,
            'type' => EvaluationType::Inter->value,
            'reviewee_group_id' => $groups['Talvence 1']->id,
        ]);
        $this->assertDatabaseHas('peer_evaluations', [
            'reviewer_id' => $alice->id,
            'type' => EvaluationType::Intra->value,
            'reviewee_user_id' => $groups['Talvence 1']->members()->where('users.name', 'Emma Rossi')->first()->id,
        ]);

        $forbidden = PeerEvaluation::create([
            'project_id' => $project->id,
            'reviewer_id' => $alice->id,
            'type' => EvaluationType::Inter,
            'reviewee_group_id' => $groups['Talvence 2']->id,
            'status' => PeerEvaluationStatus::Pending,
        ]);

        $this->actingAs($alice)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Student/Dashboard')
                ->where('stats.pendingEvaluations', 3));

        $this->actingAs($alice)
            ->get(route('student.evaluations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Student/Evaluations/Index')
                ->where('sameSubjectExclusions', [[
                    'project_id' => $project->id,
                    'project' => 'Sujets multiples',
                    'groups' => ['Talvence 2', 'Talvence 3'],
                ]])
                ->where('pending', function ($pending) {
                    $sets = collect($pending)->keyBy('type');

                    return $sets->count() === 2
                        && $sets['inter']['target_count'] === 2
                        && $sets['inter']['excluded_groups'] === ['Talvence 2', 'Talvence 3']
                        && collect($sets['inter']['targets'])->sort()->values()->all() === ['Logistique', 'Mutuelle 1']
                        && ! in_array('Talvence 2', $sets['inter']['targets'], true)
                        && ! in_array('Talvence 3', $sets['inter']['targets'], true)
                        && $sets['intra']['target_count'] === 1
                        && $sets['intra']['excluded_groups'] === []
                        && $sets['intra']['targets'] === ['Emma Rossi'];
                }));

        $mutuelle = $this->interEvaluation($alice, $groups['Mutuelle 1']);
        $logistique = $this->interEvaluation($alice, $groups['Logistique']);

        $this->actingAs($alice)
            ->get(route('student.evaluations.show', $mutuelle))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Student/Evaluations/Show')
                ->where('evaluation.excluded_groups', ['Talvence 2', 'Talvence 3'])
                ->where('evaluation.criteria.0.pool', 10)
                ->where('evaluation.criteria.0.max_score', 10)
                ->has('evaluation.targets', 2)
                ->where('evaluation.targets.0.label', 'Logistique')
                ->where('evaluation.targets.1.label', 'Mutuelle 1'));

        $intra = PeerEvaluation::query()
            ->where('reviewer_id', $alice->id)
            ->where('type', EvaluationType::Intra)
            ->firstOrFail();

        $this->actingAs($alice)
            ->get(route('student.evaluations.show', $intra))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('evaluation.type', 'intra')
                ->where('evaluation.excluded_groups', [])
                ->where('evaluation.criteria.0.pool', 5)
                ->where('evaluation.targets.0.label', 'Emma Rossi'));

        $this->actingAs($alice)
            ->get(route('student.evaluations.show', $forbidden))
            ->assertForbidden()
            ->assertSee('Vous ne pouvez pas évaluer un groupe qui a reçu le même sujet.');

        $this->actingAs($alice)
            ->put(route('student.evaluations.update', $forbidden), [
                'scores' => [
                    $forbidden->id => [$criterion->id => 5],
                ],
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('peer_evaluation_scores', [
            'peer_evaluation_id' => $forbidden->id,
        ]);

        $this->actingAs($alice)
            ->from(route('student.evaluations.show', $mutuelle))
            ->put(route('student.evaluations.update', $mutuelle), [
                'scores' => [
                    $mutuelle->id => [$criterion->id => 4],
                    $logistique->id => [$criterion->id => 4],
                    $forbidden->id => [$criterion->id => 4],
                ],
            ])
            ->assertSessionHasErrors('scores');

        $this->actingAs($alice)
            ->from(route('student.evaluations.show', $mutuelle))
            ->put(route('student.evaluations.update', $mutuelle), [
                'scores' => [
                    $mutuelle->id => [$criterion->id => 10],
                    $logistique->id => [$criterion->id => 10],
                ],
            ])
            ->assertSessionHasErrors([
                'scores' => 'Le total des points dépasse le budget de 10 pour « Qualité ».',
            ]);

        $this->actingAs($alice)
            ->put(route('student.evaluations.update', $mutuelle), [
                'scores' => [
                    $mutuelle->id => [$criterion->id => 6],
                    $logistique->id => [$criterion->id => 4],
                ],
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $this->assertSame(PeerEvaluationStatus::Completed, $mutuelle->fresh()->status);
        $this->assertSame(PeerEvaluationStatus::Completed, $logistique->fresh()->status);
        $this->assertSame(PeerEvaluationStatus::Pending, $forbidden->fresh()->status);
        $this->assertDatabaseMissing('peer_evaluation_scores', [
            'peer_evaluation_id' => $forbidden->id,
        ]);
        $this->assertDatabaseHas('peer_evaluation_scores', [
            'peer_evaluation_id' => $mutuelle->id,
            'score' => 6,
        ]);
    }

    public function test_index_names_same_subject_groups_when_none_remain_to_assess(): void
    {
        [$course, $project] = $this->courseAndProject(SubjectMode::PerGroup);
        $project->update(['title' => 'Un seul sujet partagé', 'groups_per_subject' => 2]);
        $alice = User::factory()->create(['name' => 'Alice']);
        $bob = User::factory()->create(['name' => 'Bob']);
        $course->students()->attach([$alice->id, $bob->id]);

        $this->subjectGroup($project, $alice, 'Talvence 1', 'subjects/shared/talvence.pdf');
        $this->subjectGroup($project, $bob, 'Talvence 2', 'subjects/shared/talvence.pdf');

        app(PeerEvaluationSyncService::class)->syncForProject($project);

        $this->assertDatabaseMissing('peer_evaluations', [
            'reviewer_id' => $alice->id,
            'type' => EvaluationType::Inter->value,
        ]);

        $this->actingAs($alice)
            ->get(route('student.evaluations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('pending', [])
                ->where('sameSubjectExclusions.0.project', 'Un seul sujet partagé')
                ->where('sameSubjectExclusions.0.groups', ['Talvence 2']));
    }

    public function test_distinct_subject_files_stay_open_for_evaluation(): void
    {
        [$course, $project] = $this->courseAndProject(SubjectMode::PerGroup);
        $project->update(['groups_per_subject' => 1]);
        $alice = User::factory()->create(['name' => 'Alice']);
        $bob = User::factory()->create(['name' => 'Bob']);
        $claire = User::factory()->create(['name' => 'Claire']);
        $course->students()->attach([$alice->id, $bob->id, $claire->id]);

        $own = $this->subjectGroup($project, $alice, 'Talvence', 'subjects/distinct/talvence.pdf', 'talvence.pdf');
        $this->subjectGroup($project, $bob, 'Mutuelle', 'subjects/distinct/mutuelle.pdf', 'mutuelle.pdf');
        $this->subjectGroup($project, $claire, 'Logistique', 'subjects/distinct/logistique.pdf', 'talvence.pdf');

        app(PeerEvaluationSyncService::class)->syncForProject($project);

        $this->actingAs($alice)
            ->get(route('student.evaluations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('sameSubjectExclusions', [])
                ->where('pending', function ($pending) {
                    $inter = collect($pending)->firstWhere('type', 'inter');

                    return $inter['target_count'] === 2
                        && $inter['excluded_groups'] === []
                        && collect($inter['targets'])->sort()->values()->all() === ['Logistique', 'Mutuelle'];
                }));

        $this->assertNotSame(
            $own->subject_file_path,
            Group::query()->where('name', 'Logistique')->value('subject_file_path'),
        );
    }

    public function test_single_subject_project_still_assigns_every_other_group(): void
    {
        [$course, $project] = $this->courseAndProject(SubjectMode::Shared);
        $project->update([
            'subject_file_path' => 'subjects/projects/brief.pdf',
            'subject_original_name' => 'brief.pdf',
            'groups_per_subject' => null,
        ]);
        $alice = User::factory()->create(['name' => 'Alice']);
        $bob = User::factory()->create(['name' => 'Bob']);
        $claire = User::factory()->create(['name' => 'Claire']);
        $course->students()->attach([$alice->id, $bob->id, $claire->id]);

        foreach (['Alpha', 'Beta', 'Gamma'] as $name) {
            $student = match ($name) {
                'Alpha' => $alice,
                'Beta' => $bob,
                default => $claire,
            };
            $this->subjectGroup($project, $student, $name, 'subjects/projects/brief.pdf', 'brief.pdf');
        }

        app(PeerEvaluationSyncService::class)->syncForProject($project);

        $this->assertSame(2, PeerEvaluation::query()
            ->where('reviewer_id', $alice->id)
            ->where('type', EvaluationType::Inter)
            ->count());

        $this->actingAs($alice)
            ->get(route('student.evaluations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('sameSubjectExclusions', [])
                ->where('pending.0.target_count', 2)
                ->where('pending.0.excluded_groups', []));
    }

    public function test_same_subject_refusal_is_translated(): void
    {
        [$course, $project] = $this->courseAndProject(SubjectMode::PerGroup);
        $professor = $course->professor;
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $course->students()->attach([$alice->id, $bob->id]);
        $this->subjectGroup($project, $alice, 'Talvence 1', 'subjects/locale/talvence.pdf');
        $hidden = $this->subjectGroup($project, $bob, 'Talvence 2', 'subjects/locale/talvence.pdf');

        $forbidden = PeerEvaluation::create([
            'project_id' => $project->id,
            'reviewer_id' => $alice->id,
            'type' => EvaluationType::Inter,
            'reviewee_group_id' => $hidden->id,
            'status' => PeerEvaluationStatus::Pending,
        ]);

        $messages = [
            InterfaceLocale::English->value => 'You cannot assess a group that received the same subject.',
            InterfaceLocale::Italian->value => 'Non puoi valutare un gruppo che ha ricevuto lo stesso tema.',
            InterfaceLocale::Spanish->value => 'No puedes evaluar a un grupo que recibió el mismo tema.',
        ];

        foreach ($messages as $locale => $message) {
            $professor->update(['locale' => $locale]);

            $this->actingAs($alice)
                ->get(route('student.evaluations.show', $forbidden))
                ->assertForbidden()
                ->assertSee($message);
        }

        $professor->update(['locale' => InterfaceLocale::English]);

        $response = $this->actingAs($alice)
            ->get(route('student.evaluations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('locale', 'en')
                ->where('sameSubjectExclusions.0.groups', ['Talvence 2']));

        $translations = $response->viewData('page')['props']['translations'];
        $notice = 'Sur « :project », vous n\'évaluez pas les groupes qui ont reçu le même sujet : :groups.';
        $this->assertSame(
            'On “:project”, you do not assess groups that received the same subject: :groups.',
            $translations[$notice],
        );

        foreach (['en', 'it', 'es'] as $locale) {
            $translations = json_decode((string) file_get_contents(lang_path($locale.'.json')), true);
            $this->assertArrayHasKey('Vous ne pouvez pas évaluer un groupe qui a reçu le même sujet.', $translations);
            $this->assertArrayHasKey(
                'Sur « :project », vous n\'évaluez pas les groupes qui ont reçu le même sujet : :groups.',
                $translations,
            );
        }
    }

    public function test_same_subject_scores_are_left_out_of_the_grade_export(): void
    {
        [$alice, $criterion, $groups] = $this->multiSubjectClass();
        $project = $criterion->rubric->project;
        $professor = $project->course->professor;

        $this->completeInter($alice, $groups['Talvence 2'], $criterion, 8);
        $this->completeInter($alice, $groups['Mutuelle 1'], $criterion, 4);

        $csv = $this->actingAs($professor)
            ->get(route('professor.grades.export', $project))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('"Mutuelle 1";40,00;1', $csv);
        $this->assertStringNotContainsString('Talvence 2', $csv);
        $this->assertStringNotContainsString('Talvence 3', $csv);
    }

    public function test_professor_points_replace_the_formula_on_every_criterion(): void
    {
        [$reviewer, $criterion, $evaluations] = $this->intraSet(teammates: 4, maxScore: 10);
        $criterion->rubric->update(['points_to_distribute' => 9]);
        $criterion->rubric->criteria()->create([
            'label' => 'Collaboration',
            'weight' => 1,
            'max_score' => 4,
            'sort_order' => 1,
        ]);

        $this->actingAs($reviewer)
            ->get(route('student.evaluations.show', $evaluations->first()))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('evaluation.mode', 'pool')
                ->where('evaluation.criteria.0.pool', 9)
                ->where('evaluation.criteria.0.max_score', 10)
                ->where('evaluation.criteria.1.pool', 9)
                ->where('evaluation.criteria.1.max_score', 4));

        [$interReviewer, $interCriterion, $interEvaluations] = $this->interSet(otherGroups: 4, maxScore: 10);
        $interCriterion->rubric->update(['points_to_distribute' => 9]);

        $this->actingAs($interReviewer)
            ->get(route('student.evaluations.show', $interEvaluations->first()))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('evaluation.type', 'inter')
                ->where('evaluation.criteria.0.pool', 9)
                ->where('evaluation.criteria.0.max_score', 10));
    }

    public function test_professor_budget_rejects_a_total_above_the_chosen_number(): void
    {
        [$reviewer, $criterion, $evaluations] = $this->intraSet(teammates: 4, maxScore: 10);
        $criterion->rubric->update(['points_to_distribute' => 7]);

        $this->actingAs($reviewer)
            ->from(route('student.evaluations.show', $evaluations->first()))
            ->put(route('student.evaluations.update', $evaluations->first()), [
                'scores' => $this->allocation($evaluations, $criterion->id, [2, 2, 2, 2]),
            ])
            ->assertSessionHasErrors([
                'scores' => 'Le total des points dépasse le budget de 7 pour « Qualité ».',
            ]);

        foreach ($evaluations as $evaluation) {
            $this->assertSame(PeerEvaluationStatus::Pending, $evaluation->fresh()->status);
        }

        $this->actingAs($reviewer)
            ->put(route('student.evaluations.update', $evaluations->first()), [
                'scores' => $this->allocation($evaluations, $criterion->id, [3, 2, 2, 0]),
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $this->assertDatabaseHas('peer_evaluation_scores', [
            'peer_evaluation_id' => $evaluations->first()->id,
            'rubric_criterion_id' => $criterion->id,
            'score' => 3,
        ]);
        $this->assertDatabaseHas('peer_evaluation_scores', [
            'peer_evaluation_id' => $evaluations->last()->id,
            'rubric_criterion_id' => $criterion->id,
            'score' => 0,
        ]);
    }

    public function test_clearing_professor_points_restores_the_formula(): void
    {
        [$reviewer, $criterion, $evaluations] = $this->intraSet(teammates: 4, maxScore: 10);
        $criterion->rubric->update(['points_to_distribute' => 7]);

        $this->actingAs($reviewer)
            ->get(route('student.evaluations.show', $evaluations->first()))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('evaluation.criteria.0.pool', 7));

        $criterion->rubric->update(['points_to_distribute' => null]);

        $this->actingAs($reviewer)
            ->get(route('student.evaluations.show', $evaluations->first()))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('evaluation.criteria.0.pool', 20));
    }

    /**
     * @return array{0: User, 1: RubricCriterion, 2: array<string, Group>}
     */
    private function multiSubjectClass(): array
    {
        [$course, $project] = $this->courseAndProject(SubjectMode::PerGroup);
        $project->update(['title' => 'Sujets multiples', 'groups_per_subject' => 3]);

        $alice = User::factory()->create(['name' => 'Alice Martin']);
        $emma = User::factory()->create(['name' => 'Emma Rossi']);
        $bob = User::factory()->create(['name' => 'Bob Martin']);
        $chloe = User::factory()->create(['name' => 'Chloe Bernard']);
        $claire = User::factory()->create(['name' => 'Claire Leroy']);
        $david = User::factory()->create(['name' => 'David Chen']);
        $course->students()->attach([$alice->id, $emma->id, $bob->id, $chloe->id, $claire->id, $david->id]);

        $criterion = $this->criterion($project, 10);
        $groups = [
            'Talvence 1' => $this->subjectGroup($project, $alice, 'Talvence 1', 'subjects/multi/talvence.pdf', 'talvence.pdf'),
            'Talvence 2' => $this->subjectGroup($project, $bob, 'Talvence 2', 'subjects/multi/talvence.pdf', 'talvence.pdf'),
            'Talvence 3' => $this->subjectGroup($project, $chloe, 'Talvence 3', 'subjects/multi/talvence.pdf', 'talvence.pdf'),
            'Mutuelle 1' => $this->subjectGroup($project, $claire, 'Mutuelle 1', 'subjects/multi/mutuelle.pdf', 'mutuelle.pdf'),
            'Logistique' => $this->subjectGroup($project, $david, 'Logistique', 'subjects/multi/logistique.pdf', 'talvence.pdf'),
        ];
        $groups['Talvence 1']->members()->attach($emma->id);

        return [$alice, $criterion, $groups];
    }

    private function subjectGroup(Project $project, User $leader, string $name, string $path, string $original = 'sujet.pdf'): Group
    {
        $group = Group::create([
            'project_id' => $project->id,
            'created_by' => $leader->id,
            'name' => $name,
            'subject_file_path' => $path,
            'subject_original_name' => $original,
        ]);
        $group->members()->attach($leader->id, ['is_leader' => true]);

        return $group;
    }

    private function interEvaluation(User $reviewer, Group $group): PeerEvaluation
    {
        return PeerEvaluation::query()
            ->where('reviewer_id', $reviewer->id)
            ->where('type', EvaluationType::Inter)
            ->where('reviewee_group_id', $group->id)
            ->firstOrFail();
    }

    private function completeInter(User $reviewer, Group $group, RubricCriterion $criterion, int $score): void
    {
        $evaluation = PeerEvaluation::create([
            'project_id' => $group->project_id,
            'reviewer_id' => $reviewer->id,
            'type' => EvaluationType::Inter,
            'reviewee_group_id' => $group->id,
            'status' => PeerEvaluationStatus::Completed,
            'submitted_at' => now(),
        ]);
        $evaluation->scores()->create([
            'rubric_criterion_id' => $criterion->id,
            'score' => $score,
        ]);
    }

    /**
     * @return array{0: User, 1: RubricCriterion, 2: Collection<int, PeerEvaluation>}
     */
    private function intraSet(int $teammates, int $maxScore): array
    {
        [$course, $project] = $this->courseAndProject();
        $reviewer = User::factory()->create(['name' => 'Revue']);
        $members = collect(range(1, $teammates))
            ->map(fn (int $index) => User::factory()->create(['name' => 'Coequipier '.$index]));

        $course->students()->attach(
            collect([$reviewer->id])->merge($members->pluck('id'))->all(),
        );

        $criterion = $this->criterion($project, $maxScore);
        $group = Group::create([
            'project_id' => $project->id,
            'created_by' => $reviewer->id,
            'name' => 'Equipe',
        ]);
        $group->members()->attach($reviewer->id, ['is_leader' => true]);

        foreach ($members as $member) {
            $group->members()->attach($member->id);
        }

        app(PeerEvaluationSyncService::class)->syncForProject($project);

        return [$reviewer, $criterion, $this->evaluationsFor($reviewer, EvaluationType::Intra)];
    }

    /**
     * @return array{0: User, 1: RubricCriterion, 2: Collection<int, PeerEvaluation>, 3: Group}
     */
    private function interSet(int $otherGroups, int $maxScore): array
    {
        [$course, $project] = $this->courseAndProject();
        $reviewer = User::factory()->create(['name' => 'Revue']);
        $others = collect(range(1, $otherGroups))
            ->map(fn (int $index) => User::factory()->create(['name' => 'Autre '.$index]));

        $course->students()->attach(
            collect([$reviewer->id])->merge($others->pluck('id'))->all(),
        );

        $criterion = $this->criterion($project, $maxScore);
        $ownGroup = Group::create([
            'project_id' => $project->id,
            'created_by' => $reviewer->id,
            'name' => 'Mon groupe',
        ]);
        $ownGroup->members()->attach($reviewer->id, ['is_leader' => true]);

        foreach ($others as $index => $other) {
            $group = Group::create([
                'project_id' => $project->id,
                'created_by' => $other->id,
                'name' => 'Groupe '.($index + 1),
            ]);
            $group->members()->attach($other->id, ['is_leader' => true]);
        }

        app(PeerEvaluationSyncService::class)->syncForProject($project);

        return [
            $reviewer,
            $criterion,
            $this->evaluationsFor($reviewer, EvaluationType::Inter),
            $ownGroup,
        ];
    }

    /**
     * @return array{0: Course, 1: Project}
     */
    private function courseAndProject(?SubjectMode $mode = null): array
    {
        $course = Course::create([
            'professor_id' => User::factory()->professor()->create()->id,
            'title' => 'Cours',
            'code' => 'C-'.str()->upper(str()->random(6)),
            'join_code' => str()->upper(str()->random(8)),
        ]);

        $project = Project::create([
            'course_id' => $course->id,
            'title' => 'Projet',
            'subject_mode' => $mode ?? SubjectMode::Shared,
        ]);

        return [$course, $project];
    }

    private function criterion(Project $project, int $maxScore): RubricCriterion
    {
        $rubric = Rubric::create([
            'project_id' => $project->id,
            'name' => 'Grille',
        ]);

        return $rubric->criteria()->create([
            'label' => 'Qualité',
            'weight' => 100,
            'max_score' => $maxScore,
            'sort_order' => 0,
        ]);
    }

    /**
     * @return Collection<int, PeerEvaluation>
     */
    private function evaluationsFor(User $reviewer, EvaluationType $type): Collection
    {
        return PeerEvaluation::query()
            ->where('reviewer_id', $reviewer->id)
            ->where('type', $type)
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, PeerEvaluation>  $evaluations
     * @param  array<int, int>  $scores
     * @return array<int, array<int, int>>
     */
    private function allocation(Collection $evaluations, int $criterionId, array $scores): array
    {
        $payload = [];

        foreach ($evaluations->values() as $index => $evaluation) {
            $payload[$evaluation->id] = [$criterionId => $scores[$index]];
        }

        return $payload;
    }
}
