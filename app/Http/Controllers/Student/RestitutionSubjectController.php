<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\RestitutionPair;
use App\Services\RestitutionService;
use App\Services\SubjectFileStorage;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RestitutionSubjectController extends Controller
{
    public function __construct(
        private RestitutionService $restitutions,
        private SubjectFileStorage $files,
    ) {}

    public function download(Request $request, RestitutionPair $pair): StreamedResponse
    {
        $group = $this->restitutions->consultantSubjectFor($request->user(), $pair);

        return $this->files->download($group->subject_file_path, $group->subject_original_name);
    }
}
