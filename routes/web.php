<?php

use App\Enums\InterfaceLocale;
use App\Http\Controllers\Admin\AccessRequestController as AdminAccessRequestController;
use App\Http\Controllers\Admin\ConnectionStatisticsController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\SettingsController as AdminSettingsController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeliverableDownloadController;
use App\Http\Controllers\GuestLocaleController;
use App\Http\Controllers\Professor\CourseActivityController;
use App\Http\Controllers\Professor\CourseController as ProfessorCourseController;
use App\Http\Controllers\Professor\CourseStudentsController;
use App\Http\Controllers\Professor\GradeExportController;
use App\Http\Controllers\Professor\LocaleController as ProfessorLocaleController;
use App\Http\Controllers\Professor\ProjectController as ProfessorProjectController;
use App\Http\Controllers\Professor\ProjectSubjectController as ProfessorProjectSubjectController;
use App\Http\Controllers\Professor\RestitutionController as ProfessorRestitutionController;
use App\Http\Controllers\Professor\RubricController as ProfessorRubricController;
use App\Http\Controllers\ProfessorAccessRequestController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Student\DashboardController as StudentDashboardController;
use App\Http\Controllers\Student\GroupChatController;
use App\Http\Controllers\Student\PeerEvaluationController;
use App\Http\Controllers\Student\RestitutionSubjectController;
use App\Http\Controllers\Student\SubmissionController as StudentSubmissionController;
use App\Services\EmailDomainService;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('dashboard')
        : Inertia::render('Welcome', [
            'canLogin' => Route::has('login'),
            'canRegister' => Route::has('register'),
            'registrationHint' => app(EmailDomainService::class)->registrationHint(),
            'locales' => InterfaceLocale::options(),
        ]);
});

Route::patch('/locale', [GuestLocaleController::class, 'update'])
    ->middleware('guest')
    ->name('locale.update');

Route::post('/professor-access', [ProfessorAccessRequestController::class, 'store'])
    ->name('professor-access.store');

Route::get('/dashboard', DashboardController::class)
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::get('/groups/{group}/deliverable', DeliverableDownloadController::class)
    ->middleware(['auth', 'verified'])
    ->name('groups.deliverable');

Route::middleware(['auth', 'verified', 'student'])->prefix('student')->name('student.')->group(function () {
    Route::post('/courses/join', [StudentDashboardController::class, 'joinCourse'])->name('courses.join');
    Route::get('/groups', [StudentDashboardController::class, 'groups'])->name('groups.index');
    Route::post('/groups', [StudentDashboardController::class, 'storeGroup'])->name('groups.store');
    Route::post('/groups/join', [StudentDashboardController::class, 'joinGroup'])->name('groups.join');
    Route::post('/groups/assigned', [StudentDashboardController::class, 'joinAssignedGroup'])->name('groups.join-assigned');
    Route::get('/groups/{group}/subject', [StudentDashboardController::class, 'downloadSubject'])->name('groups.subject');
    Route::post('/groups/{group}/leave', [StudentDashboardController::class, 'leaveGroup'])->name('groups.leave');
    Route::post('/groups/{group}/submission', [StudentSubmissionController::class, 'store'])
        ->name('groups.submission.store');
    Route::post('/groups/{group}/submission/change-request', [StudentSubmissionController::class, 'requestChange'])
        ->name('groups.submission.change-request');
    Route::get('/restitutions/{pair}/subject', [RestitutionSubjectController::class, 'download'])
        ->name('restitutions.subject');
    Route::get('/evaluations', [PeerEvaluationController::class, 'index'])->name('evaluations.index');
    Route::get('/evaluations/{evaluation}', [PeerEvaluationController::class, 'show'])->name('evaluations.show');
    Route::put('/evaluations/{evaluation}', [PeerEvaluationController::class, 'update'])->name('evaluations.update');
    Route::get('/chat', [GroupChatController::class, 'index'])->name('chat.index');
    Route::get('/chat/{group}/messages', [GroupChatController::class, 'poll'])->name('chat.messages');
    Route::get('/chat/{group}', [GroupChatController::class, 'show'])->name('chat.show');
    Route::post('/chat/{group}', [GroupChatController::class, 'store'])->name('chat.store');
});

