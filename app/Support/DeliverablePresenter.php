<?php

namespace App\Support;

use App\Enums\DeliverableType;
use App\Enums\SubmissionStatus;
use App\Models\Project;
use App\Models\Submission;
use Illuminate\Support\Facades\Storage;

class DeliverablePresenter
{
    /**
     * @return array{
     *     type: string,
     *     type_label: string,
     *     submitted: bool,
     *     url: ?string,
     *     link: ?string,
     *     embed_url: ?string,
     *     original_name: ?string,
     *     message: ?string
     * }
     */
    public function present(Project $project, ?Submission $submission): array
    {
        $type = $project->deliverable_type ?? DeliverableType::None;
        $file = $this->currentFile($submission);
        $link = $this->currentLink($submission);
        $submitted = $file !== null || $link !== null;

        $data = [
            'type' => $type->value,
            'type_label' => $type->label(),
            'submitted' => $submitted,
            'url' => null,
            'link' => null,
            'embed_url' => null,
            'original_name' => null,
            'message' => null,
        ];

        if (! $submitted || $submission === null) {
            $data['message'] = $type === DeliverableType::None
                ? __('Aucun livrable n\'a été demandé.')
                : __('Ce groupe n\'a pas encore rendu son livrable.');

            return $data;
        }

        if ($type->storesFile() && $file !== null) {
            return $this->presentFile($data, $type, $submission);
        }

        if ($type->storesUrl() && $link !== null) {
            return $this->presentLink($data, $type, $link);
        }

        if ($file !== null) {
            return $this->presentFile($data, DeliverableType::File, $submission);
        }

        return $this->presentLink($data, DeliverableType::Link, (string) $link);
    }

    /**
     * A group counts as submitted only when its current row still has a file
     * or an http(s) link. An archived copy, an empty URL, or a missing file
     * does not.
     */
    public function hasCurrentDeliverable(?Submission $submission): bool
    {
        return $this->currentFile($submission) !== null || $this->currentLink($submission) !== null;
    }

    public function displayStatus(?Submission $submission): ?SubmissionStatus
    {
        if ($submission === null) {
            return null;
        }

        return $this->hasCurrentDeliverable($submission)
            ? SubmissionStatus::Submitted
            : SubmissionStatus::Pending;
    }

    /**
     * The file the professor and the group can open. The public disk is the
     * upload location; the private disk covers a file that never reached it.
     *
     * @return array{disk: string, path: string, name: string}|null
     */
    public function currentFile(?Submission $submission): ?array
    {
        if (! $this->isCurrentRow($submission)) {
            return null;
        }

        $path = $this->safePath($submission->file_path);

        if ($path === null) {
            return null;
        }

        $disk = $this->diskFor($path);

        if ($disk === null) {
            return null;
        }

        return [
            'disk' => $disk,
            'path' => $path,
            'name' => $this->downloadName($submission->original_name),
        ];
    }

    public function currentLink(?Submission $submission): ?string
    {
        if (! $this->isCurrentRow($submission)) {
            return null;
        }

        $url = is_string($submission->url) ? trim($submission->url) : '';

        return $this->isHttpUrl($url) ? $url : null;
    }

    private function isCurrentRow(?Submission $submission): bool
    {
        return $submission !== null && $submission->status === SubmissionStatus::Submitted;
    }

    private function diskFor(string $path): ?string
    {
        foreach (['public', 'local'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return $disk;
            }
        }

        return null;
    }

    private function safePath(?string $path): ?string
    {
        if (! is_string($path)) {
            return null;
        }

        $path = trim($path);

        if ($path === '' || str_contains($path, '..') || str_starts_with($path, '/') || str_contains($path, '\\')) {
            return null;
        }

        return $path;
    }

    private function downloadName(?string $name): string
    {
        $name = basename(str_replace('\\', '/', (string) $name));
        $name = trim($name);

        if ($name === '' || $name === '.' || $name === '..') {
            return 'livrable';
        }

        return mb_substr($name, 0, 255);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function presentFile(array $data, DeliverableType $type, Submission $submission): array
    {
        $data['type'] = $type->value;
        $data['type_label'] = $type->label();
        $data['url'] = route('groups.deliverable', $submission->group_id);
        $data['original_name'] = $submission->original_name;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function presentLink(array $data, DeliverableType $type, string $link): array
    {
        $embed = $type === DeliverableType::Link ? null : YoutubeUrl::embedUrl($link);

        if ($embed !== null) {
            $data['type'] = DeliverableType::Youtube->value;
            $data['type_label'] = DeliverableType::Youtube->label();
            $data['link'] = $link;
            $data['embed_url'] = $embed;

            return $data;
        }

        $data['type'] = DeliverableType::Link->value;
        $data['type_label'] = DeliverableType::Link->label();
        $data['link'] = $link;

        return $data;
    }

    private function isHttpUrl(string $url): bool
    {
        return preg_match('#^https?://#i', $url) === 1;
    }
}
