<?php

namespace App\Http\Controllers\Professor;

use App\Enums\SubjectMode;
use App\Enums\SubmissionStatus;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Project;
use App\Models\RestitutionPlan;
use App\Services\SharedSubjectGroups;
use App\Services\SubjectFileStorage;
use App\Support\UploadLimit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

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

    public function storeSharedSubjects(Request $request, Project $project, SharedSubjectGroups $shared): RedirectResponse
    {
        $this->ensureOwner($request, $project);
        $this->ensurePerGroup($project);

        $storedCount = $project->groups_per_subject;
        $validated = $request->validate(
            $shared->rules(includeCount: $storedCount === null),
            $shared->messages(),
        );
        $perSubject = $storedCount ?? (int) $validated['groups_per_subject'];
        $storedPaths = [];

        try {
            $created = DB::transaction(function () use ($perSubject, $project, $request, $shared, $storedCount, &$storedPaths) {
                if ($storedCount === null) {
                    $project->update(['groups_per_subject' => $perSubject]);
                }

                $uploads = $request->file('subjects', []);
                $uploads = is_array($uploads) ? $uploads : [$uploads];
                $created = $shared->create($project, $request->user(), $perSubject, $uploads, $storedPaths);

                if ($created < 1) {
                    throw ValidationException::withMessages([
                        'subjects' => __('Déposez au moins un fichier de sujet.'),
                    ]);
                }

                return $created;
            });
        } catch (Throwable $exception) {
            foreach ($storedPaths as $path) {
                $this->files->delete($path);
            }

            throw $exception;
        }

        return back()->with('success', $shared->createdMessage($created, $perSubject));
    }

    public function storeGroup(Request $request, Project $project): RedirectResponse
    {
        $this->ensureOwner($request, $project);

        $perGroup = $project->subjectMode() === SubjectMode::PerGroup;
        $validator = Validator::make(
            $request->all(),
            $this->newGroupRules($project, $perGroup),
            $this->newGroupMessages(),
        );

        if ($validator->fails()) {
            return $this->rejectNewGroup($project, $validator->errors()->toArray());
        }

        $validated = $validator->validated();
        $existing = null;
        $upload = null;

        if ($perGroup) {
            try {
                [$existing, $upload] = $this->resolveNewGroupSubject($request, $project, $validated);
            } catch (ValidationException $exception) {
                return $this->rejectNewGroup($project, $exception->errors());
            }
        }

        $storedPath = null;

        try {
            $group = DB::transaction(function () use ($existing, $project, $request, $upload, &$storedPath, $validated) {
                $subjectPath = null;
                $subjectName = null;

                if ($existing instanceof Group) {
                    $subjectPath = $existing->subject_file_path;
                    $subjectName = $existing->subject_original_name;
                } elseif ($upload instanceof UploadedFile) {
                    $stored = $this->files->store($upload, 'subjects/projects/'.$project->id);
                    $storedPath = $stored['path'];
                    $subjectPath = $stored['path'];
                    $subjectName = $stored['original_name'];
                }

                $group = Group::create([
                    'project_id' => $project->id,
                    'created_by' => $request->user()->id,
                    'name' => $validated['name'],
                    'subject_file_path' => $subjectPath,
                    'subject_original_name' => $subjectName,
                ]);

                $group->submission()->create([
                    'status' => SubmissionStatus::Pending,
                ]);

                return $group;
            });
        } catch (Throwable $exception) {
            $this->files->delete($storedPath);

            throw $exception;
        }

        return back()->with(
            'success',
            __('Groupe créé. Code : :code', ['code' => $group->invite_code]),
        );
    }

    public function destroyGroup(Request $request, Project $project, Group $group): RedirectResponse
    {
        $this->ensureOwner($request, $project);
        $this->ensureGroup($project, $group);
        $this->ensureProfessorMayRemoveGroup($request, $project, $group);
        $this->confirm($request, __('Confirmez la suppression du groupe.'));
        $this->ensureRestitutionUnlocked($project, [$group], 'confirm');

        $group->load(['submission', 'submissionArchives']);
        $subjectPath = $group->subject_file_path;

        DB::transaction(function () use ($group, $project, $subjectPath) {
            $paths = collect([$group->submission?->file_path])
                ->merge($group->submissionArchives->pluck('file_path'))
                ->filter();

            foreach ($paths as $path) {
                Storage::disk('public')->delete($path);
            }

            $group->delete();

            $stillShared = filled($subjectPath) && $project->groups()
                ->where('subject_file_path', $subjectPath)
                ->exists();

            if (! $stillShared) {
                $this->files->delete($subjectPath);
            }
        });

        return back()->with('success', __('Groupe effacé.'));
    }

    public function storeGroupSubject(Request $request, Project $project, Group $group): RedirectResponse
    {
        $this->ensureOwner($request, $project);
        $this->ensurePerGroup($project);
        $this->ensureGroup($project, $group);

        $validated = $request->validate($this->files->rules(), $this->files->messages());
        $previous = $group->subject_file_path;
        $targets = filled($previous)
            ? $project->groups()->where('subject_file_path', $previous)->get()
            : collect([$group]);
        $this->ensureRestitutionUnlocked($project, $targets, 'subject');
        $replaced = filled($previous);

        $this->files->swap(
            $validated['subject'],
            'subjects/projects/'.$project->id,
            $previous,
            function (array $stored) use ($targets) {
                foreach ($targets as $target) {
                    $target->update([
                        'subject_file_path' => $stored['path'],
                        'subject_original_name' => $stored['original_name'],
                    ]);
                }
            },
        );

        $count = $targets->count();

        if ($count > 1) {
            return back()->with('success', __('Sujet remplacé pour :count groupes.', ['count' => $count]));
        }

        return back()->with('success', $replaced ? __('Sujet remplacé.') : __('Sujet déposé.'));
    }

    public function destroyGroupSubject(Request $request, Project $project, Group $group): RedirectResponse
    {
        $this->ensureOwner($request, $project);
        $this->ensurePerGroup($project);
        $this->ensureGroup($project, $group);
        $this->confirm($request, __('Confirmez la suppression du sujet.'));

        $path = $group->subject_file_path;
        $targets = filled($path)
            ? $project->groups()->where('subject_file_path', $path)->get()
            : collect([$group]);
        $this->ensureRestitutionUnlocked($project, $targets, 'subject');

        foreach ($targets as $target) {
            $target->update([
                'subject_file_path' => null,
                'subject_original_name' => null,
            ]);
        }

        $this->files->delete($path);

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

    private function ensureProfessorMayRemoveGroup(Request $request, Project $project, Group $group): void
    {
        if ($project->subjectMode() === SubjectMode::PerGroup) {
            return;
        }

        if ($group->created_by === $request->user()->id) {
            return;
        }

        abort(403, __('Les étudiants créent eux-mêmes les groupes de ce projet.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function newGroupRules(Project $project, bool $perGroup): array
    {
        $rules = [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('groups', 'name')->where(
                    fn ($query) => $query->where('project_id', $project->id),
                ),
            ],
        ];

        if ($perGroup) {
            $rules['subject'] = ['nullable', 'file', 'max:'.UploadLimit::kilobytes()];
            $rules['existing_group_id'] = ['nullable', 'integer'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    private function newGroupMessages(): array
    {
        return [
            'name.required' => __('Indiquez le nom du groupe.'),
            'name.unique' => __('Un groupe porte déjà ce nom sur ce projet.'),
            ...$this->files->messages(),
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{0: ?Group, 1: ?UploadedFile}
     */
    private function resolveNewGroupSubject(Request $request, Project $project, array $validated): array
    {
        $upload = $request->file('subject');
        $existingId = $validated['existing_group_id'] ?? null;
        $hasExisting = $existingId !== null;

        if ($upload instanceof UploadedFile && $hasExisting) {
            throw ValidationException::withMessages([
                'subject' => __('Indiquez un seul sujet : un nouveau fichier, ou un sujet déjà utilisé.'),
            ]);
        }

        if (! $upload instanceof UploadedFile && ! $hasExisting) {
            throw ValidationException::withMessages([
                'subject' => __('Déposez un fichier ou choisissez un sujet déjà utilisé.'),
            ]);
        }

        if (! $hasExisting) {
            return [null, $upload];
        }

        $existing = Group::query()->find($existingId);

        if (! $existing instanceof Group || $existing->project_id !== $project->id) {
            throw ValidationException::withMessages([
                'existing_group_id' => __('Choisissez un sujet de ce projet.'),
            ]);
        }

        if (! filled($existing->subject_file_path)) {
            throw ValidationException::withMessages([
                'existing_group_id' => __("Ce groupe n'a pas de fichier de sujet."),
            ]);
        }

        return [$existing, null];
    }

    /**
     * @param  array<string, array<int, string>|string>  $errors
     */
    private function rejectNewGroup(Project $project, array $errors): RedirectResponse
    {
        return back()
            ->withErrors($errors)
            ->withInput()
            ->with('add_group_project_id', $project->id);
    }

    /**
     * @param  iterable<Group>  $groups
     */
    private function ensureRestitutionUnlocked(Project $project, iterable $groups, string $errorKey): void
    {
        $ids = collect($groups)->map(fn (Group $group) => $group->id);

        if (! RestitutionPlan::locksAny($project, $ids)) {
            return;
        }

        throw ValidationException::withMessages([
            $errorKey => $errorKey === 'confirm'
                ? __('Ce groupe est dans une restitution lancée. Il ne peut plus être effacé.')
                : __('Ce sujet est lié à une restitution lancée. Il ne peut plus être modifié.'),
        ]);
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
