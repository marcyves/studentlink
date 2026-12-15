<?php

namespace App\Support;

use App\Models\CourseMessage;
use App\Models\User;

class StudentCourseMessages
{
    /**
     * Class-wide and direct messages a student can actually read.
     * Group chat stays on the group conversation.
     *
     * @return list<array{id: int, body: string, audience: string, course: string, sender: string, created_at: string}>
     */
    public function for(User $student): array
    {
        $courseIds = $student->courses()->pluck('courses.id');

        if ($courseIds->isEmpty()) {
            return [];
        }

        return CourseMessage::query()
            ->whereIn('course_id', $courseIds)
            ->where(function ($query) use ($student) {
                $query->whereNull('recipient_id')
                    ->orWhere('recipient_id', $student->id);
            })
            ->with(['course:id,title', 'sender:id,name'])
            ->latest('id')
            ->limit(100)
            ->get()
            ->map(function (CourseMessage $message) {
                if ($message->course === null || $message->sender === null) {
                    return null;
                }

                return [
                    'id' => $message->id,
                    'body' => $message->body,
                    'audience' => $message->recipient_id === null ? 'class' : 'student',
                    'course' => $message->course->title,
                    'sender' => $message->sender->name,
                    'created_at' => $message->created_at->toIso8601String(),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
