<?php

namespace App\Http\Controllers;

use App\Models\Group;
use App\Models\PeerEvaluation;
use App\Models\User;
use App\Support\DeliverablePresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DeliverableDownloadController extends Controller
{
    public function __invoke(Request $request, Group $group, DeliverablePresenter $deliverables): StreamedResponse
    {
        $group->loadMissing('project.course', 'submission');
        $this->ensureCanView($request->user(), $group);

        $file = $deliverables->currentFile($group->submission);

        if ($file === null) {
            abort(404);
        }

        return Storage::disk($file['disk'])->response($file['path'], $file['name']);
    }

    private function ensureCanView(User $user, Group $group): void
    {
        if ((int) $group->project->course->professor_id === (int) $user->id) {
            return;
        }

        if ($group->members()->where('users.id', $user->id)->exists()) {
            return;
        }

        $reviewsThisGroup = PeerEvaluation::query()
            ->where('reviewer_id', $user->id)
            ->where('reviewee_group_id', $group->id)
            ->exists();

        if ($reviewsThisGroup) {
            return;
        }

        abort(403);
    }
}
