<?php

namespace Tests\Feature;

use App\Faculty\DocumentProgress;
use App\Faculty\FacultyDocumentNotifications;
use App\Faculty\FacultyOnboardingNotifications;
use App\Faculty\OnboardingSettings;
use App\Faculty\ThirdPartyRequests;
use App\Http\Controllers\FacultyThirdPartyPortalController;
use App\Models\FacultyDirectory;
use App\Models\FacultyDirectorySource;
use App\Models\FacultyOnboardingCorrection;
use App\Models\FacultyOnboardingForm;
use App\Models\FacultyReferral;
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
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class FacultyOnboardingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_completed_onboarding_transfers_public_data_once_and_cannot_be_reopened(): void
    {
        [$referral, $faculty, $records] = $this->completedFile();
        $credential = $faculty->uploads()->whereHas('documentType', fn ($query) => $query->where('onboarding_key', 'montessori-credential'))->firstOrFail();
        $credential->update(['credential_level' => 'EC', 'credential_affiliation' => 'AMS', 'credential_program' => 'Example Training']);
        $chart = $faculty->uploads()->whereHas('documentType', fn ($query) => $query->where('onboarding_key', 'pd-chart'))->firstOrFail();
        FacultyOnboardingForm::create(['case_id' => $referral->case_id, 'document_type_id' => $chart->document_type_id,
            'file_group_id' => $chart->file_group_id, 'data' => ['entries' => [
                ['date' => '2020-2022', 'description' => 'Education workshop', 'activity' => 'Workshop', 'hours' => 4],
            ]]]);
        $this->post(route('faculty-referrals.approve', $referral))->assertSessionHasNoErrors();
        Workflows::advance($referral->documentCase->workflowRun->id);
        $person = FacultyDirectory::firstOrFail();
        $this->assertSame('Example Candidate', $person->name);
        $this->assertSame('candidate@example.test', $person->personal_email);
        $this->assertSame('active', $person->status);
        $this->assertDatabaseHas('faculty_directory_details', ['directory_id' => $person->id, 'kind' => 'credential',
            'name' => 'EC', 'affiliation' => 'AMS', 'program' => 'Example Training']);
        $this->assertDatabaseHas('faculty_directory_details', ['directory_id' => $person->id, 'kind' => 'professional_development',
            'start_date' => '2020', 'end_date' => '2022']);
        $this->assertStringNotContainsString('recommendation-attachment', json_encode($person->toArray()));
        Workflows::advance($referral->documentCase->workflowRun->id);
        $this->assertSame(1, FacultyDirectory::count());
        $this->assertSame(1, FacultyDirectorySource::where('source_key', 'onboarding:'.$referral->case_id)->count());
        $this->post(route('faculty-referrals.corrections', $referral), [
            'document_type_id' => $credential->document_type_id, 'instructions' => 'Replace credential.',
        ])->assertStatus(409);
        $this->get(route('faculty-referrals.show', $referral))->assertDontSee('Request candidate correction');
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->get(route('workflows.runs.show', $referral->documentCase->workflowRun))
            ->assertDontSee('Send back to an earlier stage')
            ->assertSee('Completed onboarding cannot be reopened.');
        $this->actingAs($admin)->post(route('workflows.runs.send-back', $referral->documentCase->workflowRun), [
            'step' => 'collect-documents', 'note' => 'Try to reopen', 'confirm' => '1',
        ])->assertSessionHasErrors('run');
        $this->assertSame('completed', $referral->documentCase->workflowRun->fresh()->status);
    }

    public function test_completed_onboarding_with_a_match_is_queued_for_review(): void
    {
        [$referral] = $this->completedFile();
        $existing = FacultyDirectory::create(['name' => 'Candidate, Example', 'personal_email' => 'candidate@example.test', 'status' => 'inactive']);
        $this->post(route('faculty-referrals.approve', $referral))->assertSessionHasNoErrors();
        Workflows::advance($referral->documentCase->workflowRun->id);
        $this->assertSame('completed', $referral->documentCase->workflowRun->fresh()->status);
        $this->assertSame('inactive', $existing->fresh()->status);
        $this->assertSame(1, FacultyDirectory::count());
        $source = FacultyDirectorySource::where('source_key', 'onboarding:'.$referral->case_id)->firstOrFail();
        $this->assertSame('pending', $source->state);
        $this->assertStringNotContainsString('recommendation', json_encode($source->payload));
    }

    public function test_candidate_instructions_are_not_shown_to_onboarding_recommenders(): void
    {
        [, $faculty] = $this->completedFile();
        $invitation = FacultyThirdPartyInvitation::firstOrFail();
        auth()->logout();
        $this->get(route('faculty.portal.show', $faculty->uploadToken()))
            ->assertSee('Invite at least two recommenders.');
        $this->get(route('faculty.third-party.portal', $invitation->token()))
            ->assertOk()->assertDontSee('Invite at least two recommenders.');
    }

    public function test_credentials_require_valid_details_and_are_uploaded_one_at_a_time(): void
    {
        [$referral, $faculty] = $this->completedFile();
        $type = $faculty->setAssignments()->firstOrFail()->requirements()->whereHas('documentType', fn ($query) => $query->where('onboarding_key', 'montessori-credential'))->firstOrFail()->documentType;
        $legacy = $faculty->uploads()->where('document_type_id', $type->id)->firstOrFail();
        $legacy->update(['file_group_id' => null]);
        $token = $faculty->uploadToken();
        $url = route('faculty.portal.upload', [$token, $type]);
        auth()->logout();
        $this->get(route('faculty.portal.show', $token))->assertOk()
            ->assertSeeInOrder(['Current document set', 'Faculty onboarding: Standard', 'Montessori credentials'])
            ->assertSee('Upload each credential separately')
            ->assertSee($legacy->original_name);
        $count = $faculty->uploads()->count();
        $paths = Storage::disk('local')->allFiles();
        $this->post($url, ['document' => UploadedFile::fake()->create('credential.pdf', 5, 'application/pdf')])
            ->assertSessionHasErrors(['credential_level', 'credential_affiliation', 'credential_program']);
        $this->post($url, [
            'document' => UploadedFile::fake()->create('credential.pdf', 5, 'application/pdf'),
            'credential_level' => 'Invalid', 'credential_affiliation' => 'Invalid', 'credential_program' => str_repeat('x', 129),
        ])->assertSessionHasErrors(['credential_level', 'credential_affiliation', 'credential_program']);
        $details = ['credential_level' => 'I/T', 'credential_affiliation' => 'AMI', 'credential_program' => str_repeat('P', 128)];
        $this->post($url, $details + ['documents' => [
            UploadedFile::fake()->create('first.pdf', 5, 'application/pdf'),
            UploadedFile::fake()->create('second.pdf', 5, 'application/pdf'),
        ]])->assertSessionHasErrors('documents');
        $this->assertSame($count, $faculty->uploads()->count());
        $this->assertSame($paths, Storage::disk('local')->allFiles());

        $this->post($url, $details + ['document' => UploadedFile::fake()->create('first.pdf', 5, 'application/pdf')])
            ->assertSessionHasNoErrors();
        $this->post($url, [
            'document' => UploadedFile::fake()->create('second.pdf', 5, 'application/pdf'),
            'credential_level' => 'EC', 'credential_affiliation' => 'AMS', 'credential_program' => 'Second program',
        ])->assertSessionHasNoErrors();
        $uploads = $faculty->uploads()->where('document_type_id', $type->id)->orderBy('id')->get();
        $this->assertCount(3, $uploads);
        $this->assertNull($uploads[0]->credential_level);
        $this->assertNotSame($uploads[1]->file_group_id, $uploads[2]->file_group_id);
        $this->assertSame(str_repeat('P', 128), $uploads[1]->credential_program);
        $this->get(route('faculty.portal.show', $token))->assertSee('Credential level: I/T')
            ->assertSee('Second program')->assertSee('first.pdf')->assertSee('second.pdf');

        $referral->update(['status' => 'approved']);
        $this->post($url, $details + ['document' => UploadedFile::fake()->create('locked.pdf', 5, 'application/pdf')])
            ->assertStatus(409);
        $this->get(route('faculty.portal.show', $token))->assertSee('portal is locked')->assertDontSee('Add credential');
        $this->assertSame($count + 2, $faculty->uploads()->count());
    }

    public function test_credential_replacements_are_versioned_visible_and_included_in_the_approved_archive(): void
    {
        [$referral, $faculty, $records] = $this->completedFile();
        $type = $faculty->setAssignments()->firstOrFail()->requirements()->whereHas('documentType', fn ($query) => $query->where('onboarding_key', 'montessori-credential'))->firstOrFail()->documentType;
        $legacy = $faculty->uploads()->where('document_type_id', $type->id)->firstOrFail();
        $legacy->update(['file_group_id' => null]);
        $token = $faculty->uploadToken();
        auth()->logout();
        $this->post(route('faculty.portal.upload', [$token, $type]), [
            'replace_group' => 'legacy', 'document' => UploadedFile::fake()->create('replacement.pdf', 5, 'application/pdf'),
            'credential_level' => 'EL I-II', 'credential_affiliation' => 'MEPI', 'credential_program' => 'A & B Program',
        ])->assertSessionHasNoErrors();
        $replacement = $faculty->uploads()->where('document_type_id', $type->id)->latest('id')->firstOrFail();
        $this->assertNull($replacement->file_group_id);
        $this->assertNull($legacy->fresh()->credential_level);
        $this->get(route('faculty.portal.show', $token))->assertSee('A &amp; B Program', false)
            ->assertSee('value="EL I-II" selected', false);
        $this->actingAs($records)->get(route('faculty.show', $faculty))->assertSee('EL I-II')->assertSee('MEPI')->assertSee('A &amp; B Program', false);
        $this->actingAs(User::factory()->create(['access_level' => 'education']))
            ->get(route('faculty-referrals.show', $referral))->assertSee('EL I-II')->assertSee('MEPI')->assertSee('A &amp; B Program', false);
        $this->actingAs($records)->post(route('faculty.uploads.review', [$faculty, $replacement]))->assertRedirect();
        $this->post(route('faculty-referrals.approve', $referral))->assertSessionHasNoErrors();
        $response = $this->get(route('faculty-referrals.archive', $referral))->assertDownload();
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $details = json_decode($zip->getFromName('credential-details.json'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertCount(1, $details);
            $this->assertSame('EL I-II', $details[0]['level']);
            $this->assertSame('MEPI', $details[0]['affiliation']);
            $this->assertSame('A & B Program', $details[0]['program']);
            $this->assertStringContainsString('replacement.pdf', $details[0]['file']);
            $this->assertNotFalse($zip->locateName($details[0]['file']));
            $zip->close();
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_records_can_replace_onboarding_pathway_and_preserve_submissions(): void
    {
        [$referral, $faculty] = $this->completedFile();
        $assignment = $faculty->setAssignments()->firstOrFail();
        $invitation = FacultyThirdPartyInvitation::firstOrFail();
        $oldToken = $invitation->token();
        $oldUpload = $invitation->submissions()->firstOrFail()->upload;
        $resume = $faculty->uploads()->whereHas('documentType', fn ($query) => $query->where('onboarding_key', 'resume'))->firstOrFail();
        $this->get(route('faculty.show', $faculty))->assertOk()
            ->assertSeeInOrder(['Faculty information', 'Current document set', 'Faculty onboarding: Standard', 'Replace existing document set', 'Document portal link']);
        Mail::mailer()->getSymfonyTransport()->flush();
        $this->post(route('faculty.assignments.replace', [$faculty, $assignment]), [
            'pathway' => 'portfolio', 'due_date' => today()->addDays(35)->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->assertSame('portfolio', $referral->fresh()->pathway);
        $this->assertSame('Faculty onboarding: Portfolio', $assignment->fresh()->set->name);
        $this->assertNotNull($referral->fresh()->invitation_notified_at);
        $this->assertFalse($referral->fresh()->requirements_changed);
        $this->assertNotNull($resume->fresh()->reviewed_at);
        $this->assertDatabaseHas('faculty_document_uploads', ['id' => $oldUpload->id]);
        $mail = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $this->assertStringContainsString('requirements have changed', $mail->getSubject());
        $this->assertStringContainsString('updated requirements', $mail->getTextBody());
        $this->get(route('faculty.show', $faculty))->assertOk()->assertSee('recommendation-attachment.pdf');
        $this->get(route('faculty.third-party.portal', $oldToken))->assertStatus(410);
        $this->post(route('faculty.assignments.replace', [$faculty, $assignment]), [
            'pathway' => 'standard', 'due_date' => today()->addDays(35)->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->assertSame('standard', $referral->fresh()->pathway);
        $this->assertTrue(DocumentProgress::for($faculty->fresh(), $referral->case_id)['all_reviewed']);
        $this->assertSame($oldUpload->id, $invitation->fresh()->submissions()->firstOrFail()->upload_id);
        $this->assertDatabaseCount('faculty_third_party_invitations', 2);
        $this->assertDatabaseHas('workflow_events', ['workflow_run_id' => $referral->documentCase->workflowRun->id, 'action' => 'updated']);
    }

    public function test_replacement_notification_is_retried_and_locked_or_ineligible_cases_are_rejected(): void
    {
        [$referral, $faculty, $records] = $this->completedFile();
        $assignment = $faculty->setAssignments()->firstOrFail();
        $url = route('faculty.assignments.replace', [$faculty, $assignment]);
        $data = ['pathway' => 'portfolio', 'due_date' => today()->addDays(30)->toDateString()];
        $this->actingAs(User::factory()->create(['access_level' => 'education']))->post($url, $data)->assertForbidden();
        $this->actingAs($records);
        $referral->update(['level' => 'elementary']);
        $this->post($url, $data)->assertSessionHasErrors('pathway');
        $this->assertSame('standard', $referral->fresh()->pathway);
        $referral->update(['level' => 'early-childhood', 'status' => 'corrections']);
        $this->post($url, $data)->assertStatus(409);
        $referral->update(['status' => 'collecting']);
        Event::listen(MessageSending::class, fn () => false);
        $response = $this->post($url, $data);
        $this->assertSame('portfolio', $referral->fresh()->pathway);
        $response->assertSessionHasErrors('notification');
        $this->assertNull($referral->fresh()->invitation_notified_at);
        $this->assertTrue($referral->fresh()->requirements_changed);
        Event::forget(MessageSending::class);
        Mail::mailer()->getSymfonyTransport()->flush();
        $this->assertSame(0, Artisan::call('faculty:send-onboarding-notifications'));
        $this->assertNotNull($referral->fresh()->invitation_notified_at);
        $this->assertStringContainsString('requirements have changed', Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage()->getSubject());
    }

    public function test_old_invitation_send_cannot_mark_a_new_requirement_version_notified(): void
    {
        [$referral] = $this->completedFile();
        $referral = $referral->fresh();
        $referral->update(['invitation_notified_at' => null, 'invitation_claimed_at' => null]);
        Event::listen(MessageSending::class, function () use ($referral) {
            $referral->fresh()->update([
                'invitation_version' => $referral->invitation_version + 1,
                'requirements_changed' => true, 'invitation_notified_at' => null, 'invitation_claimed_at' => null,
            ]);
        });
        $this->assertFalse(app(FacultyOnboardingNotifications::class)->invitation($referral));
        $this->assertNull($referral->fresh()->invitation_notified_at);
        $this->assertTrue($referral->fresh()->requirements_changed);
        Event::forget(MessageSending::class);
        $this->assertTrue(app(FacultyOnboardingNotifications::class)->invitation($referral->fresh()));
        $this->assertNotNull($referral->fresh()->invitation_notified_at);
    }

    public function test_review_approval_corrections_and_archive_are_private_and_case_scoped(): void
    {
        [$referral, $faculty, $records] = $this->completedFile();
        $type = $faculty->setAssignments()->firstOrFail()->requirements()->whereHas('documentType', fn ($query) => $query->where('onboarding_key', 'signed-contract'))->firstOrFail()->documentType;
        $old = $faculty->uploads()->where('document_type_id', $type->id)->firstOrFail();
        $old->update(['reviewed_at' => null]);
        $this->post(route('faculty-referrals.approve', $referral))->assertSessionHasErrors('approval');
        $old->update(['reviewed_at' => now(), 'reviewed_by' => $records->id]);
        Storage::disk('local')->delete($old->path);
        $this->post(route('faculty-referrals.approve', $referral))->assertSessionHasErrors('approval');
        Storage::disk('local')->put($old->path, '%PDF-1.4 example');
        Mail::mailer()->getSymfonyTransport()->flush();
        $this->assertSame(0, Artisan::call('faculty:send-onboarding-notifications'));
        $this->assertNotNull($referral->fresh()->ready_notified_at);
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
        $this->assertSame(0, Artisan::call('faculty:send-onboarding-notifications'));
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());

        $education = User::factory()->create(['access_level' => 'education']);
        $this->actingAs($education)->post(route('faculty-referrals.approve', $referral))->assertForbidden();
        $this->actingAs($records)->post(route('faculty-referrals.approve', $referral))->assertSessionHasNoErrors();
        $this->assertSame('approved', $referral->fresh()->status);
        $this->assertNotNull($referral->fresh()->finance_notified_at);
        $assignment = $faculty->setAssignments()->firstOrFail();
        $this->post(route('faculty.uploads.review', [$faculty, $old]))->assertStatus(409);
        $this->delete(route('faculty.assignments.destroy', [$faculty, $assignment]))->assertStatus(409);
        $this->get(route('faculty.assignments.download', [$faculty, $assignment]))->assertStatus(409);
        Storage::disk('local')->delete($old->path);
        $this->get(route('faculty-referrals.archive', $referral))->assertSessionHasErrors('archive');
        Storage::disk('local')->put($old->path, '%PDF-1.4 example');
        Workflows::advance($referral->documentCase->workflowRun->id);
        $this->assertSame('completed', $referral->documentCase->workflowRun->fresh()->status);

        $response = $this->actingAs($education)->get(route('faculty-referrals.archive', $referral))
            ->assertDownload('faculty-onboarding-'.$referral->id.'.zip');
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $names = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $names[] = $zip->getNameIndex($i);
            }
            $zip->close();
            $this->assertTrue(collect($names)->contains(fn ($name) => str_contains($name, 'personalized-contract')));
            $this->assertTrue(collect($names)->contains(fn ($name) => str_contains($name, 'extra-referral')));
            $this->assertTrue(collect($names)->contains(fn ($name) => str_contains($name, 'recommendation-attachment')));
            $this->assertCount(count(array_unique($names)), $names);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $this->actingAs($records)->post(route('faculty-referrals.corrections', $referral), [
            'document_type_id' => $type->id, 'instructions' => 'Please sign the revised contract.',
        ])->assertStatus(409);
    }

    public function test_corrections_remain_available_before_completion(): void
    {
        [$referral, $faculty, $records] = $this->completedFile();
        $type = $faculty->setAssignments()->firstOrFail()->requirements()->whereHas('documentType', fn ($query) => $query->where('onboarding_key', 'signed-contract'))->firstOrFail()->documentType;
        $old = $faculty->uploads()->where('document_type_id', $type->id)->firstOrFail();
        $this->actingAs($records)->post(route('faculty-referrals.corrections', $referral), [
            'document_type_id' => $type->id, 'instructions' => 'Please sign the revised contract.',
        ])->assertSessionHasNoErrors();
        $this->assertSame('corrections', $referral->fresh()->status);
        $this->assertSame('active', $referral->documentCase->workflowRun->fresh()->status);
        $this->get(route('faculty.index', ['missing' => 'yes']))->assertOk()->assertSee('Candidate');
        $this->get(route('faculty-referrals.archive', $referral))->assertStatus(409);
        $this->post(route('faculty-referrals.approve', $referral))->assertSessionHasErrors('approval');
        $token = $faculty->fresh()->uploadToken();
        auth()->logout();
        $this->get(route('faculty.portal.show', $token))->assertSee('Please sign the revised contract.');
        $this->post(route('faculty.portal.upload', [$token, $type]), [
            'replace_group' => $old->file_group_id,
            'document' => UploadedFile::fake()->create('signed-again.pdf', 5, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $this->assertNotNull(FacultyOnboardingCorrection::firstOrFail()->completed_at);
        $new = $faculty->uploads()->where('document_type_id', $type->id)->latest('id')->firstOrFail();
        $this->actingAs($records)->post(route('faculty-referrals.approve', $referral))->assertSessionHasErrors('approval');
        $this->post(route('faculty.uploads.review', [$faculty, $new]))->assertRedirect();
        $invitation = FacultyThirdPartyInvitation::firstOrFail();
        $this->post(route('faculty-referrals.corrections', $referral), [
            'document_type_id' => $invitation->thirdPartyRequest->document_type_id, 'invitation_id' => $invitation->id,
            'instructions' => 'Private recommendation correction.',
        ])->assertSessionHasNoErrors();
        auth()->logout();
        $this->get(route('faculty.portal.show', $token))->assertOk()->assertDontSee('Private recommendation correction.');
        $this->get(route('faculty.third-party.portal', $invitation->fresh()->token()))->assertSee('Private recommendation correction.');
        $data = ['name' => 'Reviewer', 'organization' => 'Example', 'relationship' => 'Colleague',
            'signature' => 'Reviewer', 'confirm' => '1'];
        foreach (array_keys(FacultyThirdPartyPortalController::AREAS) as $key) {
            $data['areas'][$key] = ['choice' => 'no_comment'];
        }
        $this->post(route('faculty.third-party.submit', $invitation->fresh()->token()), $data)->assertSessionHasNoErrors();
        $this->assertNotNull(FacultyOnboardingCorrection::where('invitation_id', $invitation->id)->firstOrFail()->completed_at);
        $current = $invitation->submissions()->latest('id')->firstOrFail()->upload;
        $this->actingAs($records)->post(route('faculty.uploads.review', [$faculty, $current]))->assertRedirect();
        $this->post(route('faculty-referrals.approve', $referral))->assertSessionHasNoErrors();
        $this->assertSame('approved', $referral->fresh()->status);
        $this->assertSame(1, $referral->approvals()->count());
        $this->assertSame(1, $referral->approvals()->whereNotNull('finance_notified_at')->count());
    }

    public function test_failed_finance_notification_is_retained_and_retried(): void
    {
        [$referral] = $this->completedFile();
        $settings = OnboardingSettings::get();
        $admin = User::factory()->create(['is_admin' => true]);
        OnboardingSettings::save([...$settings, 'finance_email' => ''], $admin);
        $this->post(route('faculty-referrals.approve', $referral))->assertSessionHas('status', fn ($message) => str_contains($message, 'not notified'));
        $this->assertSame('approved', $referral->fresh()->status);
        $this->assertNull($referral->fresh()->finance_notified_at);
        OnboardingSettings::save($settings, $admin);
        Mail::mailer()->getSymfonyTransport()->flush();
        $this->assertSame(0, Artisan::call('faculty:send-onboarding-notifications'));
        $this->assertNotNull($referral->fresh()->finance_notified_at);
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_cancelled_candidate_invitation_is_retried(): void
    {
        Storage::fake('local');
        config(['mail.default' => 'array']);
        $admin = User::factory()->create(['is_admin' => true]);
        Storage::disk('local')->put('blank-w9.pdf', '%PDF-1.4 example');
        OnboardingSettings::save([...OnboardingSettings::get(), 'w9_path' => 'blank-w9.pdf',
            'records_email' => 'records@example.test'], $admin);
        $this->actingAs(User::factory()->create(['access_level' => 'records']))
            ->post(route('faculty-referrals.store'), [
                'director_name' => 'Director', 'director_title' => 'Director', 'position' => 'Instructor',
                'first_name' => 'Example', 'last_name' => 'Candidate', 'email' => 'candidate@example.test',
                'phone' => '555-1234', 'has_degree' => '1',
            ])->assertSessionHasNoErrors();
        $referral = FacultyReferral::firstOrFail();
        Event::listen(MessageSending::class, fn () => false);
        $this->post(route('faculty-referrals.setup', $referral), [
            'level' => 'early-childhood', 'pathway' => 'standard', 'due_date' => today()->addDays(30)->toDateString(),
            'contract' => UploadedFile::fake()->create('contract.pdf', 5, 'application/pdf'),
        ])->assertSessionHas('status', fn ($message) => str_contains($message, 'could not be sent'));
        $this->assertNull($referral->fresh()->invitation_notified_at);
        Event::forget(MessageSending::class);
        Mail::mailer()->getSymfonyTransport()->flush();
        $this->assertSame(0, Artisan::call('faculty:send-onboarding-notifications'));
        $this->assertNotNull($referral->fresh()->invitation_notified_at);
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
        $this->assertSame(0, Artisan::call('faculty:send-onboarding-notifications'));
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_portfolio_essay_can_be_typed_or_uploaded_as_one_versioned_item(): void
    {
        Storage::fake('local');
        config(['mail.default' => 'array']);
        $admin = User::factory()->create(['is_admin' => true]);
        Storage::disk('local')->put('blank-w9.pdf', '%PDF-1.4 example');
        OnboardingSettings::save([...OnboardingSettings::get(), 'w9_path' => 'blank-w9.pdf',
            'records_email' => 'records@example.test'], $admin);
        $this->actingAs(User::factory()->create(['access_level' => 'records']))
            ->post(route('faculty-referrals.store'), [
                'director_name' => 'Director', 'director_title' => 'Director', 'position' => 'Instructor',
                'first_name' => 'Example', 'last_name' => 'Candidate', 'email' => 'candidate@example.test',
                'phone' => '555-1234', 'has_degree' => '0',
            ])->assertSessionHasNoErrors();
        $referral = FacultyReferral::firstOrFail();
        $this->post(route('faculty-referrals.setup', $referral), [
            'level' => 'elementary', 'pathway' => 'portfolio', 'due_date' => today()->addDays(30)->toDateString(),
            'contract' => UploadedFile::fake()->create('contract.pdf', 5, 'application/pdf'),
        ])->assertSessionHasErrors('pathway');
        $this->post(route('faculty-referrals.setup', $referral), [
            'level' => 'early-childhood', 'pathway' => 'portfolio', 'due_date' => today()->addDays(30)->toDateString(),
            'contract' => UploadedFile::fake()->create('contract.pdf', 5, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $faculty = $referral->documentCase->faculty->fresh();
        $token = $faculty->uploadToken();
        $type = $faculty->setAssignments()->firstOrFail()->requirements()->whereHas('documentType', fn ($query) => $query->where('onboarding_key', 'essay-philosophy'))->firstOrFail()->documentType;
        auth()->logout();
        $peer = $referral->documentCase->thirdPartyRequests()->whereHas('documentType', fn ($query) => $query->where('onboarding_key', 'letter-peer'))->firstOrFail();
        $this->post(route('faculty.third-party.invite', [$token, $peer]), [
            'name' => 'Peer', 'email' => 'peer@example.test',
        ])->assertSessionHasNoErrors();
        $this->post(route('faculty.third-party.invite', [$token, $peer]), [
            'name' => 'Another peer', 'email' => 'other@example.test',
        ])->assertSessionHasErrors('email');
        $this->get(route('faculty.portal.show', $token))->assertSee('Or upload an essay file')
            ->assertSee('Invite a professional Montessori peer.');
        $this->get(route('faculty.third-party.portal', FacultyThirdPartyInvitation::where('request_id', $peer->id)->firstOrFail()->token()))
            ->assertOk()->assertDontSee('Invite a professional Montessori peer.');
        $this->post(route('faculty.portal.upload', [$token, $type]), [
            'document' => UploadedFile::fake()->create('essay.pdf', 5, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $first = $faculty->uploads()->where('document_type_id', $type->id)->firstOrFail();
        $this->post(route('faculty.portal.onboarding-form', [$token, $type]), ['essay' => 'A typed educational philosophy.'])
            ->assertSessionHasNoErrors();
        $second = $faculty->uploads()->where('document_type_id', $type->id)->latest('id')->firstOrFail();
        $this->assertSame($first->file_group_id, $second->file_group_id);
        $this->post(route('faculty.portal.upload', [$token, $type]), [
            'replace_group' => $second->file_group_id,
            'document' => UploadedFile::fake()->create('revised-essay.pdf', 5, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $document = DocumentProgress::forCurrent($faculty->fresh())['assignments']->first()['documents']
            ->first(fn ($item) => $item['type']->id === $type->id);
        $this->assertCount(1, $document['uploads']);
        $this->assertSame('revised-essay.pdf', $document['upload']->original_name);
        $this->get(route('faculty.portal.show', $token))->assertDontSee('A typed educational philosophy.');
    }

    public function test_candidate_reminder_includes_extra_pending_recommenders_without_private_responses(): void
    {
        [$referral, $faculty] = $this->completedFile();
        $request = $referral->documentCase->thirdPartyRequests()->firstOrFail();
        $invitation = new FacultyThirdPartyInvitation(['request_id' => $request->id,
            'name' => 'Additional reviewer', 'email' => 'additional@example.test']);
        app(ThirdPartyRequests::class)->issueToken($invitation);
        $type = $faculty->setAssignments()->firstOrFail()->requirements()->whereHas('documentType', fn ($query) => $query->where('onboarding_key', 'signed-contract'))->firstOrFail()->documentType;
        $this->post(route('faculty-referrals.corrections', $referral), [
            'document_type_id' => $type->id, 'instructions' => 'Please replace the contract.',
        ])->assertSessionHasNoErrors();
        Mail::mailer()->getSymfonyTransport()->flush();
        app(FacultyDocumentNotifications::class)->send($faculty->fresh(), true, false, null, $referral->case_id);
        $message = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertStringContainsString('Additional reviewer', $message->getTextBody());
        $this->assertStringNotContainsString('Private recommendation', $message->getTextBody());
    }

    private function completedFile(): array
    {
        Storage::fake('local');
        config(['mail.default' => 'array']);
        $admin = User::factory()->create(['is_admin' => true]);
        Storage::disk('local')->put('blank-w9.pdf', '%PDF-1.4 example');
        OnboardingSettings::save([...OnboardingSettings::get(), 'w9_path' => 'blank-w9.pdf',
            'records_email' => 'records@example.test', 'finance_email' => 'finance@example.test'], $admin);
        $records = User::factory()->create(['access_level' => 'records']);
        $this->actingAs($records)->post(route('faculty-referrals.store'), [
            'director_name' => 'Director', 'director_title' => 'Director', 'position' => 'Instructor',
            'first_name' => 'Example', 'last_name' => 'Candidate', 'email' => 'candidate@example.test',
            'phone' => '555-1234', 'has_degree' => '1',
            'documents' => [UploadedFile::fake()->create('extra-referral.pdf', 5, 'application/pdf')],
        ])->assertSessionHasNoErrors();
        $referral = FacultyReferral::firstOrFail();
        $this->post(route('faculty-referrals.setup', $referral), [
            'level' => 'early-childhood', 'pathway' => 'standard', 'due_date' => today()->addDays(30)->toDateString(),
            'contract' => UploadedFile::fake()->create('contract.pdf', 5, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $faculty = $referral->documentCase->faculty->fresh();
        foreach ($faculty->setAssignments()->firstOrFail()->requirements()->with('documentType')->get() as $requirement) {
            $type = $requirement->documentType;
            $request = $referral->documentCase->thirdPartyRequests()->where('document_type_id', $type->id)->first();
            $count = $request ? 2 : 1;
            for ($i = 0; $i < $count; $i++) {
                $path = 'test-files/'.Str::uuid().'.pdf';
                Storage::disk('local')->put($path, '%PDF-1.4 example');
                $upload = $faculty->uploads()->create([
                    'document_type_id' => $type->id, 'case_id' => $referral->case_id,
                    'file_group_id' => (string) Str::uuid(), 'original_name' => $type->onboarding_key.'.pdf',
                    'path' => $path, 'mime_type' => 'application/pdf', 'size' => 16,
                    'uploaded_at' => now(), 'reviewed_at' => now(), 'reviewed_by' => $records->id,
                ]);
                if ($request) {
                    $invitation = new FacultyThirdPartyInvitation(['request_id' => $request->id,
                        'name' => 'Reviewer '.($i + 1), 'email' => 'reviewer'.$i.'@example.test']);
                    app(ThirdPartyRequests::class)->issueToken($invitation);
                    $invitation->update(['submitted_at' => now()]);
                    $submission = $invitation->submissions()->create(['upload_id' => $upload->id, 'submitted_at' => now()]);
                    if ($i === 0) {
                        $attachmentPath = 'test-files/'.Str::uuid().'.pdf';
                        Storage::disk('local')->put($attachmentPath, '%PDF-1.4 attachment');
                        $attachment = $faculty->uploads()->create([
                            'document_type_id' => $type->id, 'case_id' => $referral->case_id,
                            'file_group_id' => (string) Str::uuid(), 'original_name' => 'recommendation-attachment.pdf',
                            'path' => $attachmentPath, 'mime_type' => 'application/pdf', 'size' => 19,
                            'uploaded_at' => now(), 'reviewed_at' => now(), 'reviewed_by' => $records->id,
                        ]);
                        $submission->attachments()->create(['upload_id' => $attachment->id]);
                    }
                }
            }
        }

        return [$referral, $faculty, $records];
    }
}
