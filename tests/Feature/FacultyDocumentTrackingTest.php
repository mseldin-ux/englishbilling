<?php

namespace Tests\Feature;

use App\Faculty\DocumentProgress;
use App\Mail\FacultyDocumentsMail;
use App\Mail\FacultySetCompletedMail;
use App\Mail\FacultySetStatusMail;
use App\Models\Faculty;
use App\Models\FacultyDocumentSet;
use App\Models\FacultyDocumentType;
use App\Models\FacultyDocumentUpload;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Workflows\Workflows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FacultyDocumentTrackingTest extends TestCase
{
    use RefreshDatabase;

    private User $recordsUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recordsUser = User::factory()->create(['access_level' => 'records']);
        $this->actingAs($this->recordsUser);
        $this->withCredentials()->withCookie(config('session.cookie'), str_repeat('r', 40));
        Storage::fake('local');
        Mail::fake();
    }

    public function test_records_senior_staff_and_admins_can_access_faculty_documents_but_other_roles_cannot(): void
    {
        auth()->logout();
        $this->get('/records/faculty')->assertRedirect('/login');
        $this->actingAs(User::factory()->create(['access_level' => 'staff']))
            ->withCookie(config('session.cookie'), str_repeat('s', 40))
            ->get('/records/faculty')->assertOk()->assertSee('Faculty Documents')
            ->assertSee('Faculty Document Tracking');
        $this->get('/records/faculty/sets')->assertOk()
            ->assertSee('Faculty Document Sets')->assertSee('<table', false)
            ->assertSee('Records staff provides this document')
            ->assertSee('status_frequency')->assertSee('reminder_frequency');
        $this->actingAs(User::factory()->create(['access_level' => 'billing_no_reports']))
            ->get('/records/faculty/sets')->assertForbidden();
        $this->actingAs(User::factory()->create(['access_level' => 'education']))
            ->get('/records/faculty')->assertForbidden();
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->withCookie(config('session.cookie'), str_repeat('a', 40))
            ->get('/records/faculty')->assertOk()->assertSee('Faculty Documents')
            ->assertSee('Faculty Document Tracking');
        $this->get('/records/faculty/sets')->assertOk()->assertSee('Faculty Document Sets');
    }

    public function test_forms_create_faculty_assign_set_and_send_upload_invitation_in_one_action(): void
    {
        $type = FacultyDocumentType::create(['name' => 'Faculty CV']);
        $set = $this->set('Common Faculty Document Set', [$type]);

        $this->get(route('forms.index'))->assertOk()
            ->assertSee('New Faculty Document Request');
        $this->get(route('faculty.forms.create'))->assertOk()
            ->assertSee('Faculty Document Request')
            ->assertSee('Create faculty and send request')
            ->assertSee($set->name);

        $response = $this->post(route('faculty.forms.store'), [
            'first_name' => 'Clarice',
            'last_name' => 'Lamb',
            'email' => 'clarice@example.test',
            'set_id' => $set->id,
            'due_date' => today()->addDays(30)->toDateString(),
        ])->assertSessionHasNoErrors();

        $faculty = Faculty::where('email', 'clarice@example.test')->firstOrFail();
        $response->assertRedirect(route('faculty.show', $faculty))
            ->assertSessionHas('status', 'Faculty created, document set assigned and upload invitation sent.');
        $this->assertDatabaseHas('faculty_set_assignments', [
            'faculty_id' => $faculty->id,
            'set_id' => $set->id,
        ]);
        $this->assertSame(today()->addDays(30)->toDateString(),
            $faculty->setAssignments()->firstOrFail()->due_date->toDateString());
        $this->assertDatabaseHas('faculty_assignment_documents', [
            'assignment_id' => $faculty->setAssignments()->firstOrFail()->id,
            'document_type_id' => $type->id,
        ]);
        $run = WorkflowRun::where('workflow', 'faculty-documents')->firstOrFail();
        $this->assertSame($faculty->id, $run->facultyDocumentCase->faculty_id);
        $this->get(route('workflows.show', ['workflow' => 'faculty-documents', 'q' => 'Clarice']))
            ->assertOk()->assertSee('Clarice Lamb');
        $this->assertTrue($faculty->fresh()->hasUsableUploadLink());
        $mail = Mail::sent(FacultyDocumentsMail::class)->first();
        $this->assertNotNull($mail);
        $this->assertTrue($mail->hasTo('clarice@example.test'));
        $this->assertStringContainsString('Faculty CV', $mail->render());
    }

    public function test_replacing_a_legacy_set_keeps_uploaded_files_and_existing_extra_sets(): void
    {
        $oldType = FacultyDocumentType::create(['name' => 'Original CV']);
        $newType = FacultyDocumentType::create(['name' => 'New credential']);
        $extraType = FacultyDocumentType::create(['name' => 'Additional record']);
        $oldSet = $this->set('Original set', [$oldType]);
        $newSet = $this->set('Replacement set', [$newType]);
        $extraSet = $this->set('Additional set', [$extraType]);
        $faculty = $this->createFaculty('Replacement');
        $this->assign($faculty, $oldSet);
        $this->assign($faculty, $extraSet);
        $assignment = $faculty->setAssignments()->where('set_id', $oldSet->id)->firstOrFail();
        $token = $faculty->fresh()->uploadToken();
        auth()->logout();
        $this->post(route('faculty.portal.upload', [$token, $oldType]), ['document' => $this->pdf('original.pdf')])
            ->assertRedirect();
        $upload = $faculty->uploads()->firstOrFail();
        $this->actingAs($this->recordsUser)->withCookie(config('session.cookie'), str_repeat('r', 40));
        config(['mail.default' => 'array']);
        Mail::swap(Mail::getFacadeRoot()->manager);
        $this->post(route('faculty.assignments.replace', [$faculty, $assignment]), [
            'set_id' => $newSet->id, 'due_date' => today()->addDays(20)->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->assertSame($newSet->id, $assignment->fresh()->set_id);
        $this->assertDatabaseHas('faculty_set_assignments', ['faculty_id' => $faculty->id, 'set_id' => $extraSet->id]);
        $this->assertDatabaseHas('faculty_document_uploads', ['id' => $upload->id]);
        $this->get(route('faculty.show', $faculty))->assertOk()->assertSee('Replacement set')
            ->assertSee('Additional set')->assertSee('original.pdf');
        $this->get(route('faculty.uploads.download', [$faculty, $upload]))->assertDownload('original.pdf');
    }

    public function test_education_users_cannot_use_the_faculty_creation_workflow(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'education']));
        $this->get(route('workflows.index'))->assertOk()
            ->assertDontSee('Create a faculty member and request documents');
        $this->post(route('faculty.forms.store'), [
            'first_name' => 'Not',
            'last_name' => 'Allowed',
            'email' => 'not-allowed@example.test',
            'set_id' => 1,
            'due_date' => today()->addDays(30)->toDateString(),
        ])->assertForbidden();
        $this->assertDatabaseMissing('faculties', ['email' => 'not-allowed@example.test']);
    }

    public function test_cancelling_a_faculty_run_revokes_the_link_and_a_new_request_starts_a_new_cycle(): void
    {
        $type = FacultyDocumentType::create(['name' => 'Current CV']);
        $set = $this->set('Cycle documents', [$type]);
        $faculty = $this->createFaculty('Cycle');
        $this->assign($faculty, $set);
        $firstRun = WorkflowRun::where('workflow', 'faculty-documents')->firstOrFail();

        $this->post(route('workflows.runs.pause', $firstRun), ['note' => 'Waiting on approval.'])
            ->assertRedirect();
        $this->assertSame('paused', $firstRun->fresh()->status);
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->withCookie(config('session.cookie'), str_repeat('a', 40));
        $this->post(route('workflows.runs.cancel', $firstRun), ['note' => 'Request withdrawn.', 'confirm' => '1'])
            ->assertRedirect();
        $this->assertSame('cancelled', $firstRun->fresh()->status);
        $this->assertNotNull($faculty->fresh()->upload_token_revoked_at);
        $this->get(route('faculty.index'))->assertViewHas('outstandingCount', 0);

        $this->actingAs($this->recordsUser)->withCookie(config('session.cookie'), str_repeat('r', 40));
        $this->assign($faculty, $set);
        $runs = WorkflowRun::where('workflow', 'faculty-documents')->orderBy('id')->get();
        $this->assertCount(2, $runs);
        $this->assertNotSame($runs[0]->subject_id, $runs[1]->subject_id);
        $this->assertTrue($faculty->fresh()->hasUsableUploadLink());
    }

    public function test_uploads_and_reviews_complete_a_run_replacement_reopens_it_and_admin_can_override(): void
    {
        $type = FacultyDocumentType::create(['name' => 'Current diploma']);
        $set = $this->set('Review workflow', [$type]);
        $faculty = $this->createFaculty('Review');
        $this->assign($faculty, $set);
        $run = WorkflowRun::where('workflow', 'faculty-documents')->firstOrFail();
        $token = $faculty->fresh()->uploadToken();

        auth()->logout();
        $this->post("/faculty-documents/{$token}/{$type->id}", ['document' => $this->pdf('diploma.pdf')])
            ->assertRedirect();
        Workflows::advance($run->id);
        $this->assertSame('active', $run->fresh()->status);

        $upload = FacultyDocumentUpload::where('faculty_id', $faculty->id)->firstOrFail();
        $this->actingAs($this->recordsUser)->withCookie(config('session.cookie'), str_repeat('r', 40));
        $this->post(route('faculty.uploads.review', [$faculty, $upload]))->assertRedirect();
        Workflows::advance($run->id);
        $this->assertSame('completed', $run->fresh()->status);
        $assignment = $faculty->setAssignments()->firstOrFail();
        $this->delete(route('faculty.assignments.destroy', [$faculty, $assignment]))->assertStatus(409);
        $this->assertDatabaseHas('faculty_set_assignments', ['id' => $assignment->id]);

        auth()->logout();
        $this->post("/faculty-documents/{$token}/{$type->id}", ['document' => $this->pdf('replacement.pdf')])
            ->assertRedirect();
        $this->assertSame('active', $run->fresh()->status);
        $this->assertNull(FacultyDocumentUpload::where('faculty_id', $faculty->id)->latest('id')->firstOrFail()->reviewed_at);

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->withCookie(config('session.cookie'), str_repeat('a', 40));
        $step = $run->steps()->firstOrFail();
        $this->post(route('workflows.steps.skip', $step), ['note' => 'Waived by Records.', 'confirm' => '1'])
            ->assertRedirect();
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertDatabaseHas('workflow_events', [
            'workflow_run_id' => $run->id,
            'action' => 'skipped',
            'note' => 'Waived by Records.',
        ]);

        $this->actingAs($this->recordsUser)->withCookie(config('session.cookie'), str_repeat('r', 40));
        $this->assign($faculty, $set);
        $runs = WorkflowRun::where('workflow', 'faculty-documents')->orderBy('id')->get();
        $this->assertCount(2, $runs);
        $this->assertNotSame($runs[0]->subject_id, $runs[1]->subject_id);
    }

    public function test_faculty_workflow_details_are_hidden_from_education_users(): void
    {
        $type = FacultyDocumentType::create(['name' => 'Restricted document']);
        $set = $this->set('Restricted set', [$type]);
        $faculty = $this->createFaculty('Restricted');
        $this->assign($faculty, $set);
        $run = WorkflowRun::where('workflow', 'faculty-documents')->firstOrFail();

        $this->actingAs(User::factory()->create(['access_level' => 'education']))
            ->withCookie(config('session.cookie'), str_repeat('e', 40));
        $this->get(route('workflows.index'))->assertOk()->assertDontSee('Faculty Documents');
        $this->get(route('workflows.show', 'faculty-documents'))->assertForbidden();
        $this->get(route('workflows.runs.show', $run))->assertForbidden();
        $this->post(route('workflows.runs.pause', $run), ['note' => 'Not authorized.'])->assertForbidden();
    }

    public function test_workflow_migration_can_be_retried_without_duplicate_runs(): void
    {
        $type = FacultyDocumentType::create(['name' => 'Migration check']);
        $set = $this->set('Migration check set', [$type]);
        $faculty = $this->createFaculty('Migration');
        $this->assign($faculty, $set);
        $run = WorkflowRun::where('workflow', 'faculty-documents')->firstOrFail();

        $migration = require database_path('migrations/2026_12_19_190000_integrate_faculty_documents_with_workflows.php');
        $migration->up();

        $this->assertSame(1, WorkflowRun::where('workflow', 'faculty-documents')->count());
        $this->assertSame($run->id, $run->fresh()->id);
        $this->assertSame(1, $run->steps()->count());
    }

    public function test_shared_document_type_upload_satisfies_multiple_sets_and_replacement_resets_review(): void
    {
        $identity = FacultyDocumentType::create(['name' => 'Government ID']);
        $diploma = FacultyDocumentType::create(['name' => 'Diploma']);
        $firstSet = $this->set('Identity set', [$identity]);
        $secondSet = $this->set('Credential set', [$identity, $diploma]);
        $faculty = $this->createFaculty();
        $this->assign($faculty, $firstSet);
        $this->assign($faculty, $secondSet);

        $faculty->refresh();
        $token = $faculty->uploadToken();
        auth()->logout();
        $this->get("/faculty-documents/{$token}")->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Government ID')->assertSee('Diploma');
        $this->assertSame(2, Mail::sent(FacultyDocumentsMail::class)->count());

        $this->post("/faculty-documents/{$token}/{$identity->id}", [
            'document' => $this->pdf('id.pdf'),
        ])->assertRedirect();
        $firstUpload = FacultyDocumentUpload::where('faculty_id', $faculty->id)
            ->where('document_type_id', $identity->id)->firstOrFail();
        $this->assertNotNull($firstUpload->uploaded_at);
        Storage::disk('local')->assertExists($firstUpload->path);
        $this->assertDatabaseHas('faculty_document_uploads', ['id' => $firstUpload->id, 'reviewed_at' => null]);

        $this->actingAs($this->recordsUser)->withCookie(config('session.cookie'), str_repeat('r', 40));
        $this->get(route('faculty.assignments.download', [$faculty, $faculty->setAssignments()->first()]))
            ->assertStatus(409);
        $this->post(route('faculty.uploads.review', [$faculty, $firstUpload]))->assertRedirect();
        $this->assertNotNull($firstUpload->fresh()->reviewed_at);
        $archive = $this->get(route('faculty.assignments.download', [$faculty, $faculty->setAssignments()->first()]))
            ->assertDownload('faculty-'.$faculty->id.'-identity-set.zip');
        $archivePath = $archive->baseResponse->getFile()->getPathname();
        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($archivePath));
            $this->assertSame($identity->id.'-government-id/id.pdf', $zip->getNameIndex(0));
            $this->assertStringContainsString('%PDF-1.4', $zip->getFromIndex(0));
            $zip->close();
        } finally {
            if (is_file($archivePath)) {
                unlink($archivePath);
            }
        }

        $this->post("/faculty-documents/{$token}/{$identity->id}", [
            'document' => $this->pdf('replacement.pdf'),
        ])->assertRedirect();
        $replacement = FacultyDocumentUpload::where('faculty_id', $faculty->id)
            ->where('document_type_id', $identity->id)->latest('id')->firstOrFail();
        $this->assertNotSame($firstUpload->id, $replacement->id);
        $this->assertNull($replacement->reviewed_at);
        $this->assertNotNull($firstUpload->fresh()->reviewed_at);
        $this->assertSame(2, FacultyDocumentUpload::where('faculty_id', $faculty->id)
            ->where('document_type_id', $identity->id)->count());
        $this->post(route('faculty.uploads.review', [$faculty, $firstUpload]))->assertStatus(409);
        $this->get(route('faculty.assignments.download', [$faculty, $faculty->setAssignments()->first()]))
            ->assertStatus(409);
    }

    public function test_multiple_files_are_reviewed_and_replaced_independently_and_included_in_zip(): void
    {
        $type = FacultyDocumentType::create(['name' => 'Diplomas']);
        $set = $this->set('Credentials', [$type]);
        $faculty = $this->createFaculty();
        $this->assign($faculty, $set);
        $token = $faculty->fresh()->uploadToken();

        $this->post("/faculty-documents/{$token}/{$type->id}", [
            'documents' => [$this->pdf('degree-one.pdf'), $this->pdf('degree-two.pdf')],
        ])->assertRedirect();
        $initialUploads = FacultyDocumentUpload::where('faculty_id', $faculty->id)
            ->where('document_type_id', $type->id)->orderBy('id')->get();
        $this->assertCount(2, $initialUploads);
        $this->assertNotSame($initialUploads[0]->file_group_id, $initialUploads[1]->file_group_id);
        $this->assertSame(2, DocumentProgress::for($faculty->fresh())['unreviewed_count']);

        $this->post("/faculty-documents/{$token}/{$type->id}", [
            'replace_group' => $initialUploads[0]->file_group_id,
            'document' => $this->pdf('degree-one-replacement.pdf'),
        ])->assertRedirect();
        $replacement = FacultyDocumentUpload::where('faculty_id', $faculty->id)
            ->where('document_type_id', $type->id)
            ->where('file_group_id', $initialUploads[0]->file_group_id)->latest('id')->firstOrFail();
        $this->assertNull($replacement->reviewed_at);
        $this->assertSame(3, FacultyDocumentUpload::where('faculty_id', $faculty->id)
            ->where('document_type_id', $type->id)->count());

        $this->actingAs($this->recordsUser)->withCookie(config('session.cookie'), str_repeat('r', 40));
        $this->post(route('faculty.uploads.review', [$faculty, $replacement]))->assertRedirect();
        $progress = DocumentProgress::for($faculty->fresh());
        $this->assertSame(1, $progress['unreviewed_count']);
        $currentSecond = $progress['assignments']->first()['documents']->first()['uploads']
            ->first(fn ($upload) => $upload->file_group_id === $initialUploads[1]->file_group_id);
        $this->post(route('faculty.uploads.review', [$faculty, $currentSecond]))->assertRedirect();

        $archive = $this->get(route('faculty.assignments.download', [$faculty, $faculty->setAssignments()->first()]))
            ->assertDownload('faculty-'.$faculty->id.'-credentials.zip');
        $archivePath = $archive->baseResponse->getFile()->getPathname();
        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($archivePath));
            $this->assertSame(2, $zip->numFiles);
            $zipNames = [$zip->getNameIndex(0), $zip->getNameIndex(1)];
            $this->assertContains($type->id.'-diplomas/degree-one-replacement.pdf', $zipNames);
            $this->assertContains($type->id.'-diplomas/degree-two.pdf', $zipNames);
            $zip->close();
        } finally {
            if (is_file($archivePath)) {
                unlink($archivePath);
            }
        }
    }

    public function test_staff_provided_documents_are_hidden_from_faculty_and_completion_notifies_set_address(): void
    {
        $this->post(route('faculty.document-types.store'), [
            'name' => 'Signed contract',
            'instructions' => 'Records uploads the signed agreement.',
            'staff_provided' => '1',
        ])->assertSessionHasNoErrors();
        $internal = FacultyDocumentType::where('name', 'Signed contract')->firstOrFail();
        $this->assertTrue($internal->staff_provided);
        $facultyType = FacultyDocumentType::create(['name' => 'CV']);
        $this->post(route('faculty.sets.store'), [
            'name' => 'Contract and CV',
            'notify' => 'records@example.test',
            'status_frequency' => '',
            'reminder_frequency' => '3',
            'document_type_ids' => [$internal->id, $facultyType->id],
        ])->assertSessionHasNoErrors();
        $set = FacultyDocumentSet::where('name', 'Contract and CV')->firstOrFail();
        $this->assertSame('records@example.test', $set->notify);
        $this->assertNull($set->status_frequency);
        $this->assertSame(3, $set->reminder_frequency);
        $faculty = $this->createFaculty();
        $this->assign($faculty, $set);
        $token = $faculty->fresh()->uploadToken();

        $this->assertSame(1, Mail::sent(FacultyDocumentsMail::class)->count());
        $this->assertStringContainsString('CV', Mail::sent(FacultyDocumentsMail::class)->last()->render());
        $this->assertStringNotContainsString('Signed contract', Mail::sent(FacultyDocumentsMail::class)->last()->render());
        auth()->logout();
        $this->get("/faculty-documents/{$token}")->assertOk()
            ->assertSee('CV')->assertDontSee('Signed contract');
        $this->post("/faculty-documents/{$token}/{$internal->id}", [
            'documents' => [$this->pdf('contract.pdf')],
        ])->assertNotFound();
        $this->assertSame(0, Mail::sent(FacultySetCompletedMail::class)->count());

        $this->actingAs($this->recordsUser)->withCookie(config('session.cookie'), str_repeat('r', 40));
        $this->post(route('faculty.staff-uploads.store', [$faculty, $internal]), [
            'documents' => [$this->pdf('contract-one.pdf'), $this->pdf('contract-two.pdf')],
        ])->assertRedirect();
        $staffUploads = FacultyDocumentUpload::where('faculty_id', $faculty->id)
            ->where('document_type_id', $internal->id)->get();
        $this->assertCount(2, $staffUploads);
        $this->assertTrue($staffUploads->every(fn ($upload) => $upload->reviewed_at !== null
            && $upload->reviewed_by === $this->recordsUser->id));
        $this->assertSame(0, Mail::sent(FacultySetCompletedMail::class)->count());

        auth()->logout();
        $this->post("/faculty-documents/{$token}/{$facultyType->id}", [
            'documents' => [$this->pdf('cv.pdf')],
        ])->assertRedirect();
        $cvUpload = FacultyDocumentUpload::where('faculty_id', $faculty->id)
            ->where('document_type_id', $facultyType->id)->firstOrFail();
        $this->actingAs($this->recordsUser)->withCookie(config('session.cookie'), str_repeat('r', 40));
        $this->post(route('faculty.uploads.review', [$faculty, $cvUpload]))->assertRedirect();

        $completionMail = Mail::sent(FacultySetCompletedMail::class)->first();
        $this->assertNotNull($completionMail);
        $this->assertTrue($completionMail->hasTo('records@example.test'));
        $this->assertStringContainsString('Contract and CV', $completionMail->render());
        $this->get(route('faculty.show', $faculty))->assertOk()->assertSee('All documents reviewed');
    }

    public function test_status_and_reminder_frequencies_control_their_email_cadence(): void
    {
        $this->freezeTime();
        $type = FacultyDocumentType::create(['name' => 'Current portfolio']);
        $this->post(route('faculty.sets.store'), [
            'name' => 'Portfolio review',
            'notify' => 'records@example.test',
            'status_frequency' => '2',
            'reminder_frequency' => '3',
            'document_type_ids' => [$type->id],
        ])->assertSessionHasNoErrors();
        $set = FacultyDocumentSet::where('name', 'Portfolio review')->firstOrFail();
        $faculty = $this->createFaculty();
        $this->assign($faculty, $set);

        Artisan::call('faculty:send-document-reminders');
        $this->assertSame(1, Mail::sent(FacultySetStatusMail::class)->count());
        $this->assertTrue(Mail::sent(FacultySetStatusMail::class)->first()->hasTo('records@example.test'));
        $this->assertStringContainsString('Current portfolio', Mail::sent(FacultySetStatusMail::class)->first()->render());
        $this->assertSame(1, Mail::sent(FacultyDocumentsMail::class)->count());
        Artisan::call('faculty:send-document-reminders');
        $this->assertSame(1, Mail::sent(FacultySetStatusMail::class)->count());
        $this->assertSame(1, Mail::sent(FacultyDocumentsMail::class)->count());

        $this->travel(2)->days();
        Artisan::call('faculty:send-document-reminders');
        $this->assertSame(2, Mail::sent(FacultySetStatusMail::class)->count());
        $this->assertSame(1, Mail::sent(FacultyDocumentsMail::class)->count());
        $this->travel(1)->day();
        Artisan::call('faculty:send-document-reminders');
        $this->assertSame(2, Mail::sent(FacultySetStatusMail::class)->count());
        $this->assertSame(2, Mail::sent(FacultyDocumentsMail::class)->count());
    }

    public function test_reminders_only_list_documents_due_for_their_set_frequency(): void
    {
        $this->freezeTime();
        $dailyType = FacultyDocumentType::create(['name' => 'Daily document']);
        $weeklyType = FacultyDocumentType::create(['name' => 'Weekly document']);
        $dailySet = FacultyDocumentSet::create(['name' => 'Daily set', 'reminder_frequency' => 1]);
        $weeklySet = FacultyDocumentSet::create(['name' => 'Weekly set', 'reminder_frequency' => 7]);
        $dailySet->documentTypes()->sync([$dailyType->id]);
        $weeklySet->documentTypes()->sync([$weeklyType->id]);
        $faculty = $this->createFaculty();
        $this->assign($faculty, $dailySet);
        $this->assign($faculty, $weeklySet);

        $this->travel(1)->day();
        Artisan::call('faculty:send-document-reminders');
        $reminder = Mail::sent(FacultyDocumentsMail::class)->last();
        $this->assertTrue($reminder->reminder);
        $this->assertStringContainsString('Daily document', $reminder->render());
        $this->assertStringNotContainsString('Weekly document', $reminder->render());
    }

    public function test_uploads_require_an_assigned_type_and_allowed_file_under_twenty_megabytes(): void
    {
        $requested = FacultyDocumentType::create(['name' => 'Transcript']);
        $notRequested = FacultyDocumentType::create(['name' => 'Passport']);
        $set = $this->set('Transcript set', [$requested]);
        $faculty = $this->createFaculty();
        $this->assign($faculty, $set);
        $token = $faculty->fresh()->uploadToken();

        $this->post("/faculty-documents/{$token}/{$notRequested->id}", [
            'document' => $this->pdf('passport.pdf'),
        ])->assertNotFound();
        $this->post("/faculty-documents/{$token}/{$requested->id}", [
            'document' => UploadedFile::fake()->createWithContent('notes.txt', 'not a supported document'),
        ])->assertSessionHasErrors('document');
        $this->post("/faculty-documents/{$token}/{$requested->id}", [
            'document' => UploadedFile::fake()->create('large.pdf', 20481, 'application/pdf'),
        ])->assertSessionHasErrors('document');
        $this->post("/faculty-documents/{$token}/{$requested->id}", [
            'documents' => array_map(fn ($number) => $this->pdf("document-{$number}.pdf"), range(1, 21)),
        ])->assertSessionHasErrors('documents');
        $this->assertDatabaseCount('faculty_document_uploads', 0);
    }

    public function test_expired_and_revoked_upload_links_cannot_be_used_and_records_can_replace_them(): void
    {
        $type = FacultyDocumentType::create(['name' => 'ID']);
        $set = $this->set('Identity', [$type]);
        $faculty = $this->createFaculty();
        $this->assign($faculty, $set);
        $faculty->refresh();
        $oldToken = $faculty->uploadToken();
        $faculty->forceFill(['upload_token_expires_at' => now()->subMinute()])->save();
        $this->get("/faculty-documents/{$oldToken}")->assertStatus(410);

        $this->post(route('faculty.upload-link.issue', $faculty), [
            'expires_at' => today()->addDays(30)->toDateString(),
        ])->assertRedirect();
        $updated = $faculty->fresh();
        $this->assertNotSame($oldToken, $updated->uploadToken());
        $this->assertTrue($updated->upload_token_expires_at->isFuture());
        $this->get("/faculty-documents/{$oldToken}")->assertNotFound();
        $this->delete(route('faculty.upload-link.revoke', $faculty))->assertRedirect();
        $this->get('/faculty-documents/'.$updated->uploadToken())->assertStatus(410);
        $mailCount = Mail::sent(FacultyDocumentsMail::class)->count();
        $additionalType = FacultyDocumentType::create(['name' => 'Recent CV']);
        $this->assign($faculty, $this->set('Additional set', [$additionalType]));
        $this->assertNotNull($faculty->fresh()->upload_token_revoked_at);
        $this->assertSame($mailCount, Mail::sent(FacultyDocumentsMail::class)->count());
    }

    public function test_daily_reminders_are_idempotent_per_day_and_stop_after_upload(): void
    {
        $this->freezeTime();
        $type = FacultyDocumentType::create(['name' => 'Signed agreement']);
        $set = $this->set('Agreement set', [$type]);
        $faculty = $this->createFaculty();
        $this->assign($faculty, $set);
        $this->assertSame(1, Mail::sent(FacultyDocumentsMail::class)->count());
        $oldToken = $faculty->fresh()->uploadToken();

        $this->travel(1)->day();
        $faculty->forceFill(['upload_token_expires_at' => now()->subMinute()])->save();
        Artisan::call('faculty:send-document-reminders');
        $this->assertSame(2, Mail::sent(FacultyDocumentsMail::class)->count());
        $this->assertTrue(Mail::sent(FacultyDocumentsMail::class)->last()->reminder);
        $newToken = $faculty->fresh()->uploadToken();
        $this->assertNotSame($oldToken, $newToken);
        Artisan::call('faculty:send-document-reminders');
        $this->assertSame(2, Mail::sent(FacultyDocumentsMail::class)->count());

        $this->post("/faculty-documents/{$newToken}/{$type->id}", [
            'document' => $this->pdf('agreement.pdf'),
        ])->assertRedirect();
        $this->travel(1)->day();
        Artisan::call('faculty:send-document-reminders');
        $this->assertSame(2, Mail::sent(FacultyDocumentsMail::class)->count());
    }

    public function test_missing_and_review_filters_and_outstanding_summary_work(): void
    {
        $type = FacultyDocumentType::create(['name' => 'Portfolio']);
        $set = $this->set('Portfolio set', [$type]);
        $missing = $this->createFaculty('Missing');
        $this->assign($missing, $set);
        $received = $this->createFaculty('Received');
        $this->assign($received, $set);
        $token = $received->fresh()->uploadToken();
        $this->post("/faculty-documents/{$token}/{$type->id}", [
            'document' => $this->pdf('portfolio.pdf'),
        ])->assertRedirect();

        $this->get('/records/faculty')->assertOk()->assertSee('With missing documents:</strong> 1', false);
        $this->get('/records/faculty?missing=yes')->assertOk()
            ->assertSee('Member, Missing')->assertDontSee('Member, Received');
        $this->get('/records/faculty?review_status=pending&sort=review&direction=desc')->assertOk()
            ->assertSee('Member, Received')->assertDontSee('Member, Missing');
        $this->get('/records/faculty?sort=missing&direction=desc')->assertOk()
            ->assertSee('Member, Missing');
        $this->get('/records/faculty?sort=due')->assertOk()->assertSee('Member, Missing');
    }

    public function test_adding_a_document_to_an_assigned_set_notifies_faculty_and_updates_requirements(): void
    {
        $existing = FacultyDocumentType::create(['name' => 'Bio']);
        $new = FacultyDocumentType::create(['name' => 'CV']);
        $set = $this->set('Faculty profile set', [$existing]);
        $faculty = $this->createFaculty();
        $this->assign($faculty, $set);
        $this->assertSame(1, Mail::sent(FacultyDocumentsMail::class)->count());

        $this->put(route('faculty.sets.update', $set), [
            'name' => $set->name,
            'description' => 'Updated set',
            'document_type_ids' => [$existing->id, $new->id],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('faculty_assignment_documents', [
            'assignment_id' => $faculty->setAssignments()->firstOrFail()->id,
            'document_type_id' => $new->id,
        ]);
        $this->assertSame(2, Mail::sent(FacultyDocumentsMail::class)->count());
        $this->assertStringContainsString('CV', Mail::sent(FacultyDocumentsMail::class)->last()->render());
        $this->get(route('faculty.show', $faculty))->assertOk()->assertSee('2 missing');
    }

    public function test_document_types_and_sets_can_be_edited_archived_and_restored_without_losing_history(): void
    {
        $identity = FacultyDocumentType::create(['name' => 'Government ID']);
        $resume = FacultyDocumentType::create(['name' => 'Resume']);
        $set = $this->set('Onboarding', [$identity, $resume]);
        $faculty = $this->createFaculty();
        $this->assign($faculty, $set);
        $assignment = $faculty->setAssignments()->firstOrFail();
        $token = $faculty->fresh()->uploadToken();
        $this->post("/faculty-documents/{$token}/{$identity->id}", [
            'document' => $this->pdf('id.pdf'),
        ])->assertRedirect();
        $upload = FacultyDocumentUpload::where('faculty_id', $faculty->id)
            ->where('document_type_id', $identity->id)->firstOrFail();

        $this->put(route('faculty.document-types.update', $identity), [
            'name' => 'Photo ID',
            'instructions' => 'Upload a clear image.',
            'set_ids' => [$set->id],
        ])->assertSessionHasNoErrors();
        $this->put(route('faculty.sets.update', $set), [
            'name' => 'Staff onboarding',
            'description' => 'Required onboarding records.',
            'document_type_ids' => [$identity->id, $resume->id],
        ])->assertSessionHasNoErrors();
        $this->assertSame('Staff onboarding', $set->fresh()->name);
        $this->assertDatabaseHas('faculty_assignment_documents', [
            'assignment_id' => $assignment->id,
            'document_type_id' => $identity->id,
        ]);
        $this->assertDatabaseHas('faculty_document_uploads', ['id' => $upload->id]);

        $this->delete(route('faculty.document-types.archive', $identity))->assertRedirect();
        $this->assertNotNull($identity->fresh()->archived_at);
        $this->assertDatabaseHas('faculty_document_set_items', [
            'set_id' => $set->id,
            'document_type_id' => $identity->id,
        ]);
        $this->assertDatabaseHas('faculty_assignment_documents', [
            'assignment_id' => $assignment->id,
            'document_type_id' => $identity->id,
        ]);
        $this->assertDatabaseHas('faculty_document_uploads', ['id' => $upload->id]);

        $secondFaculty = $this->createFaculty('Second');
        $this->assign($secondFaculty, $set->fresh());
        $secondAssignment = $secondFaculty->setAssignments()->firstOrFail();
        $this->assertDatabaseMissing('faculty_assignment_documents', [
            'assignment_id' => $secondAssignment->id,
            'document_type_id' => $identity->id,
        ]);

        $this->post(route('faculty.document-types.restore', $identity))->assertRedirect();
        $this->assertNull($identity->fresh()->archived_at);
        $thirdFaculty = $this->createFaculty('Third');
        $this->assign($thirdFaculty, $set->fresh());
        $thirdAssignment = $thirdFaculty->setAssignments()->firstOrFail();
        $this->assertDatabaseHas('faculty_assignment_documents', [
            'assignment_id' => $thirdAssignment->id,
            'document_type_id' => $identity->id,
        ]);

        $this->delete(route('faculty.sets.archive', $set))->assertRedirect();
        $this->assertNotNull($set->fresh()->archived_at);
        $extraType = FacultyDocumentType::create(['name' => 'Archived set test type']);
        $this->put(route('faculty.document-types.update', $extraType), [
            'name' => $extraType->name,
            'set_ids' => [$set->id],
        ])->assertSessionHasErrors('set_ids');
        $this->assertDatabaseMissing('faculty_document_set_items', [
            'set_id' => $set->id,
            'document_type_id' => $extraType->id,
        ]);
        $fourthFaculty = $this->createFaculty('Fourth');
        $this->post(route('faculty.assignments.store', $fourthFaculty), [
            'set_id' => $set->id,
            'due_date' => today()->addDays(10)->toDateString(),
        ])->assertSessionHasErrors('set_id');
        $this->assertSame(0, $fourthFaculty->setAssignments()->count());

        $this->post(route('faculty.sets.restore', $set))->assertRedirect();
        $this->assertNull($set->fresh()->archived_at);
        $this->assign($fourthFaculty, $set->fresh());
        $this->get(route('faculty.sets'))->assertOk()
            ->assertSee('Save document type')->assertSee('Archive')->assertSee('Document types');
    }

    public function test_removing_a_type_from_a_set_keeps_existing_assignment_requirement_and_upload(): void
    {
        $identity = FacultyDocumentType::create(['name' => 'Identity']);
        $resume = FacultyDocumentType::create(['name' => 'Resume']);
        $set = $this->set('Application', [$identity, $resume]);
        $faculty = $this->createFaculty();
        $this->assign($faculty, $set);
        $assignment = $faculty->setAssignments()->firstOrFail();
        $token = $faculty->fresh()->uploadToken();
        $this->post("/faculty-documents/{$token}/{$identity->id}", [
            'document' => $this->pdf('identity.pdf'),
        ])->assertRedirect();
        $upload = FacultyDocumentUpload::where('faculty_id', $faculty->id)
            ->where('document_type_id', $identity->id)->firstOrFail();

        $this->put(route('faculty.sets.update', $set), [
            'name' => $set->name,
            'description' => $set->description,
            'document_type_ids' => [$resume->id],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('faculty_document_set_items', [
            'set_id' => $set->id,
            'document_type_id' => $identity->id,
        ]);
        $this->assertDatabaseHas('faculty_assignment_documents', [
            'assignment_id' => $assignment->id,
            'document_type_id' => $identity->id,
        ]);
        $this->assertDatabaseHas('faculty_document_uploads', ['id' => $upload->id]);
    }

    private function createFaculty(string $firstName = 'Faculty'): Faculty
    {
        $this->post('/records/faculty', [
            'first_name' => $firstName, 'last_name' => 'Member', 'email' => strtolower($firstName).'@example.test',
        ])->assertSessionHasNoErrors();

        return Faculty::where('first_name', $firstName)->firstOrFail();
    }

    private function set(string $name, array $types): FacultyDocumentSet
    {
        $set = FacultyDocumentSet::create(['name' => $name]);
        $set->documentTypes()->sync(collect($types)->pluck('id')->all());

        return $set;
    }

    private function assign(Faculty $faculty, FacultyDocumentSet $set): void
    {
        $this->post(route('faculty.assignments.store', $faculty), [
            'set_id' => $set->id, 'due_date' => today()->addDays(10)->toDateString(),
        ])->assertSessionHasNoErrors();
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    }
}
