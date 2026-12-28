<?php

namespace Tests\Feature;

use App\Faculty\DocumentProgress;
use App\Faculty\FacultyDocumentNotifications;
use App\Http\Controllers\FacultyThirdPartyPortalController;
use App\Models\Faculty;
use App\Models\FacultyDocumentSet;
use App\Models\FacultyDocumentType;
use App\Models\FacultyThirdPartyInvitation;
use App\Models\User;
use App\Workflows\Workflows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FacultyThirdPartyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['mail.default' => 'array']);
        $this->actingAs(User::factory()->create(['access_level' => 'records']));
    }

    public function test_recommender_can_save_private_draft_until_final_submission(): void
    {
        [$faculty, $type, $request] = $this->start('recommendation', 1);
        $type->update(['instructions' => 'Please provide your professional perspective.']);
        $facultyToken = $faculty->fresh()->uploadToken();
        auth()->logout();
        $this->post(route('faculty.third-party.invite', [$facultyToken, $request]), [
            'name' => 'Responder', 'email' => 'response@example.test', 'position' => 'Instructor',
        ])->assertSessionHasNoErrors();
        $invitation = FacultyThirdPartyInvitation::firstOrFail();
        $token = $invitation->token();
        $this->post(route('faculty.third-party.draft', $token), [
            'relationship' => 'Private draft text',
            'areas' => ['philosophy' => ['choice' => 'can_comment', 'comment' => 'Draft comment']],
        ])->assertSessionHasNoErrors()->assertSessionHas('draft_saved');
        $this->get(route('faculty.third-party.portal', $token))->assertOk()
            ->assertSee('Private draft text')->assertSee('Draft comment')
            ->assertSee('Please provide your professional perspective.')
            ->assertSeeInOrder(['Your information', 'Areas of experience', 'Supporting documents', 'Sign and submit'])
            ->assertSee('value="can_comment" checked', false)->assertSee('Save draft');
        $this->get(route('faculty.portal.show', $facultyToken))->assertOk()->assertDontSee('Private draft text')->assertDontSee('Draft comment');
        $this->assertSame(1, DocumentProgress::forCurrent($faculty->fresh())['missing_count']);
        $this->assertDatabaseCount('faculty_third_party_submissions', 0);

        $data = ['name' => 'Responder', 'organization' => 'Example', 'relationship' => 'Colleague',
            'signature' => 'Responder', 'confirm' => '1',
            'attachments' => [UploadedFile::fake()->create('private-evidence.pdf', 4, 'application/pdf')]];
        foreach (array_keys(FacultyThirdPartyPortalController::AREAS) as $key) {
            $data['areas'][$key] = ['choice' => 'no_comment'];
        }
        $this->post(route('faculty.third-party.submit', $token), $data)->assertSessionHasNoErrors();
        $this->get(route('faculty.third-party.portal', $token))->assertSee('Your response has been submitted.')
            ->assertDontSee('Save draft')->assertDontSee('Submit final response');
        $this->assertNull($invitation->fresh()->draft_data);
        $this->assertCount(1, $invitation->submissions()->firstOrFail()->attachments);
        $this->get(route('faculty.portal.show', $facultyToken))->assertDontSee('private-evidence.pdf');
        $this->post(route('faculty.third-party.draft', $token), ['relationship' => 'Changed'])->assertStatus(409);
    }

    public function test_support_letter_draft_and_attachments_are_private_and_reviewed(): void
    {
        [$faculty, $type, $request] = $this->start('upload', 1);
        $request->update(['method' => 'letter', 'position' => 'Instructor']);
        $facultyToken = $faculty->fresh()->uploadToken();
        auth()->logout();
        $this->post(route('faculty.third-party.invite', [$facultyToken, $request]), [
            'name' => 'Peer', 'email' => 'peer@example.test',
        ])->assertSessionHasNoErrors();
        $invitation = FacultyThirdPartyInvitation::firstOrFail();
        $token = $invitation->token();
        $this->post(route('faculty.third-party.draft', $token), [
            'response' => 'Private draft support',
        ])->assertSessionHasNoErrors();
        $this->get(route('faculty.third-party.portal', $token))->assertSee('Private draft support')
            ->assertSeeInOrder(['Your information', 'Letter of support', 'Supporting documents', 'Sign and submit'])
            ->assertDontSee('Areas of experience');
        $this->get(route('faculty.portal.show', $facultyToken))->assertDontSee('Private draft support');
        $this->post(route('faculty.third-party.submit', $token), [
            'name' => 'Peer', 'response' => 'Private final support', 'signature' => 'Peer', 'confirm' => '1',
            'attachments' => [UploadedFile::fake()->create('evidence.pdf', 4, 'application/pdf')],
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, DocumentProgress::forCurrent($faculty->fresh())['unreviewed_count']);
        $this->get(route('faculty.portal.show', $facultyToken))->assertDontSee('Private final support')->assertDontSee('evidence.pdf');
        $this->post(route('faculty.third-party.submit', $token), [
            'name' => 'Peer', 'response' => 'Another response', 'signature' => 'Peer', 'confirm' => '1',
        ])->assertStatus(409);
        $this->actingAs(User::factory()->create(['access_level' => 'records']));
        $uploads = DocumentProgress::forCurrent($faculty->fresh())['assignments']->first()['documents']->first()['uploads'];
        $this->post(route('faculty.uploads.review', [$faculty, $uploads->first()]))->assertRedirect();
        $this->get(route('faculty.index', ['review_status' => 'pending']))
            ->assertOk()->assertSee('Example');
        $this->get(route('faculty.show', $faculty))->assertOk()->assertSee('evidence.pdf');
        $this->post(route('faculty.third-party.reopen', [$faculty, $invitation]))->assertRedirect();
        $this->post(route('faculty.uploads.review', [$faculty, $uploads->last()]))->assertStatus(409);
        auth()->logout();
        $this->post(route('faculty.third-party.submit', $token), [
            'name' => 'Peer', 'response' => 'Revised support', 'signature' => 'Peer', 'confirm' => '1',
            'attachments' => [UploadedFile::fake()->create('revised.pdf', 4, 'application/pdf')],
        ])->assertSessionHasNoErrors();
        $current = DocumentProgress::forCurrent($faculty->fresh())['assignments']->first()['documents']->first()['uploads'];
        $this->assertCount(2, $current);
        $this->assertSame('revised.pdf', $current->last()->original_name);
        $this->actingAs(User::factory()->create(['access_level' => 'records']));
        foreach ($current as $upload) {
            $this->post(route('faculty.uploads.review', [$faculty, $upload]))->assertRedirect();
        }
        $this->assertTrue(DocumentProgress::forCurrent($faculty->fresh())['all_reviewed']);
    }

    public function test_faculty_reminder_lists_pending_recommenders_without_private_responses(): void
    {
        [$faculty, $type, $request] = $this->start('recommendation', 2);
        $token = $faculty->fresh()->uploadToken();
        auth()->logout();
        foreach (['Submitted', 'Waiting'] as $name) {
            $this->post(route('faculty.third-party.invite', [$token, $request]), [
                'name' => $name, 'email' => strtolower($name).'@example.test', 'position' => 'Instructor',
            ])->assertSessionHasNoErrors();
        }
        $first = FacultyThirdPartyInvitation::where('name', 'Submitted')->firstOrFail();
        $data = ['name' => 'Submitted', 'organization' => 'Example', 'relationship' => 'Private relationship',
            'signature' => 'Submitted', 'confirm' => '1'];
        foreach (array_keys(FacultyThirdPartyPortalController::AREAS) as $key) {
            $data['areas'][$key] = ['choice' => 'no_comment'];
        }
        $this->post(route('faculty.third-party.submit', $first->token()), $data)->assertSessionHasNoErrors();
        Mail::mailer()->getSymfonyTransport()->flush();
        app(FacultyDocumentNotifications::class)->send($faculty->fresh(), true, caseId: $request->case_id);
        $mail = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertStringContainsString('Awaiting: Waiting', $mail->getTextBody());
        $this->assertStringContainsString('1 response(s) still needed', $mail->getTextBody());
        $this->assertStringNotContainsString('Awaiting: Submitted', $mail->getTextBody());
        $this->assertStringNotContainsString('Private relationship', $mail->getTextBody());
    }

    public function test_recommendations_require_count_and_review_and_are_confidential(): void
    {
        [$faculty, $type, $request] = $this->start('recommendation', 2);
        $token = $faculty->fresh()->uploadToken();
        auth()->logout();
        Mail::mailer()->getSymfonyTransport()->flush();
        foreach (['one', 'two', 'extra'] as $name) {
            $this->post(route('faculty.third-party.invite', [$token, $request]), [
                'name' => ucfirst($name), 'email' => $name.'@example.test', 'position' => 'Field consultant',
            ])->assertSessionHasNoErrors();
        }
        $this->assertCount(3, Mail::mailer()->getSymfonyTransport()->messages());
        $invitations = FacultyThirdPartyInvitation::orderBy('id')->get();
        $firstToken = $invitations[0]->token();
        $this->get(route('faculty.third-party.portal', $firstToken))->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('Faculty position')
            ->assertSee('Typed signature')->assertSee('No comment');
        $this->post(route('faculty.third-party.submit', $firstToken), [])->assertSessionHasErrors('relationship');
        $data = ['name' => 'One', 'organization' => 'Example', 'relationship' => 'Professional colleague',
            'signature' => 'One', 'confirm' => '1', 'additional_comments' => 'Private recommendation words'];
        foreach (array_keys(FacultyThirdPartyPortalController::AREAS) as $key) {
            $data['areas'][$key] = ['choice' => 'no_comment'];
        }
        $invalid = $data;
        $invalid['areas']['philosophy']['comment'] = 'Contradictory comment';
        $this->post(route('faculty.third-party.submit', $firstToken), $invalid)
            ->assertSessionHasErrors('areas.philosophy.comment');
        $this->assertDatabaseCount('faculty_third_party_submissions', 0);
        $this->post(route('faculty.third-party.submit', $firstToken), $data)->assertSessionHasNoErrors();
        $this->post(route('faculty.third-party.submit', $firstToken), $data)->assertStatus(409);
        $this->actingAs(User::factory()->create(['access_level' => 'records']))
            ->post(route('faculty.third-party.reopen', [$faculty, $invitations[0]]))->assertRedirect();
        auth()->logout();
        $this->post(route('faculty.third-party.submit', $firstToken), $data)->assertSessionHasNoErrors();
        $this->post(route('faculty.third-party.submit', $invitations[1]->token()), $data)->assertSessionHasNoErrors();
        $this->get(route('faculty.portal.show', $token))->assertOk()->assertDontSee('Private recommendation words');
        $progress = DocumentProgress::forCurrent($faculty->fresh());
        $this->assertSame(0, $progress['missing_count']);
        $this->assertSame(2, $progress['unreviewed_count']);
        $this->assertFalse($progress['all_reviewed']);
        $this->actingAs(User::factory()->create(['access_level' => 'records']))
            ->get(route('faculty.index', ['missing' => 'no', 'review_status' => 'pending']))
            ->assertOk()->assertViewHas('outstandingCount', 0)->assertSee('Example');
        auth()->logout();
        Mail::mailer()->getSymfonyTransport()->flush();
        Artisan::call('faculty:send-document-reminders');
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());

        $records = User::factory()->create(['access_level' => 'records']);
        $this->actingAs($records)->get(route('forms.index'))->assertOk()->assertSee('Confidential faculty recommendations');
        $currentUploads = DocumentProgress::forCurrent($faculty->fresh())['assignments']->first()['documents']->first()['uploads'];
        foreach ($currentUploads as $upload) {
            $this->post(route('faculty.uploads.review', [$faculty, $upload]))->assertRedirect();
        }
        $this->assertTrue(DocumentProgress::forCurrent($faculty->fresh())['all_reviewed']);
        $archive = $this->get(route('faculty.assignments.download', [$faculty, $faculty->setAssignments()->firstOrFail()]))
            ->assertDownload('faculty-'.$faculty->id.'-requirements.zip');
        $archivePath = $archive->baseResponse->getFile()->getPathname();
        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($archivePath));
            $this->assertSame(2, $zip->numFiles);
            $this->assertStringStartsWith('%PDF-', $zip->getFromIndex(0));
            $zip->close();
        } finally {
            if (is_file($archivePath)) {
                unlink($archivePath);
            }
        }
        $this->actingAs(User::factory()->create(['access_level' => 'billing_no_reports']))
            ->get(route('forms.index'))->assertOk()->assertDontSee('Confidential faculty recommendations');
        $this->get(route('faculty.uploads.download', [$faculty, $faculty->uploads()->firstOrFail()]))->assertForbidden();
    }

    public function test_replacement_revokes_link_and_requires_new_response(): void
    {
        [$faculty, $type, $request] = $this->start('upload', 1);
        $token = $faculty->fresh()->uploadToken();
        auth()->logout();
        $this->post(route('faculty.third-party.invite', [$token, $request]), [
            'name' => 'First', 'email' => 'first@example.test',
        ])->assertSessionHasNoErrors();
        $old = FacultyThirdPartyInvitation::firstOrFail();
        $oldToken = $old->token();
        $this->post(route('faculty.third-party.submit', $oldToken), [
            'document' => UploadedFile::fake()->create('response.pdf', 4, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $this->post(route('faculty.third-party.replace', [$token, $old]), [
            'name' => 'Second', 'email' => 'second@example.test',
        ])->assertSessionHasNoErrors();
        $this->get(route('faculty.third-party.portal', $oldToken))->assertStatus(410);
        $this->assertSame(1, DocumentProgress::forCurrent($faculty->fresh())['missing_count']);
        $this->assertDatabaseCount('faculty_third_party_submissions', 1);
    }

    public function test_reminders_pause_and_expired_links_are_reissued(): void
    {
        [$faculty, $type, $request] = $this->start('upload', 1);
        $token = $faculty->fresh()->uploadToken();
        auth()->logout();
        $this->get(route('faculty.portal.show', $token))->assertOk()->assertSee('Invite third party');
        $this->post(route('faculty.third-party.invite', [$token, $request]), [
            'name' => 'Responder', 'email' => 'response@example.test',
        ])->assertSessionHasNoErrors();
        $invitation = FacultyThirdPartyInvitation::firstOrFail();
        $this->get(route('faculty.portal.show', $token))->assertOk()->assertSee('Replace this person');
        $oldToken = $invitation->token();
        $invitation->update(['expires_at' => now()->subDay(), 'last_sent_at' => now()->subDays(3)]);
        $run = $request->documentCase->workflowRun;
        $run->update(['status' => 'paused']);
        Mail::mailer()->getSymfonyTransport()->flush();
        Artisan::call('faculty:send-document-reminders');
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
        $run->update(['status' => 'active']);
        Artisan::call('faculty:send-document-reminders');
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
        $this->assertNotSame($oldToken, $invitation->fresh()->token());
        $this->get(route('faculty.third-party.portal', $oldToken))->assertNotFound();
    }

    public function test_cancelled_workflow_disables_invitation_and_staff_actions_are_restricted(): void
    {
        [$faculty, $type, $request] = $this->start('upload', 1);
        $token = $faculty->fresh()->uploadToken();
        auth()->logout();
        $this->post(route('faculty.third-party.invite', [$token, $request]), [
            'name' => 'Responder', 'email' => 'response@example.test',
        ])->assertSessionHasNoErrors();
        $invitation = FacultyThirdPartyInvitation::firstOrFail();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin);
        $this->get(route('faculty.show', $faculty))->assertOk()->assertDontSee('Invite third party')
            ->assertDontSee('Replace this person');
        $this->post("/records/faculty/{$faculty->id}/third-party/{$request->id}/invitations", [
            'name' => 'Other', 'email' => 'other@example.test',
        ])->assertNotFound();
        $this->post("/records/faculty/{$faculty->id}/third-party/invitations/{$invitation->id}/replace", [
            'name' => 'Other', 'email' => 'other@example.test',
        ])->assertNotFound();
        $this->assertDatabaseCount('faculty_third_party_invitations', 1);
        Workflows::cancelRun($request->documentCase->workflowRun, 'Cancelled by Records.', $admin);
        auth()->logout();
        $this->get(route('faculty.third-party.portal', $invitation->token()))->assertStatus(410);
    }

    public function test_cancelled_email_is_reported_and_left_due_for_retry(): void
    {
        [$faculty, $type, $request] = $this->start('upload', 1);
        $token = $faculty->fresh()->uploadToken();
        auth()->logout();
        Event::listen(MessageSending::class, fn () => false);
        $this->post(route('faculty.third-party.invite', [$token, $request]), [
            'name' => 'Responder', 'email' => 'response@example.test',
        ])->assertStatus(500);
        $invitation = FacultyThirdPartyInvitation::firstOrFail();
        $this->assertNull($invitation->last_sent_at);
        Event::forget(MessageSending::class);
        Mail::mailer()->getSymfonyTransport()->flush();
        Artisan::call('faculty:send-document-reminders');
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
        $this->assertNotNull($invitation->fresh()->last_sent_at);
    }

    public function test_file_replacement_and_cycle_isolation_preserve_history(): void
    {
        [$faculty, $type, $request] = $this->start('upload', 1);
        $token = $faculty->fresh()->uploadToken();
        auth()->logout();
        $this->post(route('faculty.third-party.invite', [$token, $request]), [
            'name' => 'Responder', 'email' => 'response@example.test',
        ])->assertSessionHasNoErrors();
        $invitation = FacultyThirdPartyInvitation::firstOrFail();
        $responseToken = $invitation->token();
        $file = fn () => UploadedFile::fake()->create('response.pdf', 4, 'application/pdf');
        $this->post(route('faculty.third-party.submit', $responseToken), ['document' => $file()])->assertSessionHasNoErrors();
        $this->get(route('faculty.third-party.portal', $responseToken))->assertOk()->assertSee('Replace response file');
        $this->post(route('faculty.third-party.submit', $responseToken), ['document' => $file()])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('faculty_third_party_submissions', 2);
        $this->actingAs(User::factory()->create(['access_level' => 'records']));
        $this->get(route('faculty.show', $faculty))->assertOk()->assertSee('Third-party response history');
        $currentUpload = $invitation->submissions()->latest('id')->firstOrFail()->upload;
        $this->post(route('faculty.uploads.review', [$faculty, $currentUpload]))->assertRedirect();
        $run = $request->documentCase->workflowRun;
        Workflows::advance($run->id);
        $this->assertSame('completed', $run->fresh()->status);
        $set = $faculty->setAssignments()->firstOrFail()->set;
        $this->post(route('faculty.assignments.store', $faculty), [
            'set_id' => $set->id, 'due_date' => today()->addDays(30)->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, DocumentProgress::forCurrent($faculty->fresh())['missing_count']);
    }

    public function test_configuration_updates_active_requests_but_not_completed_cycles(): void
    {
        [$faculty, $type, $request] = $this->start('upload', 1);
        $set = $faculty->setAssignments()->firstOrFail()->set;
        $this->put(route('faculty.document-types.update', $type), [
            'name' => $type->name, 'provider' => 'third_party', 'third_party_count' => 3,
            'third_party_reminder_days' => 5, 'third_party_method' => 'upload', 'set_ids' => [$set->id],
        ])->assertSessionHasNoErrors();
        $this->assertSame(3, $request->fresh()->required_count);
        $this->assertSame(5, $request->fresh()->reminder_days);
        $request->documentCase->workflowRun->update(['status' => 'completed']);
        $this->put(route('faculty.document-types.update', $type), [
            'name' => $type->name, 'provider' => 'third_party', 'third_party_count' => 4,
            'third_party_reminder_days' => 7, 'third_party_method' => 'upload', 'set_ids' => [$set->id],
        ])->assertSessionHasNoErrors();
        $this->assertSame(3, $request->fresh()->required_count);
        $this->assertSame(5, $request->fresh()->reminder_days);
    }

    public function test_shared_type_uses_one_request_earliest_due_date_and_attached_pdf(): void
    {
        $this->post(route('faculty.document-types.store'), [
            'name' => 'Reference', 'provider' => 'third_party', 'third_party_count' => 1,
            'third_party_reminder_days' => 3, 'third_party_method' => 'upload',
            'third_party_pdf' => UploadedFile::fake()->create('blank.pdf', 4, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $type = FacultyDocumentType::where('name', 'Reference')->firstOrFail();
        $faculty = Faculty::create(['first_name' => 'Example', 'last_name' => 'Faculty', 'email' => 'faculty@example.test']);
        foreach ([30, 10] as $days) {
            $set = FacultyDocumentSet::create(['name' => 'Set '.$days, 'reminder_frequency' => 1]);
            $set->documentTypes()->attach($type);
            $this->post(route('faculty.assignments.store', $faculty), [
                'set_id' => $set->id, 'due_date' => today()->addDays($days)->toDateString(),
            ])->assertSessionHasNoErrors();
        }
        $request = $faculty->documentCases()->firstOrFail()->thirdPartyRequests()->firstOrFail();
        $this->assertDatabaseCount('faculty_third_party_requests', 1);
        $token = $faculty->fresh()->uploadToken();
        auth()->logout();
        Mail::mailer()->getSymfonyTransport()->flush();
        $this->post(route('faculty.third-party.invite', [$token, $request]), [
            'name' => 'Responder', 'email' => 'responder@example.test',
        ])->assertSessionHasNoErrors();
        $mail = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertStringContainsString(today()->addDays(10)->format('M j, Y'), $mail->getTextBody());
        $this->assertCount(1, $mail->getAttachments());
        $this->assertStringContainsString('Private response link', $mail->getTextBody());
    }

    public function test_online_recommendation_requires_third_party_provider_and_appears_on_faculty_portal(): void
    {
        $this->post(route('faculty.document-types.store'), [
            'name' => 'Misconfigured recommendation', 'provider' => 'faculty',
            'third_party_method' => 'recommendation',
        ])->assertSessionHasErrors('provider');
        $this->assertDatabaseMissing('faculty_document_types', ['name' => 'Misconfigured recommendation']);

        $this->post(route('faculty.document-types.store'), [
            'name' => 'Recommendation', 'provider' => 'faculty', 'third_party_method' => 'upload',
        ])->assertSessionHasNoErrors();
        $type = FacultyDocumentType::where('name', 'Recommendation')->firstOrFail();
        $set = FacultyDocumentSet::create(['name' => 'Recommendation set', 'reminder_frequency' => 1]);
        $set->documentTypes()->attach($type);
        $faculty = Faculty::create(['first_name' => 'Example', 'last_name' => 'Faculty', 'email' => 'faculty@example.test']);
        $this->post(route('faculty.assignments.store', $faculty), [
            'set_id' => $set->id, 'due_date' => today()->addDays(30)->toDateString(),
        ])->assertSessionHasNoErrors();
        $type->update(['third_party_method' => 'recommendation']);
        $this->put(route('faculty.document-types.update', $type), [
            'name' => $type->name, 'provider' => 'third_party',
            'third_party_method' => 'recommendation', 'third_party_count' => 2,
            'third_party_reminder_days' => 1, 'set_ids' => [$set->id],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('faculty_document_types', ['id' => $type->id, 'third_party' => true]);
        $this->assertDatabaseHas('faculty_third_party_requests', [
            'case_id' => $faculty->documentCases()->firstOrFail()->id, 'document_type_id' => $type->id,
        ]);
        $token = $faculty->fresh()->uploadToken();
        auth()->logout();

        $this->get(route('faculty.portal.show', $token))->assertOk()
            ->assertSee('Faculty position')->assertSee('Third-party name')
            ->assertSee('Invite third party')->assertDontSee('Add file(s)');
    }

    private function start(string $method, int $count): array
    {
        $this->post(route('faculty.document-types.store'), [
            'name' => 'Third-party response', 'provider' => 'third_party', 'third_party_count' => $count,
            'third_party_reminder_days' => 2, 'third_party_method' => $method,
        ])->assertSessionHasNoErrors();
        $type = FacultyDocumentType::where('name', 'Third-party response')->firstOrFail();
        $set = FacultyDocumentSet::create(['name' => 'Requirements', 'reminder_frequency' => 1]);
        $set->documentTypes()->attach($type);
        $faculty = Faculty::create(['first_name' => 'Example', 'last_name' => 'Faculty', 'email' => 'faculty@example.test']);
        $this->post(route('faculty.assignments.store', $faculty), [
            'set_id' => $set->id, 'due_date' => today()->addDays(30)->toDateString(),
        ])->assertSessionHasNoErrors();
        $case = $faculty->documentCases()->firstOrFail();
        Workflows::advance($case->workflowRun->id);

        return [$faculty, $type, $case->thirdPartyRequests()->firstOrFail()];
    }
}
