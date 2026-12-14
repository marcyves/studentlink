<?php

namespace App\Http\Controllers\Professor;

use App\Enums\DeliverableType;
use App\Enums\SubjectMode;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Project;
use App\Models\Submission;
use App\Models\SubmissionArchive;
use App\Services\SharedSubjectGroups;
use App\Services\SubjectFileStorage;
use App\Support\HtmlDescription;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProjectController extends Controller
{
    public function store(Request $request, Course $course, SubjectFileStorage $files, SharedSubjectGroups $shared): RedirectResponse
    {
        if ($course->professor_id !== $request->user()->id) {
            abort(403);
        }

        $mode = SubjectMode::tryFrom((string) $request->input('subject_mode', '')) ?? SubjectMode::Shared;

        if ($mode === SubjectMode::PerGroup && $request->hasFile('subject')) {
            throw ValidationException::withMessages([
                'subject' => __('Déposez les fichiers de sujet : chaque fichier est partagé par le nombre de groupes indiqué.'),
            ]);
        }

        $rules = [
            ...$this->projectRules(),
            'subject_mode' => ['nullable', Rule::enum(SubjectMode::class)],
        ];

        if ($mode === SubjectMode::PerGroup) {
            $rules = [...$rules, ...$shared->rules(includeCount: true)];
        } else {
            $rules = [...$rules, ...$files->rules(required: false)];
        }

        $validated = $request->validate($rules, [
            ...$this->projectMessages(),
            ...$files->messages(),
            ...$shared->messages(),
        ]);

        $storedPaths = [];

        try {
            $created = DB::transaction(function () use ($course, $files, $mode, $request, $shared, $validated, &$storedPaths) {
                $perSubject = $mode === SubjectMode::PerGroup
                    ? (int) $validated['groups_per_subject']
                    : null;

                $project = $course->projects()->create([
                    'title' => $validated['title'],
                    'description' => HtmlDescription::sanitize($validated['description'] ?? null),
                    'deliverable_type' => $validated['deliverable_type'],
                    'subject_mode' => $mode,
                    'groups_per_subject' => $perSubject,
                    'starts_at' => $validated['starts_at'],
                    'ends_at' => $validated['ends_at'],
                ]);

                if ($mode === SubjectMode::Shared && $request->hasFile('subject')) {
                    $files->swap(
                        $request->file('subject'),
                        'subjects/projects/'.$project->id,
                        null,
                        function (array $stored) use ($project) {
                            $project->update([
                                'subject_file_path' => $stored['path'],
                                'subject_original_name' => $stored['original_name'],
                            ]);
                        },
                    );

                    return ['groups' => 0, 'per' => 0];
                }

                if ($mode !== SubjectMode::PerGroup || $perSubject === null) {
                    return ['groups' => 0, 'per' => 0];
                }

                $uploads = $request->file('subjects', []);
                $uploads = is_array($uploads) ? $uploads : [$uploads];
                $groups = $shared->create($project, $request->user(), $perSubject, $uploads, $storedPaths);

                if ($groups < 1) {
                    throw ValidationException::withMessages([
                        'subjects' => __('Déposez au moins un fichier de sujet.'),
                    ]);
                }

                return [
                    'groups' => $groups,
                    'per' => $perSubject,
                ];
            });
        } catch (Throwable $exception) {
            foreach ($storedPaths as $path) {
                $files->delete($path);
            }

            throw $exception;
        }

        $message = $mode === SubjectMode::PerGroup
            ? $shared->createdMessage($created['groups'], $created['per'], withProject: true)
            : __('Projet créé.');

        return redirect()
            ->route('dashboard')
            ->with('success', $message);
    }

    public function update(Request $request, Project $project): RedirectResponse
    {
        $this->ensureOwner($request, $project);

        $validated = $request->validate(
            $this->projectRules(),
            $this->projectMessages(),
        );

        $project->update([
            'title' => $validated['title'],
            'description' => HtmlDescription::sanitize($validated['description'] ?? null),
            'deliverable_type' => $validated['deliverable_type'],
            'starts_at' => $validated['starts_at'],
            'ends_at' => $validated['ends_at'],
        ]);

        return back()->with('success', __('Projet mis à jour.'));
    }

    public function destroy(Request $request, Project $project, SubjectFileStorage $files): RedirectResponse
    {
        $this->ensureOwner($request, $project);

        $hasGroups = $project->groups()->exists();

        if ($hasGroups) {
            $request->validate([
                'purge' => ['accepted'],
            ], [
                'purge.accepted' => __('Confirmez la suppression du projet et de ses livrables.'),
            ]);
        }

        DB::transaction(function () use ($files, $project) {
            $this->deleteDeliverableFiles($project);
            $files->delete($project->subject_file_path);
            $project->groups()->pluck('subject_file_path')->each(
                fn (?string $path) => $files->delete($path),
            );
            $project->delete();
        });

        return back()->with(
            'success',
            $hasGroups ? __('Projet et livrables effacés.') : __('Projet effacé.'),
        );
    }

    public function updateDeliverable(Request $request, Project $project): RedirectResponse
    {
        $project->loadMissing('course');

        if ($project->course->professor_id !== $request->user()->id) {
            abort(403);
        }

        $validated = $request->validate([
            'deliverable_type' => ['required', Rule::enum(DeliverableType::class)],
        ], [
            'deliverable_type.required' => __('Choisissez un type de livrable.'),
        ]);

        $project->update([
            'deliverable_type' => $validated['deliverable_type'],
        ]);

        return back()->with('success', __('Type de livrable mis à jour.'));
    }

    private function ensureOwner(Request $request, Project $project): void
    {
        $project->loadMissing('course');

        if ($project->course->professor_id !== $request->user()->id) {
            abort(403);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function projectRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:20000'],
            'deliverable_type' => ['required', Rule::enum(DeliverableType::class)],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after_or_equal:starts_at'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function projectMessages(): array
    {
        return [
            'deliverable_type.required' => __('Choisissez un type de livrable.'),
        ];
    }

    private function deleteDeliverableFiles(Project $project): void
    {
        $paths = Submission::query()
            ->whereHas('group', fn ($query) => $query->where('project_id', $project->id))
            ->whereNotNull('file_path')
            ->pluck('file_path')
            ->merge(
                SubmissionArchive::query()
                    ->whereHas('group', fn ($query) => $query->where('project_id', $project->id))
                    ->whereNotNull('file_path')
                    ->pluck('file_path'),
            );

        foreach ($paths as $path) {
            Storage::disk('public')->delete($path);
        }
    }
}
