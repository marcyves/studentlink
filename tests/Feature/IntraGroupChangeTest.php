<?php

namespace Tests\Feature;

use App\Enums\EvaluationType;
use App\Enums\InterfaceLocale;
use App\Enums\PeerEvaluationStatus;
use App\Models\Course;
use App\Models\Group;
use App\Models\PeerEvaluation;
use App\Models\Project;
use App\Models\Rubric;
use App\Models\RubricCriterion;
use App\Models\User;
use App\Services\PeerEvaluationSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class IntraGroupChangeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_a_student_who_changes_group_stops_scoring_former_teammates(): void
    {
        [$professor, $project, $criterion, $alice, $bob, $chloe, $diane, $former, $next] = $this->class();

        app(PeerEvaluationSyncService::class)->syncForProject($project);

        $aliceOnBob = $this->complete($project, $alice, $bob, $criterion, 6);
        $aliceOnChloe = $this->complete($project, $alice, $chloe, $criterion, 4);
        $chloeOnAlice = $this->complete($project, $chloe, $alice, $criterion, 2);
        $chloeOnBob = $this->complete($project, $chloe, $bob, $criterion, 8);
        $bobOnAlice = PeerEvaluation::query()
            ->where('reviewer_id', $bob->id)
            ->where('reviewee_user_id', $alice->id)
            ->where('type', EvaluationType::Intra)
            ->firstOrFail();
        $bobOnChloe = PeerEvaluation::query()
            ->where('reviewer_id', $bob->id)
            ->where('reviewee_user_id', $chloe->id)
            ->where('type', EvaluationType::Intra)
            ->firstOrFail();

        $this->actingAs($alice)
            ->post(route('student.groups.leave', $former))
            ->assertRedirect();
        $this->actingAs($alice)
            ->post(route('student.groups.join', ['invite_code' => 'NOUVEAU']))
            ->assertRedirect();

        $this->assertFalse($former->members()->where('users.id', $alice->id)->exists());
        $this->assertTrue($next->members()->where('users.id', $alice->id)->exists());

        $this->actingAs($bob)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.pendingEvaluations', 2));

        $this->actingAs($alice)
            ->get(route('student.evaluations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('pending', function ($pending) {
                    $intra = collect($pending)->firstWhere('type', 'intra');

                    return $intra !== null
                        && $intra['targets'] === ['Diane']
                        && $intra['target_count'] === 1;
                })
                ->where('completed', function ($completed) {
                    return collect($completed)->where('type', 'intra')->isEmpty();
                }));

        $this->actingAs($bob)
            ->get(route('student.evaluations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('pending', function ($pending) {
                    $intra = collect($pending)->firstWhere('type', 'intra');

                    return $intra !== null
                        && $intra['targets'] === ['Chloe']
                        && $intra['target_count'] === 1;
                }));

        $this->actingAs($chloe)
            ->get(route('student.evaluations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('completed', function ($completed) {
                    $intra = collect($completed)->firstWhere('type', 'intra');

                    return $intra !== null
                        && $intra['targets'] === ['Bob']
                        && $intra['target_count'] === 1;
                }));

        $message = 'Vous ne pouvez plus noter ce coéquipier : vous n\'êtes plus dans le même groupe.';

        $this->actingAs($alice)
            ->get(route('student.evaluations.show', $aliceOnBob))
            ->assertForbidden()
            ->assertSee($message);
        $this->actingAs($bob)
            ->get(route('student.evaluations.show', $bobOnAlice))
            ->assertForbidden()
            ->assertSee($message);

        $this->actingAs($alice)
            ->put(route('student.evaluations.update', $aliceOnBob), [
                'scores' => [
                    $aliceOnBob->id => [$criterion->id => 1],
                ],
            ])
            ->assertForbidden();
        $this->actingAs($bob)
            ->put(route('student.evaluations.update', $bobOnAlice), [
                'scores' => [
                    $bobOnAlice->id => [$criterion->id => 1],
                ],
            ])
            ->assertForbidden();

        $this->assertSame(6, (int) $aliceOnBob->scores()->value('score'));
        $this->assertSame(0, $bobOnAlice->scores()->count());
        $this->assertSame(PeerEvaluationStatus::Completed, $aliceOnBob->fresh()->status);
        $this->assertSame(PeerEvaluationStatus::Pending, $bobOnAlice->fresh()->status);

        $this->actingAs($bob)
            ->get(route('student.evaluations.show', $bobOnChloe))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('evaluation.criteria.0.pool', 5)
                ->has('evaluation.targets', 1)
                ->where('evaluation.targets.0.label', 'Chloe'));

        $this->actingAs($bob)
            ->put(route('student.evaluations.update', $bobOnChloe), [
                'scores' => [
                    $bobOnChloe->id => [$criterion->id => 4],
                ],
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $dianeOnAlice = PeerEvaluation::query()
            ->where('reviewer_id', $diane->id)
            ->where('type', EvaluationType::Intra)
            ->where('reviewee_user_id', $alice->id)
            ->firstOrFail();

        $this->actingAs($diane)
            ->put(route('student.evaluations.update', $dianeOnAlice), [
                'scores' => [
                    $dianeOnAlice->id => [$criterion->id => 4],
                ],
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $csv = $this->actingAs($professor)
            ->get(route('professor.grades.export', $project))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('Ancien;Bob;bob@example.com;80,00;1', $csv);
        $this->assertStringContainsString('Ancien;Chloe;chloe@example.com;40,00;1', $csv);
        $this->assertStringContainsString('Nouveau;Alice;alice@example.com;40,00;1', $csv);
        $this->assertStringContainsString('Intra-groupe;Bob;Qualité;8;10;100;Chloe;', $csv);
        $this->assertStringContainsString('Intra-groupe;Chloe;Qualité;4;10;100;Bob;', $csv);
        $this->assertStringContainsString('Intra-groupe;Alice;Qualité;4;10;100;Diane;', $csv);
        $this->assertStringNotContainsString('Intra-groupe;Bob;Qualité;6;10;100;Alice;', $csv);
        $this->assertStringNotContainsString('Intra-groupe;Chloe;Qualité;4;10;100;Alice;', $csv);
        $this->assertStringNotContainsString('Intra-groupe;Alice;Qualité;2;10;100;Chloe;', $csv);
        $this->assertStringNotContainsString('80,00;2', $csv);
        $this->assertStringNotContainsString('40,00;2', $csv);

        $this->assertDatabaseHas('peer_evaluations', ['id' => $aliceOnBob->id]);
        $this->assertDatabaseHas('peer_evaluations', ['id' => $aliceOnChloe->id]);
        $this->assertDatabaseHas('peer_evaluations', ['id' => $bobOnAlice->id]);
        $this->assertDatabaseHas('peer_evaluations', ['id' => $chloeOnAlice->id]);
        $this->assertDatabaseHas('peer_evaluation_scores', [
            'peer_evaluation_id' => $aliceOnBob->id,
            'score' => 6,
        ]);
        $this->assertDatabaseHas('peer_evaluation_scores', [
            'peer_evaluation_id' => $aliceOnChloe->id,
            'score' => 4,
        ]);
        $this->assertDatabaseMissing('peer_evaluation_scores', [
            'peer_evaluation_id' => $bobOnAlice->id,
        ]);
        $this->assertDatabaseHas('peer_evaluation_scores', [
            'peer_evaluation_id' => $chloeOnAlice->id,
            'score' => 2,
        ]);

        $professor->update(['locale' => InterfaceLocale::English]);

        $this->actingAs($alice)
            ->get(route('student.evaluations.show', $aliceOnBob))
            ->assertForbidden()
            ->assertSee('You can no longer score this teammate: you are no longer in the same group.');

        foreach ([InterfaceLocale::English, InterfaceLocale::Italian, InterfaceLocale::Spanish] as $locale) {
            $translations = json_decode((string) file_get_contents(lang_path($locale->value.'.json')), true);
            $this->assertArrayHasKey($message, $translations);
        }
    }

    /**
     * @return array{0: User, 1: Project, 2: RubricCriterion, 3: User, 4: User, 5: User, 6: User, 7: Group, 8: Group}
     */
    private function class(): array
    {
        $professor = User::factory()->professor()->create();
        $alice = User::factory()->create(['name' => 'Alice', 'email' => 'alice@example.com']);
        $bob = User::factory()->create(['name' => 'Bob', 'email' => 'bob@example.com']);
        $chloe = User::factory()->create(['name' => 'Chloe', 'email' => 'chloe@example.com']);
        $diane = User::factory()->create(['name' => 'Diane', 'email' => 'diane@example.com']);

        $course = Course::create([
            'professor_id' => $professor->id,
            'title' => 'Cours',
            'code' => 'C-CHG',
            'join_code' => 'CHANGE1',
        ]);
        $course->students()->attach([$alice->id, $bob->id, $chloe->id, $diane->id]);

        $project = Project::create([
            'course_id' => $course->id,
            'title' => 'Projet',
        ]);
        $rubric = Rubric::create([
            'project_id' => $project->id,
            'name' => 'Grille',
        ]);
        $criterion = $rubric->criteria()->create([
            'label' => 'Qualité',
            'weight' => 100,
            'max_score' => 10,
            'sort_order' => 0,
        ]);

        $former = Group::create([
            'project_id' => $project->id,
            'created_by' => $alice->id,
            'name' => 'Ancien',
            'invite_code' => 'ANCIEN',
        ]);
        $former->members()->attach($alice->id, ['is_leader' => true]);
        $former->members()->attach([
            $bob->id => ['is_leader' => false],
            $chloe->id => ['is_leader' => false],
        ]);

        $next = Group::create([
            'project_id' => $project->id,
            'created_by' => $diane->id,
            'name' => 'Nouveau',
            'invite_code' => 'NOUVEAU',
        ]);
        $next->members()->attach($diane->id, ['is_leader' => true]);

        return [$professor, $project, $criterion, $alice, $bob, $chloe, $diane, $former, $next];
    }

    private function complete(
        Project $project,
        User $reviewer,
        User $reviewee,
        RubricCriterion $criterion,
        int $score,
    ): PeerEvaluation {
        $evaluation = PeerEvaluation::query()
            ->where('project_id', $project->id)
            ->where('reviewer_id', $reviewer->id)
            ->where('type', EvaluationType::Intra)
            ->where('reviewee_user_id', $reviewee->id)
            ->firstOrFail();

        $evaluation->scores()->create([
            'rubric_criterion_id' => $criterion->id,
            'score' => $score,
        ]);
        $evaluation->update([
            'status' => PeerEvaluationStatus::Completed,
            'submitted_at' => now(),
        ]);

        return $evaluation;
    }
}
