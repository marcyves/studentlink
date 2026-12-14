<?php

namespace App\Services;

use App\Enums\SubmissionStatus;
use App\Models\Group;
use App\Models\Project;
use App\Models\User;
use App\Support\UploadLimit;
use Illuminate\Http\UploadedFile;

class SharedSubjectGroups
{
    public const MAX_PER_SUBJECT = 20;

    public const MAX_FILES = 20;

    public function __construct(private SubjectFileStorage $files) {}

    /**
     * @param  list<UploadedFile>  $uploads
     * @param  list<string>  $storedPaths
     */
    public function create(Project $project, User $professor, int $perSubject, array $uploads, array &$storedPaths): int
    {
        $taken = $project->groups()
            ->pluck('name')
            ->map(fn (string $name) => mb_strtolower($name))
            ->all();
        $created = 0;

        foreach (array_values($uploads) as $upload) {
            $stored = $this->files->store($upload, 'subjects/projects/'.$project->id);
            $storedPaths[] = $stored['path'];
            $stem = $this->claimStem($this->stem($stored['original_name']), $perSubject, $taken);

            for ($index = 1; $index <= $perSubject; $index++) {
                $name = $perSubject === 1 ? $stem : $stem.' '.$index;
                $taken[] = mb_strtolower($name);

                $group = Group::create([
                    'project_id' => $project->id,
                    'created_by' => $professor->id,
                    'name' => $name,
                    'subject_file_path' => $stored['path'],
                    'subject_original_name' => $stored['original_name'],
                ]);
                $group->submission()->create([
                    'status' => SubmissionStatus::Pending,
                ]);
                $created++;
            }
        }

        return $created;
    }

    public function createdMessage(int $groups, int $perSubject, bool $withProject = false): string
    {
        if ($groups === 1) {
            $detail = __('1 groupe a été créé avec ce sujet.');
        } elseif ($perSubject === 1) {
            $detail = __(':count groupes ont été créés. Chaque sujet est utilisé par un seul groupe.', [
                'count' => $groups,
            ]);
        } else {
            $detail = __(':count groupes ont été créés. Chaque sujet est partagé par :per groupes.', [
                'count' => $groups,
                'per' => $perSubject,
            ]);
        }

        if (! $withProject) {
            return $detail;
        }

        return __('Projet créé.').' '.$detail;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(bool $includeCount): array
    {
        $rules = [
            'subjects' => ['required', 'array', 'min:1', 'max:'.self::MAX_FILES],
            'subjects.*' => ['file', 'max:'.UploadLimit::kilobytes()],
        ];

        if ($includeCount) {
            $rules['groups_per_subject'] = ['required', 'integer', 'min:1', 'max:'.self::MAX_PER_SUBJECT];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'groups_per_subject.required' => __('Indiquez combien de groupes partagent chaque sujet.'),
            'groups_per_subject.integer' => __('Indiquez un nombre entier de groupes par sujet.'),
            'groups_per_subject.min' => __('Au moins un groupe partage chaque sujet.'),
            'groups_per_subject.max' => __('Vingt groupes par sujet au maximum.'),
            'subjects.required' => __('Déposez au moins un fichier de sujet.'),
            'subjects.array' => __('Déposez les fichiers de sujet.'),
            'subjects.min' => __('Déposez au moins un fichier de sujet.'),
            'subjects.max' => __('Vingt fichiers de sujet au maximum.'),
            'subjects.*.file' => __('Déposez un fichier de sujet valide.'),
            'subjects.*.uploaded' => __('Le serveur a refusé le fichier de sujet avant l\'enregistrement. Sa limite d\'envoi est trop basse pour ce fichier.'),
            'subjects.*.max' => __('Le fichier de sujet dépasse la taille autorisée (:limit Mo).', [
                'limit' => UploadLimit::megabytes(),
            ]),
        ];
    }

    /**
     * @param  list<string>  $takenLower
     */
    private function claimStem(string $stem, int $perSubject, array $takenLower): string
    {
        $candidate = $stem;
        $suffix = 2;

        while ($this->stemTaken($candidate, $perSubject, $takenLower)) {
            $candidate = $stem.' ('.$suffix.')';
            $suffix++;
        }

        return $candidate;
    }

    /**
     * @param  list<string>  $takenLower
     */
    private function stemTaken(string $stem, int $perSubject, array $takenLower): bool
    {
        if ($perSubject === 1) {
            return in_array(mb_strtolower($stem), $takenLower, true);
        }

        for ($index = 1; $index <= $perSubject; $index++) {
            if (in_array(mb_strtolower($stem.' '.$index), $takenLower, true)) {
                return true;
            }
        }

        return false;
    }

    private function stem(string $original): string
    {
        $name = basename(str_replace('\\', '/', $original));
        $dot = mb_strrpos($name, '.');

        if ($dot !== false && $dot > 0) {
            $name = mb_substr($name, 0, $dot);
        }

        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        if ($name === '' || $name === '.' || $name === '..') {
            return 'Sujet';
        }

        return mb_substr($name, 0, 180);
    }
}
