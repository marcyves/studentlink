<?php

namespace App\Http\Controllers\Professor;

use App\Enums\SubjectMode;
use App\Enums\SubmissionStatus;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Project;
use App\Services\SubjectFileStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectSubjectController extends Controller
{
    public function __construct(private SubjectFileStorage $files) {}

    public function storeProjectSubject(Request $request, Project $project): RedirectResponse
    {
        $this->ensureOwner($request, $project);
        $this->ensureShared($project);

        $validated = $request->validate($this->files->rules(), $this->files->messages());
        $replaced = filled($project->subject_file_path);

        $this->files->swap(
            $validated['subject'],
            'subjects/projects/'.$project->id,
            $project->subject_file_path,
            function (array $stored) use ($project) {
                $project->update([
                    'subject_file_path' => $stored['path'],
                    'subject_original_name' => $stored['original_name'],
                ]);
            },
        );

        return back()->with('success', $replaced ? __('Sujet remplacé.') : __('Sujet déposé.'));
    }

    public function destroyProjectSubject(Request $request, Project $project): RedirectResponse
    {
        $this->ensureOwner($request, $project);
        $this->ensureShared($project);
        $this->confirm($request, __('Confirmez la suppression du sujet.'));

        $this->files->delete($project->subject_file_path);
        $project->update([
            'subject_file_path' => null,
            'subject_original_name' => null,
        ]);

        return back()->with('success', __('Sujet effacé.'));
    }

    public function downloadProjectSubject(Request $request, Project $project): StreamedResponse
    {
        $this->ensureOwner($request, $project);

        if ($project->subjectMode() !== SubjectMode::Shared) {
            abort(404);
        }

        return $this->files->download($project->subject_file_path, $project->subject_original_name);
    }

    public function storeGroup(Request $request, Project $project): RedirectResponse
    {
        $this->ensureOwner($request, $project);
        $this->ensurePerGroup($project);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('groups', 'name')->where(
                    fn ($query) => $query->where('project_id', $project->id),
                ),
            ],
        ], [
            'name.required' => __('Indiquez le nom du groupe.'),
            'name.unique' => __('Un groupe porte déjà ce nom sur ce projet.'),
        ]);

        DB::transaction(function () use ($request, $project, $validated) {
            $group = Group::create([
                'project_id' => $project->id,
                'created_by' => $request->user()->id,
                'name' => $validated['name'],
            ]);

            $group->submission()->create([
                'status' => SubmissionStatus::Pending,
            ]);
        });

        return back()->with('success', __('Groupe créé.'));
    }

    public function destroyGroup(Request $request, Project $project, Group $group): RedirectResponse
    {
        $this->ensureOwner($request, $project);
        $this->ensurePerGroup($project);
        $this->ensureGroup($project, $group);
        $this->confirm($request, __('Confirmez la suppression du groupe.'));

        $group->load(['submission', 'submissionArchives']);

        DB::transaction(function () use ($group) {
            $this->files->delete($group->subject_file_path);

            $paths = collect([$group->submission?->file_path])
                ->merge($group->submissionArchives->pluck('file_path'))
                ->filter();

            foreach ($paths as $path) {
                Storage::disk('public')->delete($path);
            }

            $group->delete();
        });

        return back()->with('success', __('Groupe effacé.'));
    }

    public function storeGroupSubject(Request $request, Project $project, Group $group): RedirectResponse
    {
        $this->ensureOwner($request, $project);
        $this->ensurePerGroup($project);
        $this->ensureGroup($project, $group);

        $validated = $request->validate($this->files->rules(), $this->files->messages());
        $replaced = filled($group->subject_file_path);

        $this->files->swap(
            $validated['subject'],
            'subjects/groups/'.$group->id,
            $group->subject_file_path,
            function (array $stored) use ($group) {
                $group->update([
                    'subject_file_path' => $stored['path'],
                    'subject_original_name' => $stored['original_name'],
                ]);
            },
        );

        return back()->with('success', $replaced ? __('Sujet remplacé.') : __('Sujet déposé.'));
    }

    public function destroyGroupSubject(Request $request, Project $project, Group $group): RedirectResponse
    {
        $this->ensureOwner($request, $project);
        $this->ensurePerGroup($project);
        $this->ensureGroup($project, $group);
        $this->confirm($request, __('Confirmez la suppression du sujet.'));

        $this->files->delete($group->subject_file_path);
        $group->update([
            'subject_file_path' => null,
            'subject_original_name' => null,
        ]);

        return back()->with('success', __('Sujet effacé.'));
    }

    public function downloadGroupSubject(Request $request, Project $project, Group $group): StreamedResponse
    {
        $this->ensureOwner($request, $project);
        $this->ensureGroup($project, $group);

        if ($project->subjectMode() !== SubjectMode::PerGroup) {
            abort(404);
        }

        return $this->files->download($group->subject_file_path, $group->subject_original_name);
    }

    private function ensureOwner(Request $request, Project $project): void
    {
        $project->loadMissing('course');

        if ($project->course->professor_id !== $request->user()->id) {
            abort(403);
        }
    }

    private function ensureGroup(Project $project, Group $group): void
    {
        if ($group->project_id !== $project->id) {
            abort(404);
        }
    }

    private function ensureShared(Project $project): void
    {
        if ($project->subjectMode() === SubjectMode::Shared) {
            return;
        }

        throw ValidationException::withMessages([
            'subject' => __('Déposez le sujet sur chaque groupe, pas sur le projet.'),
        ]);
    }

    private function ensurePerGroup(Project $project): void
    {
        if ($project->subjectMode() === SubjectMode::PerGroup) {
            return;
        }

        abort(403, __('Les étudiants créent eux-mêmes les groupes de ce projet.'));
    }

    private function confirm(Request $request, string $message): void
    {
        $request->validate([
            'confirm' => ['accepted'],
        ], [
            'confirm.accepted' => $message,
        ]);
    }
}
