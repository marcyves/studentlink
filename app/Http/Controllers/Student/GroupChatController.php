<?php

namespace App\Http\Controllers\Student;

use App\Enums\CourseActivityAction;
use App\Events\GroupMessageSent;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Services\CourseActivityRecorder;
use App\Support\StudentCourseMessages;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

class GroupChatController extends Controller
{
    private const SHOW_LIMIT = 100;

    private const POLL_LIMIT = 50;

    public function __construct(
        private CourseActivityRecorder $activities,
        private StudentCourseMessages $courseMessages,
    ) {}

    public function index(): Response
    {
        $groups = auth()->user()
            ->groups()
            ->with(['project.course', 'messages' => fn ($q) => $q->latest()->limit(1)])
            ->get()
            ->map(fn (Group $group) => [
                'id' => $group->id,
                'name' => $group->name,
                'project' => $group->project->title,
                'course' => $group->project->course->title,
                'last_message' => $group->messages->first()?->body,
            ]);

        return Inertia::render('Student/Chat/Index', [
            'groups' => $groups,
            'messages' => $this->courseMessages->for(auth()->user()),
        ]);
    }

    public function show(Group $group): Response
    {
        $this->authorizeGroupMember($group);

        $group->load('project');

        return Inertia::render('Student/Chat/Show', [
            'group' => [
                'id' => $group->id,
                'name' => $group->name,
                'project' => $group->project->title,
            ],
            'messages' => $this->messagesFor($group, null, self::SHOW_LIMIT),
            'members' => $group->members()->pluck('name'),
        ]);
    }

    public function poll(Request $request, Group $group): JsonResponse
    {
        $this->authorizeGroupMember($group);

        $after = max(0, $request->integer('after'));

        return response()->json([
            'messages' => $this->messagesFor($group, $after > 0 ? $after : null, self::POLL_LIMIT),
        ]);
    }

    public function store(Request $request, Group $group): RedirectResponse
    {
        $this->authorizeGroupMember($group);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ]);

        $message = $group->messages()->create([
            'user_id' => $request->user()->id,
            'body' => trim($validated['body']),
        ]);

        $group->loadMissing('project.course');
        $this->activities->record(
            $request->user(),
            $group->project->course,
            CourseActivityAction::PostedMessage,
            $group->name,
        );

        $this->broadcastMessage($message);

        return back();
    }

    private function broadcastMessage(GroupMessage $message): void
    {
        try {
            GroupMessageSent::dispatch($message);
        } catch (BroadcastException $e) {
            Log::warning('Chat broadcast failed — is Reverb running?', [
                'message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function authorizeGroupMember(Group $group): void
    {
        if (! auth()->user()->groups()->where('groups.id', $group->id)->exists()) {
            abort(403);
        }
    }

    private function messagesFor(Group $group, ?int $afterId, int $limit)
    {
        $query = $group->messages()->with('user');

        if ($afterId) {
            $messages = $query
                ->where('id', '>', $afterId)
                ->orderBy('id')
                ->limit($limit)
                ->get();
        } else {
            $messages = $query
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->sortBy('id')
                ->values();
        }

        return $messages
            ->map(fn (GroupMessage $message) => $this->formatMessage($message))
            ->values();
    }

    private function formatMessage(GroupMessage $message): array
    {
        return [
            'id' => $message->id,
            'body' => $message->body,
            'created_at' => $message->created_at->toIso8601String(),
            'user' => [
                'id' => $message->user->id,
                'name' => $message->user->name,
            ],
        ];
    }
}