Route::middleware(['auth', 'verified', 'professor'])->prefix('professor')->name('professor.')->group(function () {
    Route::patch('/locale', [ProfessorLocaleController::class, 'update'])->name('locale.update');
    Route::get('/courses/{course}/activity', [CourseActivityController::class, 'show'])->name('courses.activity');
    Route::get('/courses/{course}/students', [CourseStudentsController::class, 'show'])->name('courses.students');
    Route::post('/courses/{course}/students/{student}/redo', [CourseStudentsController::class, 'authorizeRedo'])
        ->name('courses.students.redo');
    Route::delete('/courses/{course}/students/{student}', [CourseStudentsController::class, 'destroy'])->name('courses.students.destroy');
    Route::post('/courses/{course}/messages', [CourseStudentsController::class, 'store'])->name('courses.messages.store');
    Route::post('/courses', [ProfessorCourseController::class, 'store'])->name('courses.store');
    Route::put('/courses/{course}', [ProfessorCourseController::class, 'update'])->name('courses.update');
    Route::delete('/courses/{course}', [ProfessorCourseController::class, 'destroy'])->name('courses.destroy');
    Route::put('/courses/{course}/domains', [ProfessorCourseController::class, 'updateDomains'])
        ->name('courses.domains.update');
    Route::post('/courses/{course}/projects', [ProfessorProjectController::class, 'store'])
        ->name('courses.projects.store');
    Route::put('/projects/{project}', [ProfessorProjectController::class, 'update'])->name('projects.update');
    Route::delete('/projects/{project}', [ProfessorProjectController::class, 'destroy'])->name('projects.destroy');
    Route::put('/projects/{project}/deliverable', [ProfessorProjectController::class, 'updateDeliverable'])
        ->name('projects.deliverable.update');
    Route::post('/projects/{project}/subject', [ProfessorProjectSubjectController::class, 'storeProjectSubject'])
        ->name('projects.subject.store');
    Route::delete('/projects/{project}/subject', [ProfessorProjectSubjectController::class, 'destroyProjectSubject'])
        ->name('projects.subject.destroy');
    Route::get('/projects/{project}/subject', [ProfessorProjectSubjectController::class, 'downloadProjectSubject'])
        ->name('projects.subject.download');
    Route::post('/projects/{project}/subjects', [ProfessorProjectSubjectController::class, 'storeSharedSubjects'])
        ->name('projects.subjects.store');
    Route::post('/projects/{project}/groups', [ProfessorProjectSubjectController::class, 'storeGroup'])
        ->name('projects.groups.store');
    Route::delete('/projects/{project}/groups/{group}', [ProfessorProjectSubjectController::class, 'destroyGroup'])
        ->name('projects.groups.destroy');
    Route::post('/projects/{project}/groups/{group}/subject', [ProfessorProjectSubjectController::class, 'storeGroupSubject'])
        ->name('projects.groups.subject.store');
    Route::delete('/projects/{project}/groups/{group}/subject', [ProfessorProjectSubjectController::class, 'destroyGroupSubject'])
        ->name('projects.groups.subject.destroy');
    Route::get('/projects/{project}/groups/{group}/subject', [ProfessorProjectSubjectController::class, 'downloadGroupSubject'])
        ->name('projects.groups.subject.download');
    Route::get('/projects/{project}/restitution', [ProfessorRestitutionController::class, 'edit'])
        ->name('restitutions.edit');
    Route::put('/projects/{project}/restitution', [ProfessorRestitutionController::class, 'update'])
        ->name('restitutions.update');
    Route::post('/projects/{project}/restitution/launch', [ProfessorRestitutionController::class, 'launch'])
        ->name('restitutions.launch');
    Route::get('/projects/{project}/rubric', [ProfessorRubricController::class, 'edit'])->name('rubrics.edit');
    Route::put('/projects/{project}/rubric', [ProfessorRubricController::class, 'update'])->name('rubrics.update');
    Route::get('/projects/{project}/export', GradeExportController::class)->name('grades.export');
});

Route::middleware(['auth', 'verified', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [AdminDashboardController::class, 'index'])->name('dashboard');
    Route::get('/connections', [ConnectionStatisticsController::class, 'index'])->name('connections.index');
    Route::get('/settings', [AdminSettingsController::class, 'edit'])->name('settings.edit');
    Route::patch('/settings', [AdminSettingsController::class, 'update'])->name('settings.update');
    Route::post('/access-requests/{accessRequest}/accept', [AdminAccessRequestController::class, 'accept'])
        ->name('access-requests.accept');
    Route::post('/access-requests/{accessRequest}/reject', [AdminAccessRequestController::class, 'reject'])
        ->name('access-requests.reject');
    Route::get('/access-requests', fn () => redirect()->route('admin.dashboard'));
});

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
