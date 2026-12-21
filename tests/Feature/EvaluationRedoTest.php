<?php

namespace Tests\Feature;

use App\Enums\EvaluationType;
use App\Enums\PeerEvaluationStatus;
use App\Enums\RestitutionStatus;
use App\Enums\SubjectMode;
use App\Models\Course;
use App\Models\Group;
use App\Models\PeerEvaluation;
use App\Models\Project;
use App\Models\RestitutionPair;
use App\Models\RestitutionPlan;
use App\Models\Rubric;
use App\Models\RubricCriterion;
use App\Models\User;
use App\Services\PeerEvaluationSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EvaluationRedoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_professor_can_authorize_intra_redo(): void
    {
        [$professor, $course, $project, $criterion, $alice, $bob, $aliceOnBob] = $this->intraScene();

        $this->complete($aliceOnBob, $criterion, 6);

        $this->actingAs($professor)
            ->get(route('professor.courses.students', $course))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('students.0.redo.intra.can_authorize', true)
                ->where('students.0.redo.intra.authorized', false)
                ->where('students.0.redo.inter.can_authorize', false));

        $this->actingAs($professor)
            ->from(route('professor.courses.students', $course))
            ->post(route('professor.courses.students.redo', [$course, $alice]), [
                'kind' => 'intra',
                'confirm' => true,
            ])
            ->assertRedirect(route('professor.courses.students', $course))
            ->assertSessionHas('success', 'Refaire intra autorisé pour Alice.');

        $this->assertNotNull($aliceOnBob->fresh()->redo_authorized_at);
        $this->assertSame(PeerEvaluationStatus::Completed, $aliceOnBob->fresh()->status);
        $this->assertSame(6, (int) $aliceOnBob->scores()->value('score'));

        $this->actingAs($professor)
            ->get(route('professor.courses.students', $course))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('students.0.redo.intra.can_authorize', false)
                ->where('students.0.redo.intra.authorized', true));
    }

    public function test_professor_can_authorize_inter_redo(): void
    {
        [$professor, $course, $criterion, $alice, $evaluation] = $this->interScene();

        $this->complete($evaluation, $criterion, 3);

        $this->actingAs($professor)
            ->from(route('professor.courses.students', $course))
            ->post(route('professor.courses.students.redo', [$course, $alice]), [
                'kind' => 'inter',
                'confirm' => true,
            ])
            ->assertRedirect(route('professor.courses.students', $course))
            ->assertSessionHas('success', 'Refaire inter autorisé pour Alice.');

        $this->assertNotNull($evaluation->fresh()->redo_authorized_at);
        $this->assertSame(PeerEvaluationStatus::Completed, $evaluation->fresh()->status);
        $this->assertSame(3, (int) $evaluation->scores()->value('score'));
    }

    public function test_student_can_resubmit_only_after_authorization(): void
    {
        [$professor, $course, $project, $criterion, $alice, $bob, $aliceOnBob] = $this->intraScene();

        $this->complete($aliceOnBob, $criterion, 6);

        $this->actingAs($alice)
            ->from(route('student.evaluations.show', $aliceOnBob))
            ->put(route('student.evaluations.update', $aliceOnBob), [
                'scores' => [
                    $aliceOnBob->id => [$criterion->id => 2],
                ],
            ])
            ->assertSessionHas('success', 'Cette évaluation est déjà enregistrée.');

        $this->assertSame(6, (int) $aliceOnBob->fresh()->scores()->value('score'));

        $this->actingAs($professor)
            ->post(route('professor.courses.students.redo', [$course, $alice]), [
                'kind' => 'intra',
                'confirm' => true,
            ])
            ->assertRedirect();

        $this->actingAs($alice)
            ->get(route('student.evaluations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('pending.0.type', 'intra')
                ->where('pending.0.redo_authorized', true)
                ->where('pending.0.status_label', 'À modifier'));

        $this->actingAs($alice)
            ->get(route('student.evaluations.show', $aliceOnBob))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('evaluation.redo_authorized', true)
                ->where('evaluation.targets.0.read_only', false)
                ->where('evaluation.targets.0.scores.'.$criterion->id, 6));

        $this->actingAs($alice)
            ->put(route('student.evaluations.update', $aliceOnBob), [
                'scores' => [
                    $aliceOnBob->id => [$criterion->id => 2],
                ],
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $aliceOnBob->refresh();
        $this->assertNull($aliceOnBob->redo_authorized_at);
        $this->assertSame(PeerEvaluationStatus::Completed, $aliceOnBob->status);
        $this->assertSame(2, (int) $aliceOnBob->scores()->value('score'));
    }

    public function test_evaluation_locks_again_after_resubmit(): void
    {
        [$professor, $course, $project, $criterion, $alice, $bob, $aliceOnBob] = $this->intraScene();

        $this->complete($aliceOnBob, $criterion, 6);

        $this->actingAs($professor)
            ->post(route('professor.courses.students.redo', [$course, $alice]), [
                'kind' => 'intra',
                'confirm' => true,
            ]);

        $this->actingAs($alice)
            ->put(route('student.evaluations.update', $aliceOnBob), [
                'scores' => [
                    $aliceOnBob->id => [$criterion->id => 4],
                ],
            ])
            ->assertRedirect(route('student.evaluations.index'));

        $this->actingAs($alice)
            ->from(route('student.evaluations.show', $aliceOnBob))
            ->put(route('student.evaluations.update', $aliceOnBob), [
                'scores' => [
                    $aliceOnBob->id => [$criterion->id => 1],
                ],
            ])
            ->assertSessionHas('success', 'Cette évaluation est déjà enregistrée.');

        $this->assertSame(4, (int) $aliceOnBob->fresh()->scores()->value('score'));
        $this->assertNull($aliceOnBob->fresh()->redo_authorized_at);

        $this->actingAs($professor)
            ->get(route('professor.courses.students', $course))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('students.0.redo.intra.authorized', false)
                ->where('students.0.redo.intra.can_authorize', true));
    }

    public function test_former_teammate_still_refused_after_redo(): void
    {
        [$professor, $course, $project, $criterion, $alice, $bob, $aliceOnBob] = $this->intraScene();
        $chloe = User::factory()->create(['name' => 'Chloe']);
        $course->students()->attach($chloe->id);
        $next = Group::create([
            'project_id' => $project->id,
            'created_by' => $chloe->id,
            'name' => 'Nouveau',
            'invite_code' => 'NOUVEAU1',
        ]);
        $next->members()->attach($chloe->id, ['is_leader' => true]);

        $this->complete($aliceOnBob, $criterion, 6);

        $former = Group::query()->where('name', 'Equipe')->firstOrFail();
        $former->members()->detach($alice->id);
        $next->members()->attach($alice->id);

        app(PeerEvaluationSyncService::class)->syncForProject($project);

        $this->actingAs($professor)
            ->from(route('professor.courses.students', $course))
            ->post(route('professor.courses.students.redo', [$course, $alice]), [
                'kind' => 'intra',
                'confirm' => true,
            ])
            ->assertRedirect(route('professor.courses.students', $course))
            ->assertSessionHasErrors('kind');

        $this->assertNull($aliceOnBob->fresh()->redo_authorized_at);

        $aliceOnBob->update(['redo_authorized_at' => now()]);

        $message = 'Vous ne pouvez plus noter ce coéquipier : vous n\'êtes plus dans le même groupe.';

        $this->actingAs($alice)
            ->get(route('student.evaluations.show', $aliceOnBob))
            ->assertForbidden()
            ->assertSee($message);

        $this->actingAs($alice)
            ->put(route('student.evaluations.update', $aliceOnBob), [
                'scores' => [
                    $aliceOnBob->id => [$criterion->id => 1],
                ],
            ])
            ->assertForbidden();

        $this->assertSame(6, (int) $aliceOnBob->fresh()->scores()->value('score'));
    }

    public function test_professor_of_another_course_is_refused(): void
    {
        [$professor, $course, $project, $criterion, $alice, $bob, $aliceOnBob] = $this->intraScene();
        $this->complete($aliceOnBob, $criterion, 6);

        $stranger = User::factory()->professor()->create();

        $this->actingAs($stranger)
            ->post(route('professor.courses.students.redo', [$course, $alice]), [
                'kind' => 'intra',
                'confirm' => true,
            ])
            ->assertForbidden();

        $this->assertNull($aliceOnBob->fresh()->redo_authorized_at);

        $this->actingAs($alice)
            ->post(route('professor.courses.students.redo', [$course, $alice]), [
                'kind' => 'intra',
                'confirm' => true,
            ])
            ->assertForbidden();
    }

    public function test_restitution_rounds_are_untouched_by_redo(): void
    {
        [$professor, $course, $project, $criterion, $alice, $bob, $aliceOnBob] = $this->intraScene();
        $this->complete($aliceOnBob, $criterion, 6);

        $direction = User::factory()->create(['name' => 'Diane']);
        $course->students()->attach($direction->id);
        $directionGroup = Group::create([
            'project_id' => $project->id,
            'created_by' => $direction->id,
            'name' => 'Direction',
        ]);
        $directionGroup->members()->attach($direction->id, ['is_leader' => true]);

        $project->update(['subject_mode' => SubjectMode::PerGroup]);
        Group::query()->where('project_id', $project->id)->update([
            'subject_file_path' => 'subjects/redo/a.pdf',
            'subject_original_name' => 'a.pdf',
        ]);
        $directionGroup->update([
            'subject_file_path' => 'subjects/redo/b.pdf',
            'subject_original_name' => 'b.pdf',
        ]);

        $plan = RestitutionPlan::create([
            'project_id' => $project->id,
            'status' => RestitutionStatus::Launched,
            'launched_at' => now(),
        ]);
        $pair = RestitutionPair::create([
            'restitution_plan_id' => $plan->id,
            'round' => 1,
            'active_round' => 1,
            'consultant_group_id' => Group::query()->where('name', 'Equipe')->value('id'),
            'direction_group_id' => $directionGroup->id,
        ]);

        $gridA = PeerEvaluation::create([
            'project_id' => $project->id,
            'reviewer_id' => $direction->id,
            'type' => EvaluationType::Consultant,
            'reviewee_group_id' => $pair->consultant_group_id,
            'restitution_pair_id' => $pair->id,
            'status' => PeerEvaluationStatus::Completed,
            'submitted_at' => now(),
        ]);
        $gridA->scores()->create([
            'rubric_criterion_id' => $criterion->id,
            'score' => 3,
        ]);

        $this->actingAs($professor)
            ->post(route('professor.courses.students.redo', [$course, $alice]), [
                'kind' => 'intra',
                'confirm' => true,
            ])
            ->assertRedirect();

        $this->actingAs($professor)
            ->post(route('professor.courses.students.redo', [$course, $direction]), [
                'kind' => 'intra',
                'confirm' => true,
            ])
            ->assertSessionHasErrors('kind');

        $this->actingAs($professor)
            ->post(route('professor.courses.students.redo', [$course, $alice]), [
                'kind' => 'consultant',
                'confirm' => true,
            ])
            ->assertSessionHasErrors('kind');

        $this->assertNull($gridA->fresh()->redo_authorized_at);
        $this->assertSame(PeerEvaluationStatus::Completed, $gridA->fresh()->status);
        $this->assertSame(3, (int) $gridA->scores()->value('score'));
        $this->assertNotNull($aliceOnBob->fresh()->redo_authorized_at);
    }

    public function test_redo_labels_exist_in_every_locale(): void
    {
        $keys = [
            'Autoriser à refaire l\'intra',
            'Autoriser à refaire l\'inter',
            'Refaire l\'intra autorisé',
            'Refaire l\'inter autorisé',
            'Autoriser :name à refaire :kind ?',
            ':name pourra modifier et renvoyer sa notation :kind déjà envoyée. Les notes actuelles restent valables jusqu\'au nouvel envoi.',
            'Autoriser',
            'intra',
            'inter',
            'À modifier',
            'Votre professeur vous autorise à modifier cette notation déjà envoyée.',
            'Refaire :kind autorisé pour :name.',
            'Choisissez une notation à refaire.',
            'Confirmez l\'autorisation de refaire.',
            'Aucune notation :kind déjà envoyée à refaire pour :name.',
        ];

        foreach (['en', 'it', 'es'] as $locale) {
            $translations = json_decode((string) file_get_contents(lang_path($locale.'.json')), true);

            $this->assertIsArray($translations);

            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $translations, $locale);
                $this->assertNotSame('', $translations[$key], $locale.': '.$key);
            }
        }
    }

    /**
     * @return array{0: User, 1: Course, 2: Project, 3: RubricCriterion, 4: User, 5: User, 6: PeerEvaluation}
     */
    private function intraScene(): array
    {
        $professor = User::factory()->professor()->create(['name' => 'Marc']);
        $alice = User::factory()->create(['name' => 'Alice']);
        $bob = User::factory()->create(['name' => 'Bob']);

        $course = Course::create([
            'professor_id' => $professor->id,
            'title' => 'Cours',
            'code' => 'C-REDO',
            'join_code' => 'REDO1',
        ]);
        $course->students()->attach([$alice->id, $bob->id]);

        $project = Project::create([
            'course_id' => $course->id,
            'title' => 'Projet',
        ]);
        $criterion = $this->criterion($project);

        $group = Group::create([
            'project_id' => $project->id,
            'created_by' => $alice->id,
            'name' => 'Equipe',
        ]);
        $group->members()->attach([
            $alice->id => ['is_leader' => true],
            $bob->id => ['is_leader' => false],
        ]);

        app(PeerEvaluationSyncService::class)->syncForProject($project);

        $aliceOnBob = PeerEvaluation::query()
            ->where('reviewer_id', $alice->id)
            ->where('reviewee_user_id', $bob->id)
            ->where('type', EvaluationType::Intra)
            ->firstOrFail();

        return [$professor, $course, $project, $criterion, $alice, $bob, $aliceOnBob];
    }

    /**
     * @return array{0: User, 1: Course, 2: RubricCriterion, 3: User, 4: PeerEvaluation}
     */
    private function interScene(): array
    {
        $professor = User::factory()->professor()->create(['name' => 'Marc']);
        $alice = User::factory()->create(['name' => 'Alice']);
        $bob = User::factory()->create(['name' => 'Bob']);

        $course = Course::create([
            'professor_id' => $professor->id,
            'title' => 'Cours',
            'code' => 'C-INTER',
            'join_code' => 'INTER1',
        ]);
        $course->students()->attach([$alice->id, $bob->id]);

        $project = Project::create([
            'course_id' => $course->id,
            'title' => 'Projet',
        ]);
        $criterion = $this->criterion($project);

        $groupA = Group::create([
            'project_id' => $project->id,
            'created_by' => $alice->id,
            'name' => 'Groupe A',
        ]);
        $groupA->members()->attach($alice->id, ['is_leader' => true]);

        $groupB = Group::create([
            'project_id' => $project->id,
            'created_by' => $bob->id,
            'name' => 'Groupe B',
        ]);
        $groupB->members()->attach($bob->id, ['is_leader' => true]);

        app(PeerEvaluationSyncService::class)->syncForProject($project);

        $evaluation = PeerEvaluation::query()
            ->where('reviewer_id', $alice->id)
            ->where('type', EvaluationType::Inter)
            ->where('reviewee_group_id', $groupB->id)
            ->firstOrFail();

        return [$professor, $course, $criterion, $alice, $evaluation];
    }

    private function criterion(Project $project): RubricCriterion
    {
        $rubric = Rubric::create([
            'project_id' => $project->id,
            'name' => 'Grille',
        ]);

        return $rubric->criteria()->create([
            'label' => 'Qualité',
            'weight' => 100,
            'max_score' => 10,
            'sort_order' => 0,
        ]);
    }

    private function complete(PeerEvaluation $evaluation, RubricCriterion $criterion, int $score): void
    {
        $evaluation->scores()->updateOrCreate(
            ['rubric_criterion_id' => $criterion->id],
            ['score' => $score],
        );
        $evaluation->update([
            'status' => PeerEvaluationStatus::Completed,
            'submitted_at' => now(),
        ]);
    }
}
