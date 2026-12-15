<?php

namespace App\Services;

use App\Enums\SubmissionStatus;
use App\Models\Group;
use App\Models\Submission;
use App\Models\SubmissionArchive;
use App\Models\SubmissionChangeRequest;
use App\Models\User;
use App\Support\DeliverablePresenter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class GroupDeliverableService
{
    public function __construct(private DeliverablePresenter $deliverables) {}

    /**
     * The current row is the only deliverable the group may post against.
     * Call this inside a transaction: a row that already has a file or link
     * refuses another post. A submitted row with neither can be replaced.
     */
    public function lockCurrentForPost(Group $group): Submission
    {
        $submission = Submission::query()
            ->where('group_id', $group->id)
            ->lockForUpdate()
            ->first();

        if ($submission !== null && $this->deliverables->hasCurrentDeliverable($submission)) {
            abort(403, __('Un livrable est déjà déposé pour ce groupe.'));
        }

        if ($submission === null) {
            return $group->submission()->create([
                'status' => SubmissionStatus::Pending,
            ]);
        }

        return $submission;
    }

    /**
     * Record one member's request. Returns true when that request archives the deliverable.
     */
    public function requestChange(User $user, Group $group): bool
    {
        return DB::transaction(function () use ($user, $group): bool {
            $isMember = $group->members()->where('users.id', $user->id)->exists();

            if (! $isMember) {
                abort(403);
            }

            $submission = Submission::query()
                ->where('group_id', $group->id)
                ->lockForUpdate()
                ->first();

            if ($submission === null || ! $this->deliverables->hasCurrentDeliverable($submission)) {
                abort(403, __('Aucun livrable à modifier.'));
            }

            if ($submission->submitted_by !== null && (int) $submission->submitted_by === (int) $user->id) {
                abort(403, __('La personne qui a déposé le livrable ne participe pas au vote.'));
            }

            SubmissionChangeRequest::query()->firstOrCreate([
                'submission_id' => $submission->id,
                'user_id' => $user->id,
            ]);

            return $this->archiveIfUnanimous($group, $submission);
        });
    }

    /**
     * Archive when every current member except the poster has requested a change.
     * A group whose only member is the poster has nobody left to vote, so it stays.
     */
    public function archiveIfUnanimous(Group $group, ?Submission $submission = null): bool
    {
        return DB::transaction(function () use ($group, $submission): bool {
            $submission ??= Submission::query()
                ->where('group_id', $group->id)
                ->lockForUpdate()
                ->first();

            if (! $submission instanceof Submission || ! $this->deliverables->hasCurrentDeliverable($submission)) {
                return false;
            }

            $group->unsetRelation('members');
            $group->load('members');

            $voterIds = $this->voterIds($group, $submission);

            if ($voterIds->isEmpty()) {
                return false;
            }

            $requested = SubmissionChangeRequest::query()
                ->where('submission_id', $submission->id)
                ->whereIn('user_id', $voterIds->all())
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id);

            $unanimous = $voterIds->every(fn (int $id) => $requested->contains($id));

            if (! $unanimous) {
                return false;
            }

            $this->archive($submission);

            return true;
        });
    }

    /**
     * @return array{
     *     can_submit: bool,
     *     is_poster: bool,
     *     poster_name: ?string,
     *     can_request_change: bool,
     *     change_requested: bool,
     *     change_requests_count: int,
     *     change_requests_required: int,
     *     revision: array{0: int, 1: int, 2: int}
     * }
     */
    public function replacementState(Group $group, User $user): array
    {
        $submission = $group->submission;
        $submitted = $submission !== null && $this->deliverables->hasCurrentDeliverable($submission);

        if ($submission !== null) {
            $submission->loadMissing('submitter', 'changeRequests');
        }

        $group->loadMissing('members');

        $posterId = $submitted && $submission?->submitted_by !== null
            ? (int) $submission->submitted_by
            : null;
        $isPoster = $posterId !== null && $posterId === (int) $user->id;
        $voterIds = $submitted && $submission instanceof Submission
            ? $this->voterIds($group, $submission)
            : collect();
        $requestedIds = collect($submission?->changeRequests)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id);
        $alreadyRequested = $requestedIds->contains((int) $user->id);

        return [
            'can_submit' => ! $submitted,
            'is_poster' => $isPoster,
            'poster_name' => $submission?->submitter?->name,
            'can_request_change' => $submitted && ! $isPoster && $voterIds->isNotEmpty() && ! $alreadyRequested,
            'change_requested' => $submitted && ! $isPoster && $alreadyRequested,
            'change_requests_count' => $voterIds->filter(fn (int $id) => $requestedIds->contains($id))->count(),
            'change_requests_required' => $voterIds->count(),
            'revision' => $this->revision($group, $submission),
        ];
    }

    /**
     * Ordered snapshot of the current deliverable: submission time, latest
     * archive id, then latest change-request id. An open page uses it to
     * ignore a poll that left before a newer cancellation.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function revision(Group $group, ?Submission $submission): array
    {
        if (array_key_exists('latest_archive_id', $group->getAttributes())) {
            $archiveId = $group->getAttribute('latest_archive_id');
        } else {
            $archiveId = $group->submissionArchives()->max('id');
        }

        return [
            $submission?->updated_at?->getTimestamp() ?? 0,
            (int) ($archiveId ?? 0),
            (int) (collect($submission?->changeRequests)->max('id') ?? 0),
        ];
    }

    /**
     * @return Collection<int, int>
     */
    private function voterIds(Group $group, Submission $submission): Collection
    {
        $posterId = $submission->submitted_by !== null ? (int) $submission->submitted_by : null;

        return $group->members
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->reject(fn (int $id) => $posterId !== null && $id === $posterId)
            ->values();
    }

    private function archive(Submission $submission): void
    {
        SubmissionArchive::query()->create([
            'group_id' => $submission->group_id,
            'submission_id' => $submission->id,
            'submitted_by' => $submission->submitted_by,
            'status' => SubmissionStatus::Archived,
            'url' => $submission->url,
            'file_path' => $submission->file_path,
            'original_name' => $submission->original_name,
            'submitted_at' => $submission->submitted_at,
            'archived_at' => now(),
        ]);

        $submission->changeRequests()->delete();

        $submission->fill([
            'status' => SubmissionStatus::Pending,
            'submitted_by' => null,
            'url' => null,
            'file_path' => null,
            'original_name' => null,
            'submitted_at' => null,
        ])->save();
    }
}
