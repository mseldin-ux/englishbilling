<?php

namespace Tests\Feature;

use App\Faculty\OnboardingSettings;
use App\Models\FacultyDocumentType;
use App\Models\FacultyReferral;
use App\Models\FacultyThirdPartyInvitation;
use App\Models\User;
use App\Workflows\Workflows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FacultyReferralTest extends TestCase
{
    use RefreshDatabase;

    public function test_education_can_refer_candidate_without_sending_candidate_invitation(): void
    {
        Storage::fake('local');
        Mail::fake();
        $this->actingAs(User::factory()->create(['access_level' => 'education']));
        $this->get(route('faculty-referrals.create'))->assertOk();
        $this->post(route('faculty-referrals.store'), [
            'director_name' => 'Director', 'director_title' => 'Level director', 'position' => 'Instructor',
            'first_name' => 'Example', 'last_name' => 'Candidate', 'email' => 'candidate@example.test',
            'phone' => '555-1234', 'has_degree' => '0',
            'documents' => [UploadedFile::fake()->create('resume.pdf', 5, 'application/pdf')],
        ])->assertSessionHasNoErrors();
        $referral = FacultyReferral::with('documentCase.workflowRun', 'attachments')->firstOrFail();
        $faculty = $referral->documentCase->faculty;
        $this->assertSame('awaiting_setup', $referral->status);
        $this->assertFalse($faculty->hasUsableUploadLink());
        Workflows::advance($referral->documentCase->workflowRun->id);
        $this->assertSame('active', $referral->documentCase->workflowRun->fresh()->status);
        Mail::assertNothingSent();
        $referral->documentCase->workflowRun->events()->create([
            'action' => 'updated', 'note' => 'Workflow history visible to Education',
            'user_id' => auth()->id(),
        ]);
        $this->get(route('faculty-referrals.show', $referral))->assertOk()->assertSee('resume.pdf')
            ->assertSee('Workflow history')->assertSee('Workflow history visible to Education')
            ->assertDontSee('Approve setup and invite candidate')->assertDontSee('Request candidate correction');
        $this->get(route('faculty-referrals.download', [$referral, $referral->attachments->first()]))->assertDownload('resume.pdf');

        $this->actingAs(User::factory()->create(['access_level' => 'records']));
        $this->post(route('faculty.upload-link.issue', $faculty), [])->assertStatus(409);
    }

    public function test_referrals_require_contact_details_and_are_not_visible_to_other_roles(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'education']));
        $this->post(route('faculty-referrals.store'), [
            'director_name' => 'Director', 'director_title' => 'Director', 'position' => 'Instructor',
            'first_name' => 'Example', 'last_name' => 'Candidate', 'email' => '', 'phone' => '', 'has_degree' => '1',
        ])->assertSessionHasErrors(['email', 'phone']);
        $this->assertDatabaseCount('faculty_referrals', 0);
        $this->actingAs(User::factory()->create(['access_level' => 'forms']))
            ->get(route('faculty-referrals.index'))->assertForbidden();
    }

    public function test_unsent_referral_notification_is_retried_after_recipients_are_configured(): void
    {
        config(['mail.default' => 'array']);
        $education = User::factory()->create(['access_level' => 'education']);
        $this->actingAs($education)->post(route('faculty-referrals.store'), [
            'director_name' => 'Director', 'director_title' => 'Director', 'position' => 'Instructor',
            'first_name' => 'Example', 'last_name' => 'Candidate', 'email' => 'candidate@example.test',
            'phone' => '555-1234', 'has_degree' => '1',
        ])->assertSessionHas('status', fn ($message) => str_contains($message, 'could not be notified'));
        $referral = FacultyReferral::firstOrFail();
        $this->assertNull($referral->notified_at);
        $admin = User::factory()->create(['is_admin' => true]);
        OnboardingSettings::save([...OnboardingSettings::get(), 'records_email' => 'records@example.test'], $admin);
        Mail::mailer()->getSymfonyTransport()->flush();
        $this->assertSame(0, Artisan::call('faculty:send-referral-notifications'));
        $this->assertNotNull($referral->fresh()->notified_at);
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
        $this->assertSame(0, Artisan::call('faculty:send-referral-notifications'));
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_records_approves_setup_and_candidate_can_complete_a_pd_chart(): void
    {
        Storage::fake('local');
        config(['mail.default' => 'array']);
        $this->actingAs(User::factory()->create(['access_level' => 'education']))
            ->post(route('faculty-referrals.store'), [
                'director_name' => 'Director', 'director_title' => 'Director', 'position' => 'Instructor',
                'first_name' => 'Example', 'last_name' => 'Candidate', 'email' => 'candidate@example.test',
                'phone' => '555-1234', 'has_degree' => '1',
                'resume' => UploadedFile::fake()->create('resume.pdf', 5, 'application/pdf'),
            ])->assertSessionHasNoErrors();
        $referral = FacultyReferral::firstOrFail();
        $admin = User::factory()->create(['is_admin' => true]);
        Storage::disk('local')->put('blank-w9.pdf', '%PDF-1.4 example');
        OnboardingSettings::save([...OnboardingSettings::get(), 'w9_path' => 'blank-w9.pdf',
            'invitation_subject' => 'Welcome to onboarding', 'invitation_message' => 'Please complete these steps.'], $admin);
        $setup = ['level' => 'early-childhood', 'pathway' => 'standard',
            'due_date' => today()->addDays(30)->toDateString(),
            'contract' => UploadedFile::fake()->create('contract.pdf', 5, 'application/pdf')];
        $this->post(route('faculty-referrals.setup', $referral), $setup)->assertForbidden();
        $this->actingAs(User::factory()->create(['access_level' => 'records']))
            ->post(route('faculty-referrals.setup', $referral), $setup)->assertSessionHasNoErrors();
        $faculty = $referral->documentCase->faculty->fresh();
        $this->assertTrue($faculty->hasUsableUploadLink());
        $this->assertSame('collecting', $referral->fresh()->status);
        $mail = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $this->assertSame('Welcome to onboarding', $mail->getSubject());
        $this->assertStringContainsString('Please complete these steps.', $mail->getTextBody());
        $token = $faculty->uploadToken();
        auth()->logout();
        $this->get(route('faculty.portal.show', $token))->assertOk()
            ->assertSee('Download blank W-9')->assertSee('Download personalized contract')->assertSee('professional development');
        $this->get(route('faculty.portal.onboarding-download', [$token, 'w9']))->assertOk()->assertDownload('w9.pdf');
        $type = FacultyDocumentType::where('onboarding_key', 'pd-chart')->firstOrFail();
        $this->post(route('faculty.portal.onboarding-form', [$token, $type]), [
            'entries' => [['date' => '2025', 'description' => 'Workshop', 'activity' => 'Workshop', 'hours' => '2.5']],
        ])->assertSessionHasNoErrors();
        $this->get(route('faculty.portal.show', $token))->assertOk()->assertSee('Workshop');
        $this->assertDatabaseHas('faculty_document_uploads', ['faculty_id' => $faculty->id, 'document_type_id' => $type->id, 'case_id' => $referral->case_id]);

        $upload = $faculty->uploads()->where('document_type_id', $type->id)->firstOrFail();
        $this->actingAs(User::factory()->create(['access_level' => 'education']))
            ->get(route('faculty-referrals.show', $referral))->assertOk()->assertSee('pd-chart.pdf')->assertDontSee('Approve setup and invite candidate');
        $this->get(route('faculty-referrals.documents.download', [$referral, $upload]))->assertDownload('pd-chart.pdf');
        $this->post(route('faculty.uploads.review', [$faculty, $upload]))->assertForbidden();

        $referral->update(['status' => 'approved']);
        auth()->logout();
        $this->get(route('faculty.portal.show', $token))->assertOk()->assertSee('portal is locked')->assertDontSee('Add file(s)');
        $this->post(route('faculty.portal.upload', [$token, $type]), [
            'documents' => [UploadedFile::fake()->create('replacement.pdf', 5, 'application/pdf')],
        ])->assertStatus(409);
    }

    public function test_onboarding_recommendations_have_a_maximum_of_five_invitations(): void
    {
        Storage::fake('local');
        config(['mail.default' => 'array']);
        $this->actingAs(User::factory()->create(['access_level' => 'education']))
            ->post(route('faculty-referrals.store'), [
                'director_name' => 'Director', 'director_title' => 'Director', 'position' => 'Instructor',
                'first_name' => 'Example', 'last_name' => 'Candidate', 'email' => 'candidate@example.test',
                'phone' => '555-1234', 'has_degree' => '1',
            ])->assertSessionHasNoErrors();
        $referral = FacultyReferral::firstOrFail();
        Storage::disk('local')->put('blank-w9.pdf', '%PDF-1.4 example');
        OnboardingSettings::save([...OnboardingSettings::get(), 'w9_path' => 'blank-w9.pdf'], User::factory()->create(['is_admin' => true]));
        $this->actingAs(User::factory()->create(['access_level' => 'records']))
            ->post(route('faculty-referrals.setup', $referral), [
                'level' => 'early-childhood', 'pathway' => 'standard', 'due_date' => today()->addDays(30)->toDateString(),
                'contract' => UploadedFile::fake()->create('contract.pdf', 5, 'application/pdf'),
            ])->assertSessionHasNoErrors();
        $faculty = $referral->documentCase->faculty->fresh();
        $request = $referral->documentCase->thirdPartyRequests()->whereHas('documentType', fn ($query) => $query->where('onboarding_key', 'recommendation'))->firstOrFail();
        $token = $faculty->uploadToken();
        auth()->logout();
        foreach (range(1, 5) as $number) {
            $this->post(route('faculty.third-party.invite', [$token, $request]), [
                'name' => 'Recommender '.$number, 'email' => "recommender{$number}@example.test",
            ])->assertSessionHasNoErrors();
        }
        $this->post(route('faculty.third-party.invite', [$token, $request]), [
            'name' => 'Extra', 'email' => 'extra@example.test',
        ])->assertSessionHasErrors('email');
        $this->assertSame(5, FacultyThirdPartyInvitation::where('request_id', $request->id)->count());
    }
}
