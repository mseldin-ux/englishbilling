<?php

use App\Billing\BillingTables;
use App\Http\Controllers\BillingRecordController;
use App\Http\Controllers\CourseCompletionController;
use App\Http\Controllers\CourseCompletionPortalController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DocumentTemplateController;
use App\Http\Controllers\EducationController;
use App\Http\Controllers\EmailTemplateController;
use App\Http\Controllers\EnrollmentController;
use App\Http\Controllers\FacultyController;
use App\Http\Controllers\FacultyDirectoryController;
use App\Http\Controllers\FacultyOnboardingFormController;
use App\Http\Controllers\FacultyOnboardingReviewController;
use App\Http\Controllers\FacultyOnboardingSettingsController;
use App\Http\Controllers\FacultyOnboardingSetupController;
use App\Http\Controllers\FacultyPortalController;
use App\Http\Controllers\FacultyReferralController;
use App\Http\Controllers\FacultySetReplacementController;
use App\Http\Controllers\FacultyThirdPartyController;
use App\Http\Controllers\FacultyThirdPartyPortalController;
use App\Http\Controllers\FinalGradesController;
use App\Http\Controllers\FormsController;
use App\Http\Controllers\InvoiceTemplateController;
use App\Http\Controllers\LockController;
use App\Http\Controllers\PaymentPlanController;
use App\Http\Controllers\ProgramController;
use App\Http\Controllers\RecordsController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\StudentHistoryController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UtilitiesController;
use App\Http\Controllers\WorkflowController;
use App\Http\Controllers\WorkflowSettingsController;
use App\Http\Middleware\SecureFacultyPortal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [SessionController::class, 'create'])->name('login');
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:6,1');
});

// Adult Learner portal: no login; the link token identifies the invitation.
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/course-completion/{token}', [CourseCompletionPortalController::class, 'show'])->name('portal.completion.show');
    Route::post('/course-completion/{token}', [CourseCompletionPortalController::class, 'store'])->name('portal.completion.store');
});

Route::middleware([SecureFacultyPortal::class, 'throttle:30,1'])->group(function () {
    Route::get('/faculty-documents/{token}', [FacultyPortalController::class, 'show'])->name('faculty.portal.show');
    Route::post('/faculty-documents/{token}/{type}', [FacultyPortalController::class, 'store'])
        ->whereNumber('type')->name('faculty.portal.upload');
    Route::post('/faculty-documents/{token}/onboarding/{type}', [FacultyOnboardingFormController::class, 'store'])
        ->whereNumber('type')->name('faculty.portal.onboarding-form');
    Route::get('/faculty-documents/{token}/onboarding-download/{kind}', [FacultyOnboardingSetupController::class, 'download'])
        ->name('faculty.portal.onboarding-download');
    Route::post('/faculty-documents/{token}/requests/{thirdPartyRequest}/invitations', [FacultyThirdPartyController::class, 'addFromFaculty'])->name('faculty.third-party.invite');
    Route::post('/faculty-documents/{token}/invitations/{invitation}/replace', [FacultyThirdPartyController::class, 'replaceFromFaculty'])->name('faculty.third-party.replace');
    Route::get('/faculty-third-party/{token}', [FacultyThirdPartyPortalController::class, 'show'])->name('faculty.third-party.portal');
    Route::post('/faculty-third-party/{token}', [FacultyThirdPartyPortalController::class, 'store'])->name('faculty.third-party.submit');
    Route::post('/faculty-third-party/{token}/draft', [FacultyThirdPartyPortalController::class, 'saveDraft'])->name('faculty.third-party.draft');
});

