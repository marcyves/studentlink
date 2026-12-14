<?php

namespace App\Services;

use App\Support\UploadLimit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class SubjectFileStorage
{
    /**
     * @return array{path: string, original_name: string}
     */
    public function store(UploadedFile $file, string $directory): array
    {
        return [
            'path' => $file->store($directory, 'local'),
            'original_name' => $this->originalName($file),
        ];
    }

    /**
     * Store the new file, persist it, then drop the previous one.
     *
     * @param  callable(array{path: string, original_name: string}): void  $persist
     */
    public function swap(UploadedFile $file, string $directory, ?string $previousPath, callable $persist): void
    {
        $stored = $this->store($file, $directory);

        try {
            $persist($stored);
        } catch (Throwable $exception) {
            $this->delete($stored['path']);

            throw $exception;
        }

        if ($previousPath !== null && $previousPath !== '' && $previousPath !== $stored['path']) {
            $this->delete($previousPath);
        }
    }

    public function delete(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        Storage::disk('local')->delete($path);
    }

    public function download(?string $path, ?string $name): StreamedResponse
    {
        if ($path === null || $path === '' || ! Storage::disk('local')->exists($path)) {
            abort(404);
        }

        return Storage::disk('local')->download($path, $this->downloadName($name));
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(bool $required = true): array
    {
        return [
            'subject' => [
                $required ? 'required' : 'nullable',
                'file',
                'max:'.UploadLimit::kilobytes(),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'subject.required' => __('Déposez un fichier de sujet.'),
            'subject.file' => __('Déposez un fichier de sujet valide.'),
            'subject.uploaded' => __('Le serveur a refusé le fichier de sujet avant l\'enregistrement. Sa limite d\'envoi est trop basse pour ce fichier.'),
            'subject.max' => __('Le fichier de sujet dépasse la taille autorisée (:limit Mo).', [
                'limit' => UploadLimit::megabytes(),
            ]),
        ];
    }

    private function originalName(UploadedFile $file): string
    {
        return $this->downloadName($file->getClientOriginalName());
    }

    private function downloadName(?string $name): string
    {
        $name = basename(str_replace('\\', '/', (string) $name));
        $name = trim($name);

        if ($name === '' || $name === '.' || $name === '..') {
            return 'sujet';
        }

        return mb_substr($name, 0, 255);
    }
}
