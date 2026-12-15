<?php

namespace Tests\Feature;

use App\Events\GroupMessageSent;
use App\Models\Course;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class GroupChatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_student_can_list_their_group_chats(): void
    {
        [$student, $group] = $this->seedGroupWithMember();

        $this->actingAs($student)
            ->get(route('student.chat.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/Chat/Index')
                ->has('groups', 1)
                ->where('groups.0.name', $group->name));
    }

    public function test_student_can_post_message_to_their_group(): void
    {
        Event::fake([GroupMessageSent::class]);

        [$student, $group] = $this->seedGroupWithMember();

        $this->actingAs($student)
            ->post(route('student.chat.store', $group), ['body' => 'Bonjour équipe'])
            ->assertRedirect();

        $this->assertDatabaseHas('group_messages', [
            'group_id' => $group->id,
            'user_id' => $student->id,
            'body' => 'Bonjour équipe',
        ]);

        Event::assertDispatched(GroupMessageSent::class);
    }

    public function test_non_member_cannot_access_group_chat(): void
    {
        [, $group] = $this->seedGroupWithMember();
        $outsider = User::factory()->create();

        $this->actingAs($outsider)
            ->get(route('student.chat.show', $group))
            ->assertForbidden();
    }

    public function test_open_chat_shows_the_newest_hundred_messages(): void
    {
        [$student, $group] = $this->seedGroupWithMember();

        foreach (range(1, 105) as $number) {
            $this->say($group, $student, "message {$number}");
        }

        $this->actingAs($student)
            ->get(route('student.chat.show', $group))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/Chat/Show')
                ->has('messages', 100)
                ->where('messages.0.body', 'message 6')
                ->where('messages.99.body', 'message 105')
                ->where('messages.99.user.id', $student->id));
    }

    public function test_member_can_poll_messages_newer_than_a_cursor(): void
    {
        [$student, $group] = $this->seedGroupWithMember();
        $cursor = $this->say($group, $student, 'déjà lu');
        $this->say($group, $student, 'tout juste arrivé');

        $this->actingAs($student)
            ->getJson(route('student.chat.messages', ['group' => $group, 'after' => $cursor->id]))
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.body', 'tout juste arrivé')
            ->assertJsonMissing(['body' => 'déjà lu']);
    }

    public function test_poll_returns_the_latest_page_when_the_reader_has_no_cursor(): void
    {
        [$student, $group] = $this->seedGroupWithMember();

        foreach (range(1, 55) as $number) {
            $this->say($group, $student, "ligne {$number}");
        }

        $this->actingAs($student)
            ->getJson(route('student.chat.messages', $group))
            ->assertOk()
            ->assertJsonCount(50, 'messages')
            ->assertJsonPath('messages.0.body', 'ligne 6')
            ->assertJsonPath('messages.49.body', 'ligne 55');
    }

    public function test_poll_pages_forward_from_the_cursor_instead_of_skipping_to_the_end(): void
    {
        [$student, $group] = $this->seedGroupWithMember();
        $first = $this->say($group, $student, 'ligne 1');

        foreach (range(2, 60) as $number) {
            $this->say($group, $student, "ligne {$number}");
        }

        $this->actingAs($student)
            ->getJson(route('student.chat.messages', ['group' => $group, 'after' => $first->id]))
            ->assertOk()
            ->assertJsonCount(50, 'messages')
            ->assertJsonPath('messages.0.body', 'ligne 2')
            ->assertJsonPath('messages.49.body', 'ligne 51');
    }

    public function test_poll_treats_a_bogus_cursor_as_the_latest_page(): void
    {
        [$student, $group] = $this->seedGroupWithMember();
        $this->say($group, $student, 'visible');

        $this->actingAs($student)
            ->getJson(route('student.chat.messages', ['group' => $group, 'after' => 'hier']))
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.body', 'visible');
    }

    public function test_non_member_cannot_poll_group_messages(): void
    {
        [, $group] = $this->seedGroupWithMember();
        $outsider = User::factory()->create();

        $this->actingAs($outsider)
            ->getJson(route('student.chat.messages', $group))
            ->assertForbidden();
    }

    public function test_poll_does_not_include_messages_from_another_group(): void
    {
        [$student, $group] = $this->seedGroupWithMember();
        [, $other] = $this->seedGroupWithMember();
        $other->members()->attach($student->id);
        $this->say($other, $student, 'secret de l\'autre groupe');
        $this->say($group, $student, 'ici');

        $this->actingAs($student)
            ->getJson(route('student.chat.messages', $group))
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.body', 'ici');
    }

    public function test_chat_arrival_strings_exist_in_every_locale(): void
    {
        foreach (['en', 'it', 'es'] as $locale) {
            $translations = json_decode((string) file_get_contents(lang_path($locale.'.json')), true);

            $this->assertIsArray($translations);

            foreach ([
                'Nouveau message',
                ':count nouveaux messages',
                'Nouveau message — :name',
                ':count nouveaux messages — :name',
                'Nouveau message de :name',
            ] as $key) {
                $this->assertArrayHasKey($key, $translations);
                $this->assertNotSame('', $translations[$key]);
            }
        }
    }

    public function test_student_can_post_message_when_broadcast_unavailable(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'queue.default' => 'sync',
        ]);

        [$student, $group] = $this->seedGroupWithMember();

        $this->actingAs($student)
            ->post(route('student.chat.store', $group), ['body' => 'Sans Reverb'])
            ->assertRedirect();

        $this->assertDatabaseHas('group_messages', [
            'group_id' => $group->id,
            'body' => 'Sans Reverb',
        ]);
    }

    private function say(Group $group, User $user, string $body): GroupMessage
    {
        return $group->messages()->create([
            'user_id' => $user->id,
            'body' => $body,
        ]);
    }

    /**
     * @return array{0: User, 1: Group}
     */
    private function seedGroupWithMember(): array
    {
        static $seed = 0;
        $seed++;

        $professor = User::factory()->professor()->create();
        $student = User::factory()->create();

        $course = Course::create([
            'professor_id' => $professor->id,
            'title' => 'Cours',
            'code' => 'C-'.$seed,
            'join_code' => 'JOIN'.$seed,
        ]);
        $course->students()->attach($student->id);

        $project = Project::create([
            'course_id' => $course->id,
            'title' => 'Projet',
        ]);

        $group = Group::create([
            'project_id' => $project->id,
            'created_by' => $student->id,
            'name' => 'Groupe test',
            'invite_code' => 'T'.str_pad((string) $seed, 4, '0', STR_PAD_LEFT),
        ]);
        $group->members()->attach($student->id, ['is_leader' => true]);

        return [$student, $group];
    }
}