Route::middleware(['auth', 'user-access', 'staff-session'])->group(function () {
    Route::get('/', function (Request $request) {
        if ($request->user()->canUseEducationWorkspace()) {
            return view('education.home');
        }
        if (! $request->user()->canUseRecordsWorkspace()) {
            return redirect()->route('forms.index');
        }
        if (! $request->user()->canAccessBilling()) {
            return redirect()->route('workspace.index');
        }
        if (! $request->user()->is_admin) {
            return redirect()->route('students.index');
        }
        $counts = [];
        foreach (array_keys(BillingTables::MONEY) as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return view('home', ['counts' => $counts]);
    })->name('home');
    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');
    Route::get('/faculty-directory', [FacultyDirectoryController::class, 'index'])->name('faculty-directory.index');
    Route::get('/faculty-directory/create', [FacultyDirectoryController::class, 'create'])->name('faculty-directory.create');
    Route::post('/faculty-directory', [FacultyDirectoryController::class, 'store'])->name('faculty-directory.store');
    Route::get('/faculty-directory/reviews', [FacultyDirectoryController::class, 'reviews'])->name('faculty-directory.reviews');
    Route::get('/faculty-directory/reviews/{source}', [FacultyDirectoryController::class, 'review'])->name('faculty-directory.review');
    Route::post('/faculty-directory/reviews/{source}', [FacultyDirectoryController::class, 'resolve'])->name('faculty-directory.resolve');
    Route::post('/faculty-directory/{id}/restore', [FacultyDirectoryController::class, 'restore'])->name('faculty-directory.restore');
    Route::get('/faculty-directory/{person}/edit', [FacultyDirectoryController::class, 'edit'])->name('faculty-directory.edit');
    Route::put('/faculty-directory/{person}', [FacultyDirectoryController::class, 'update'])->name('faculty-directory.update');
    Route::delete('/faculty-directory/{person}', [FacultyDirectoryController::class, 'destroy'])->name('faculty-directory.destroy');
    Route::post('/faculty-directory/{person}/details', [FacultyDirectoryController::class, 'storeDetail'])->name('faculty-directory.details.store');
    Route::put('/faculty-directory/{person}/details/{detail}', [FacultyDirectoryController::class, 'updateDetail'])->name('faculty-directory.details.update');
    Route::delete('/faculty-directory/{person}/details/{detail}', [FacultyDirectoryController::class, 'destroyDetail'])->name('faculty-directory.details.destroy');
    Route::post('/faculty-directory/{person}/details/{id}/restore', [FacultyDirectoryController::class, 'restoreDetail'])->name('faculty-directory.details.restore');
    Route::get('/education', [EducationController::class, 'index'])->name('education.index');
    Route::get('/education/{student}/edit', [EducationController::class, 'edit'])->name('education.edit');
    Route::patch('/education/{student}', [EducationController::class, 'update'])->middleware('student-lock')->name('education.update');
    Route::post('/education/{student}/practicum-visits', [EducationController::class, 'storePracticumVisit'])
        ->middleware('student-lock')->name('education.practicum-visits.store');
    Route::patch('/education/{student}/practicum-visits/{visit}', [EducationController::class, 'updatePracticumVisit'])
        ->middleware('student-lock')->name('education.practicum-visits.update');
    Route::get('/education/{student}/lock', [LockController::class, 'status'])->name('education.lock.status');
    Route::post('/education/{student}/release', [LockController::class, 'release'])->name('education.lock.release');
    Route::get('/utilities', [UtilitiesController::class, 'index'])->middleware('admin')->name('utilities.index');
    Route::post('/utilities/mail', [UtilitiesController::class, 'testMail'])->middleware(['admin', 'throttle:6,1'])->name('utilities.mail');
    Route::get('/utilities/delete-learner', [UtilitiesController::class, 'findLearner'])->middleware('admin')->name('utilities.learner.find');
    Route::delete('/utilities/delete-learner', [UtilitiesController::class, 'deleteLearner'])->middleware('admin')->name('utilities.learner.delete');
    Route::post('/utilities/delete-learner/cleanup', [UtilitiesController::class, 'cleanupLearnerFiles'])->middleware('admin')->name('utilities.learner.cleanup');
    Route::get('/admin/document-templates', [DocumentTemplateController::class, 'index'])->middleware('admin')->name('document-templates.index');
    Route::get('/admin/document-templates/{key}', [DocumentTemplateController::class, 'edit'])->middleware('admin')->name('document-templates.edit');
    Route::put('/admin/document-templates/{key}', [DocumentTemplateController::class, 'update'])->middleware('admin')->name('document-templates.update');
    Route::get('/admin/document-templates/{key}/preview-pdf', [DocumentTemplateController::class, 'previewPdf'])->middleware('admin')->name('document-templates.preview-pdf');
    Route::resource('admin/programs', ProgramController::class)->except(['show', 'destroy'])->middleware('admin');
    Route::get('/records', [RecordsController::class, 'index'])->name('workspace.index');
    Route::get('/records/export', [RecordsController::class, 'export'])->name('workspace.export');
    Route::get('/records/locks', [RecordsController::class, 'tableLocks'])->name('workspace.table-locks');
    Route::get('/records/create', [RecordsController::class, 'create'])->name('workspace.create');
    Route::post('/records', [RecordsController::class, 'store'])->name('workspace.store');
    Route::get('/records/{student}/edit', [RecordsController::class, 'edit'])->name('workspace.edit');
    Route::post('/records/{student}/claim', [RecordsController::class, 'claim'])->name('workspace.claim');
    Route::get('/records/faculty', [FacultyController::class, 'index'])->name('faculty.index');
    Route::get('/faculty-referrals', [FacultyReferralController::class, 'index'])->name('faculty-referrals.index');
    Route::get('/faculty-referrals/create', [FacultyReferralController::class, 'create'])->name('faculty-referrals.create');
    Route::post('/faculty-referrals', [FacultyReferralController::class, 'store'])->name('faculty-referrals.store');
    Route::post('/faculty-referrals/{referral}/setup', [FacultyOnboardingSetupController::class, 'store'])->name('faculty-referrals.setup');
    Route::post('/faculty-referrals/{referral}/approve', [FacultyOnboardingReviewController::class, 'approve'])->name('faculty-referrals.approve');
    Route::post('/faculty-referrals/{referral}/corrections', [FacultyOnboardingReviewController::class, 'requestCorrection'])->name('faculty-referrals.corrections');
    Route::get('/faculty-referrals/{referral}/archive', [FacultyOnboardingReviewController::class, 'archive'])->name('faculty-referrals.archive');
    Route::get('/faculty-referrals/{referral}', [FacultyReferralController::class, 'show'])->name('faculty-referrals.show');
    Route::get('/faculty-referrals/{referral}/attachments/{attachment}', [FacultyReferralController::class, 'download'])->name('faculty-referrals.download');
    Route::get('/faculty-referrals/{referral}/documents/{upload}', [FacultyReferralController::class, 'downloadDocument'])->name('faculty-referrals.documents.download');
    Route::get('/faculty-referrals/{referral}/contract', [FacultyReferralController::class, 'downloadContract'])->name('faculty-referrals.contract.download');
    Route::post('/records/faculty', [FacultyController::class, 'store'])->name('faculty.store');
    Route::get('/forms/faculty-documents/create', [FacultyController::class, 'createFromForms'])->name('faculty.forms.create');
    Route::post('/forms/faculty-documents', [FacultyController::class, 'storeFromForms'])->name('faculty.forms.store');
    Route::get('/records/faculty/sets', [FacultyController::class, 'sets'])->name('faculty.sets');
    Route::post('/records/faculty/sets', [FacultyController::class, 'storeSet'])->name('faculty.sets.store');
    Route::put('/records/faculty/sets/{set}', [FacultyController::class, 'updateSet'])->name('faculty.sets.update');
    Route::delete('/records/faculty/sets/{set}', [FacultyController::class, 'archiveSet'])->name('faculty.sets.archive');
    Route::post('/records/faculty/sets/{set}/restore', [FacultyController::class, 'restoreSet'])->name('faculty.sets.restore');
    Route::post('/records/faculty/document-types', [FacultyController::class, 'storeDocumentType'])->name('faculty.document-types.store');
    Route::put('/records/faculty/document-types/{type}', [FacultyController::class, 'updateDocumentType'])->name('faculty.document-types.update');
    Route::delete('/records/faculty/document-types/{type}', [FacultyController::class, 'archiveDocumentType'])->name('faculty.document-types.archive');
    Route::post('/records/faculty/document-types/{type}/restore', [FacultyController::class, 'restoreDocumentType'])->name('faculty.document-types.restore');
    Route::get('/records/faculty/{faculty}', [FacultyController::class, 'show'])->name('faculty.show');
    Route::patch('/records/faculty/{faculty}', [FacultyController::class, 'update'])->name('faculty.update');
    Route::post('/records/faculty/{faculty}/assignments', [FacultyController::class, 'assignSet'])->name('faculty.assignments.store');
    Route::post('/records/faculty/{faculty}/assignments/{assignment}/replace', [FacultySetReplacementController::class, 'store'])->name('faculty.assignments.replace');
    Route::patch('/records/faculty/{faculty}/assignments/{assignment}', [FacultyController::class, 'updateAssignment'])->name('faculty.assignments.update');
    Route::delete('/records/faculty/{faculty}/assignments/{assignment}', [FacultyController::class, 'removeSet'])->name('faculty.assignments.destroy');
    Route::post('/records/faculty/{faculty}/upload-link', [FacultyController::class, 'issueLink'])->name('faculty.upload-link.issue');
    Route::delete('/records/faculty/{faculty}/upload-link', [FacultyController::class, 'revokeLink'])->name('faculty.upload-link.revoke');
    Route::post('/records/faculty/{faculty}/document-types/{type}/uploads', [FacultyController::class, 'storeStaffUploads'])->name('faculty.staff-uploads.store');
    Route::post('/records/faculty/{faculty}/uploads/{upload}/review', [FacultyController::class, 'reviewUpload'])->name('faculty.uploads.review');
    Route::get('/records/faculty/{faculty}/uploads/{upload}', [FacultyController::class, 'downloadUpload'])->name('faculty.uploads.download');
    Route::get('/records/faculty/{faculty}/assignments/{assignment}/download', [FacultyController::class, 'downloadSet'])->name('faculty.assignments.download');
    Route::post('/records/faculty/{faculty}/third-party/invitations/{invitation}/reopen', [FacultyThirdPartyController::class, 'reopen'])->name('faculty.third-party.reopen');
    Route::patch('/records/{student}/status-history/{event}', [StudentHistoryController::class, 'update'])->whereNumber('event')->middleware('student-lock')->name('workspace.status-history.update');
    Route::delete('/records/{student}/status-history/{event}', [StudentHistoryController::class, 'destroy'])->whereNumber('event')->middleware('student-lock')->name('workspace.status-history.destroy');
    Route::patch('/records/{student}', [RecordsController::class, 'update'])->middleware('student-lock')->name('workspace.update');
    Route::get('/records/{student}/lock', [LockController::class, 'status'])->name('workspace.status');
    Route::post('/records/{student}/release', [LockController::class, 'release'])->name('workspace.release');
    Route::get('/session/status', [LockController::class, 'sessionStatus'])->name('session.status');
    Route::post('/session/activity', [LockController::class, 'activity'])->name('session.activity');
    Route::get('/students/{student}/editing-lock', [LockController::class, 'status'])->name('locks.status');
    Route::post('/students/{student}/editing-lock/release', [LockController::class, 'release'])->name('locks.release');
    Route::get('/forms', [FormsController::class, 'index'])->name('forms.index');
    Route::get('/forms/learners', [FormsController::class, 'learners'])->name('forms.learners');
    Route::get('/forms/course-completion/{completion}', [CourseCompletionController::class, 'show'])->whereNumber('completion')->name('forms.completion.show');
    Route::get('/forms/course-completion/{completion}/pdf', [CourseCompletionController::class, 'pdf'])->whereNumber('completion')->name('forms.completion.pdf');
    Route::get('/workflows', [WorkflowController::class, 'index'])->name('workflows.index');
    Route::get('/workflows/tasks', [WorkflowController::class, 'tasks'])->name('workflows.tasks');
    Route::get('/workflows/runs/{run}', [WorkflowController::class, 'run'])->whereNumber('run')->name('workflows.runs.show');
    Route::post('/workflows/runs/{run}/pause', [WorkflowController::class, 'pause'])->whereNumber('run')->name('workflows.runs.pause');
    Route::post('/workflows/runs/{run}/resume', [WorkflowController::class, 'resume'])->whereNumber('run')->name('workflows.runs.resume');
    Route::post('/workflows/runs/{run}/send-back', [WorkflowController::class, 'sendBack'])->whereNumber('run')->middleware('admin')->name('workflows.runs.send-back');
    Route::post('/workflows/runs/{run}/cancel', [WorkflowController::class, 'cancel'])->whereNumber('run')->middleware('admin')->name('workflows.runs.cancel');
    Route::post('/workflows/steps/{step}/complete', [WorkflowController::class, 'complete'])->whereNumber('step')->name('workflows.steps.complete');
    Route::post('/workflows/steps/{step}/retry', [WorkflowController::class, 'retry'])->whereNumber('step')->name('workflows.steps.retry');
    Route::post('/workflows/steps/{step}/skip', [WorkflowController::class, 'skip'])->whereNumber('step')->middleware('admin')->name('workflows.steps.skip');
    Route::post('/workflows/steps/{step}/replace-file', [WorkflowController::class, 'replaceFile'])->whereNumber('step')->name('workflows.steps.replace-file');
    Route::get('/workflows/steps/{step}/files/{field}', [WorkflowController::class, 'file'])->whereNumber('step')->name('workflows.steps.file');
    Route::get('/admin/workflow-settings', [WorkflowSettingsController::class, 'edit'])->middleware('admin')->name('workflows.settings.edit');
    Route::put('/admin/workflow-settings', [WorkflowSettingsController::class, 'update'])->middleware('admin')->name('workflows.settings.update');
    Route::put('/admin/workflow-settings/faculty-onboarding', [FacultyOnboardingSettingsController::class, 'update'])->middleware('admin')->name('workflows.settings.faculty-onboarding.update');
    Route::get('/admin/workflow-settings/faculty-onboarding/w9', [FacultyOnboardingSettingsController::class, 'downloadW9'])->middleware('admin')->name('workflows.settings.faculty-onboarding.w9');
    Route::get('/workflows/{workflow}', [WorkflowController::class, 'show'])->where('workflow', '[a-z0-9-]+')->name('workflows.show');
    Route::get('/email-templates', [EmailTemplateController::class, 'index'])->name('templates.index');
    Route::resource('invoice-templates', InvoiceTemplateController::class)->except('show');
    Route::get('/email-templates/{key}', [EmailTemplateController::class, 'edit'])->name('templates.edit');
    Route::put('/email-templates/{key}', [EmailTemplateController::class, 'update'])->name('templates.update');
    Route::get('/forms/final-grades/create', [FinalGradesController::class, 'create'])->name('forms.grades.create');
    Route::get('/forms/final-grades/existing', [FinalGradesController::class, 'existing'])->name('forms.grades.existing');
    Route::post('/forms/final-grades', [FinalGradesController::class, 'store'])->name('forms.grades.store');
    Route::get('/forms/final-grades/{sheet}', [FinalGradesController::class, 'edit'])->whereNumber('sheet')->name('forms.grades.edit');
    Route::put('/forms/final-grades/{sheet}', [FinalGradesController::class, 'update'])->whereNumber('sheet')->name('forms.grades.update');
    Route::delete('/forms/final-grades/{sheet}', [FinalGradesController::class, 'destroy'])->whereNumber('sheet')->middleware('admin')->name('forms.grades.destroy');
    Route::get('/forms/final-grades/{sheet}/pdf', [FinalGradesController::class, 'pdf'])->whereNumber('sheet')->name('forms.grades.pdf');
    Route::get('/forms/final-grades/{sheet}/lock', [FinalGradesController::class, 'status'])->whereNumber('sheet')->name('forms.grades.status');
    Route::post('/forms/final-grades/{sheet}/release', [FinalGradesController::class, 'release'])->whereNumber('sheet')->name('forms.grades.release');
    Route::get('/forms/{type}/create', [FormsController::class, 'create'])->where('type', 'graduation-initiation')->name('forms.create');
    Route::post('/forms/{type}', [FormsController::class, 'store'])->where('type', 'graduation-initiation')->name('forms.store');
    Route::get('/forms/{form}', [FormsController::class, 'edit'])->whereNumber('form')->name('forms.edit');
    Route::put('/forms/{form}', [FormsController::class, 'update'])->whereNumber('form')->name('forms.update');
    Route::delete('/forms/{form}', [FormsController::class, 'destroy'])->whereNumber('form')->middleware('admin')->name('forms.destroy');
    Route::get('/forms/{form}/pdf', [FormsController::class, 'pdf'])->whereNumber('form')->name('forms.pdf');
    Route::get('/forms/{form}/lock', [FormsController::class, 'status'])->whereNumber('form')->name('forms.status');
    Route::post('/forms/{form}/release', [FormsController::class, 'release'])->whereNumber('form')->name('forms.release');
    Route::get('/admin/locks', [LockController::class, 'index'])->middleware('admin')->name('locks.index');
    Route::put('/admin/locks/settings', [LockController::class, 'settings'])->middleware('admin')->name('locks.settings');
    Route::post('/admin/locks/release', [LockController::class, 'forceRelease'])->middleware('admin')->name('locks.force-release');
    Route::resource('users', UserController::class)->except('show')->middleware('admin');
    Route::get('/browse', [StudentController::class, 'index'])->name('students.index');
    Route::get('/browse/export', [StudentController::class, 'export'])->name('students.export');
    Route::post('/students/{student}/enrollments', [EnrollmentController::class, 'store'])->middleware('student-lock')->name('enrollments.store');
    Route::get('/admin/stage-settings', [EnrollmentController::class, 'settings'])->middleware('admin')->name('enrollments.settings');
    Route::put('/admin/stage-settings', [EnrollmentController::class, 'saveSettings'])->middleware('admin')->name('enrollments.settings.save');
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/attributable-income', [ReportController::class, 'attributable'])->name('reports.attributable');
    Route::get('/reports/expected-income', [ReportController::class, 'expected'])->name('reports.expected');
    Route::get('/reports/transactions', [ReportController::class, 'transactions'])->name('reports.transactions');
    Route::get('/reports/earned-income', [ReportController::class, 'earned'])->name('reports.earned');
    Route::get('/reports/collections', [ReportController::class, 'collections'])->name('reports.collections');
    Route::get('/reports/receivables', [ReportController::class, 'receivables'])->name('reports.receivables');
    Route::get('/reports/invoices', [ReportController::class, 'invoices'])->name('reports.invoices');
    Route::get('/reports/prepays', [ReportController::class, 'prepays'])->name('reports.prepays');
    Route::get('/create', [StudentController::class, 'create'])->name('students.create');
    Route::post('/students', [StudentController::class, 'store'])->name('students.store');
    Route::get('/detail/{student}', [StudentController::class, 'show'])->name('students.show');
    Route::patch('/students/{student}', [StudentController::class, 'update'])->middleware('student-lock')->name('students.update');
    Route::post('/students/{student}/archive', [StudentController::class, 'archive'])->middleware('student-lock')->name('students.archive');
    Route::post('/balances/recalculate', [StudentController::class, 'recalculate'])->name('balances.recalculate');
    Route::get('/students/{student}/invoices/{invoice}/pdf', [BillingRecordController::class, 'pdf'])->name('invoices.pdf');
    Route::post('/students/{student}/invoices/email-preview', [BillingRecordController::class, 'emailPreview'])->middleware('student-lock')->name('invoices.email-preview');
    Route::patch('/students/{student}/sponsor-email', [BillingRecordController::class, 'sponsorEmail'])->middleware('student-lock')->name('invoices.sponsor-email');
    Route::post('/students/{student}/invoices/{invoice}/email', [BillingRecordController::class, 'email'])->middleware(['student-lock', 'throttle:6,1'])->name('invoices.email');
    Route::get('/students/{student}/invoices/{invoice}/html', [DocumentController::class, 'invoice'])->name('invoices.html');
    Route::get('/students/{student}/invoices/{invoice}/current-pdf', [DocumentController::class, 'invoice'])->name('invoices.current-pdf');
    Route::get('/students/{student}/statement', [DocumentController::class, 'statement'])->name('statements.html');
    Route::get('/students/{student}/statement/pdf', [DocumentController::class, 'statement'])->name('statements.pdf');
    Route::get('/paymentplans', [PaymentPlanController::class, 'index'])->name('plans.index');
    Route::post('/paymentplans', [PaymentPlanController::class, 'store'])->name('plans.store');
    Route::patch('/paymentplans/{plan}', [PaymentPlanController::class, 'update'])->name('plans.update');
    Route::delete('/paymentplans/{plan}', [PaymentPlanController::class, 'destroy'])->name('plans.destroy');
    Route::get('/students/{student}/schedule', [PaymentPlanController::class, 'show'])->name('schedule.show');
    Route::post('/students/{student}/schedule/preview', [PaymentPlanController::class, 'preview'])->name('schedule.preview');
    Route::post('/students/{student}/schedule/generate', [PaymentPlanController::class, 'generate'])->middleware('student-lock')->name('schedule.generate');
    Route::put('/students/{student}/schedule', [PaymentPlanController::class, 'save'])->middleware('student-lock')->name('schedule.save');
    Route::get('/students/{student}/{kind}', [BillingRecordController::class, 'index'])->where('kind', 'transactions|invoices|loas')->name('records.index');
    Route::post('/students/{student}/{kind}', [BillingRecordController::class, 'store'])->where('kind', 'transactions|invoices|loas')->middleware('student-lock')->name('records.store');
    Route::patch('/students/{student}/{kind}/{record}', [BillingRecordController::class, 'update'])->where('kind', 'transactions|invoices|loas')->middleware('student-lock')->name('records.update');
    Route::delete('/students/{student}/{kind}/{record}', [BillingRecordController::class, 'destroy'])->where('kind', 'transactions|invoices|loas')->middleware('student-lock')->name('records.destroy');
});
