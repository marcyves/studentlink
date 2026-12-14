<?php

namespace App\Http\Controllers\Student;

use App\Enums\CourseActivityAction;
use App\Enums\DeliverableType;
use App\Enums\SubmissionStatus;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Submission;
use App\Rules\YoutubeUrl;
use App\Services\CourseActivityRecorder;
use App\Services\GroupDeliverableService;
use App\Support\UploadLimit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class SubmissionController extends Controller
{
    public function __construct(
        private CourseActivityRecorder $activities,
        private GroupDeliverableService $deliverables,
    ) {}

    public function store(Request $request, Group $group): RedirectResponse
    {
        $group->load('project');

        if (! $group->members()->where('users.id', $request->user()->id)->exists()) {
            abort(403);
        }

        $type = $group->project->deliverable_type ?? DeliverableType::None;
        $validated = $this->validateForType($request, $type);

        DB::transaction(function () use ($request, $group, $type, $validated) {
            $submission = $this->deliverables->lockCurrentForPost($group);

            $this->fillContent($submission, $group, $type, $request, $validated);

            $submission->status = SubmissionStatus::Submitted;
            $submission->submitted_by = $request->user()->id;
            $submission->submitted_at = now();
            $submission->save();

            $group->loadMissing('project.course');
            $this->activities->record(
                $request->user(),
                $group->project->course,
                CourseActivityAction::SubmittedDeliverable,
                $group->project->title,
            );
        });

        return back()->with('success', __('Livrable enregistré.'));
    }

    public function requestChange(Request $request, Group $group): RedirectResponse
    {
        $archived = $this->deliverables->requestChange($request->user(), $group);

        return back()->with(
            'success',
            $archived
                ? __('Le livrable a été archivé. Le groupe peut en déposer un nouveau.')
                : __('Votre demande de changement a été enregistrée.'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validateForType(Request $request, DeliverableType $type): array
    {
        $messages = [
            'file.required' => __('Déposez un fichier.'),
            'file.file' => __('Déposez un fichier valide.'),
            'file.image' => __('Le fichier doit être une image.'),
            'file.mimetypes' => __('Le fichier doit être une vidéo.'),
            'file.uploaded' => __('Le serveur a refusé le fichier avant l\'enregistrement. Sa limite d\'envoi est trop basse pour ce fichier.'),
            'file.max' => __('Le fichier dépasse la taille autorisée (:limit Mo).', [
                'limit' => UploadLimit::megabytes(),
            ]),
            'url.required' => __('Indiquez une adresse.'),
            'url.url' => __('Indiquez une adresse http ou https valide.'),
            'url.max' => __('Cette adresse est trop longue.'),
        ];

        $rules = match ($type) {
            DeliverableType::None => [],
            DeliverableType::Link => [
                'url' => ['required', 'string', 'max:2048', 'url:http,https'],
            ],
            DeliverableType::Youtube => [
                'url' => ['required', 'string', 'max:2048', 'url:http,https', new YoutubeUrl],
            ],
            DeliverableType::File => [
                'file' => ['required', 'file', 'max:'.$type->maxKilobytes()],
            ],
            DeliverableType::Image => [
                'file' => ['required', 'file', 'image', 'max:'.$type->maxKilobytes()],
            ],
            DeliverableType::Video => [
                'file' => ['required', 'file', 'mimetypes:video/*', 'max:'.$type->maxKilobytes()],
            ],
        };

        return $request->validate($rules, $messages);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function fillContent(
        Submission $submission,
        Group $group,
        DeliverableType $type,
        Request $request,
        array $validated,
    ): void {
        if ($type->storesFile()) {
            /** @var UploadedFile $file */
            $file = $request->file('file');
            $path = $file->store('submissions/'.$group->id, 'public');

            $submission->fill([
                'url' => null,
                'file_path' => $path,
                'original_name' => $this->originalName($file),
            ]);

            return;
        }

        $submission->fill([
            'url' => $type->storesUrl() ? $validated['url'] : null,
            'file_path' => null,
            'original_name' => null,
        ]);
    }

    private function originalName(UploadedFile $file): string
    {
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $name = trim($name);

        if ($name === '' || $name === '.' || $name === '..') {
            return 'fichier';
        }

        return mb_substr($name, 0, 255);
    }
}
