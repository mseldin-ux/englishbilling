<?php

namespace Tests\Feature;

use App\Billing\RecordVersion;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class UtilitiesTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_deletes_learner_and_associated_data_without_deleting_other_learners(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $learner = new Student;
        $learner->forceFill(['first_name' => 'Delete me'])->save();
        $other = new Student;
        $other->forceFill(['first_name' => 'Keep me'])->save();
        $invoice = DB::table('invoices')->insertGetId(['student_id' => $learner->id, 'invoice_file' => 'pdf']);
        $transaction = DB::table('studenttransactions')->insertGetId(['student_id' => $other->id, 'invoice_id' => $invoice, 'transactionamount' => 25]);
        $plan = DB::table('studentpaymentplans')->insertGetId(['student_id' => $learner->id]);
        DB::table('anticipatedpayment')->insert(['student_id' => $learner->id, 'studentpaymentplanid_id' => $plan]);
        DB::table('loas')->insert(['student_id' => $learner->id]);
        $form = DB::table('formsdata')->insertGetId(['student_id' => $learner->id, 'form_type' => 'graduation-initiation', 'data' => '{}']);
        DB::table('formsdata_history')->insert(['formsdata_id' => $form, 'revision' => 1, 'action' => 'created',
            'status' => 'draft', 'data' => json_encode(['student_id' => $learner->id]), 'user_name' => 'Admin', 'created_at' => now()]);
        $run = DB::table('workflow_runs')->insertGetId(['workflow' => 'course-completion', 'subject_type' => 'formsdata',
            'subject_id' => $form, 'student_id' => $learner->id]);
        DB::table('workflow_steps')->insert(['workflow_run_id' => $run, 'step' => 'example', 'position' => 1]);
        DB::table('workflow_events')->insert(['workflow_run_id' => $run, 'action' => 'created']);
        Storage::disk('local')->put("workflows/$run/example.pdf", 'sample');
        $this->get('/utilities/delete-learner?student_id='.$learner->id)->assertOk()->assertSee('Delete me');
        $this->delete('/utilities/delete-learner', ['student_id' => $learner->id, 'confirm_id' => $learner->id,
            'confirm' => '1', 'version' => RecordVersion::of($learner)])->assertRedirect('/utilities')->assertSessionHas('status');
        $this->assertDatabaseMissing('students', ['id' => $learner->id]);
        foreach (['invoices', 'studentpaymentplans', 'anticipatedpayment', 'loas', 'formsdata', 'workflow_runs'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseCount('workflow_steps', 0);
        $this->assertDatabaseCount('workflow_events', 0);
        $this->assertDatabaseCount('formsdata_history', 0);
        $this->assertDatabaseCount('workflow_file_cleanup', 0);
        Storage::disk('local')->assertMissing("workflows/$run/example.pdf");
        $this->assertDatabaseHas('students', ['id' => $other->id]);
        $this->assertDatabaseHas('studenttransactions', ['id' => $transaction, 'student_id' => $other->id, 'invoice_id' => null]);
    }

    public function test_delete_requires_admin_confirmation_current_version_and_no_active_locks_or_sending(): void
    {
        $student = new Student;
        $student->forceFill(['first_name' => 'Test'])->save();
        $data = ['student_id' => $student->id, 'confirm_id' => $student->id, 'confirm' => '1', 'version' => RecordVersion::of($student)];
        $this->actingAs(User::factory()->create(['is_admin' => false]))->delete('/utilities/delete-learner', $data)->assertForbidden();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->delete('/utilities/delete-learner', [...$data, 'confirm_id' => '999'])->assertSessionHasErrors('confirm_id');
        $this->delete('/utilities/delete-learner', [...$data, 'version' => 'stale'])->assertSessionHasErrors('version');
        $run = DB::table('workflow_runs')->insertGetId(['workflow' => 'course-completion', 'subject_type' => 'formsdata',
            'subject_id' => 999, 'student_id' => $student->id]);
        DB::table('workflow_steps')->insert(['workflow_run_id' => $run, 'step' => 'send', 'position' => 1, 'status' => 'sending']);
        $this->delete('/utilities/delete-learner', $data)->assertSessionHasErrors('student_id');
        DB::table('workflow_steps')->where('workflow_run_id', $run)->update(['status' => 'waiting']);
        $this->obtainEditingLock($student);
        $this->delete('/utilities/delete-learner', $data)->assertSessionHasErrors('student_id');
        $this->assertDatabaseHas('students', ['id' => $student->id]);
        $this->assertDatabaseHas('workflow_runs', ['id' => $run]);
    }

    public function test_delete_removes_enrollment_grade_history_and_previously_deleted_form_history(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $student = new Student;
        $student->save();
        $program = DB::table('programs')->insertGetId(['program' => 'Example']);
        $enrollment = DB::table('student_enrollments')->insertGetId(['student_id' => $student->id, 'program_id' => $program, 'mode' => 'staged']);
        $stage = DB::table('student_stage_enrollments')->insertGetId(['enrollment_id' => $enrollment, 'stage' => 1,
            'started_on' => '2026-01-01', 'service_days' => 90]);
        DB::table('enrollment_events')->insert(['enrollment_id' => $enrollment, 'stage_enrollment_id' => $stage,
            'action' => 'started', 'effective_on' => '2026-01-01', 'created_at' => now()]);
        $student->forceFill(['current_enrollment_id' => $enrollment])->save();
        $invoice = DB::table('invoices')->insertGetId(['student_id' => $student->id, 'enrollment_id' => $enrollment, 'stage_enrollment_id' => $stage]);
        $transaction = DB::table('studenttransactions')->insertGetId(['student_id' => $student->id, 'invoice_id' => $invoice,
            'enrollment_id' => $enrollment, 'stage_enrollment_id' => $stage]);
        DB::table('invoice_stage_allocations')->insert(['invoice_id' => $invoice, 'stage_enrollment_id' => $stage, 'amount' => 10]);
        DB::table('transaction_stage_allocations')->insert(['transaction_id' => $transaction, 'stage_enrollment_id' => $stage, 'amount' => 10]);
        $grade = DB::table('finalgrades')->insertGetId(['studentid' => $student->id, 'program_id' => $program,
            'enrollment_id' => $enrollment]);
        DB::table('finalgrades_history')->insert(['finalgradeid' => $grade, 'revision' => 1, 'action' => 'created',
            'status' => 'draft', 'data' => json_encode(['studentid' => $student->id]), 'user_name' => 'Admin', 'created_at' => now()]);
        DB::table('finalgrades_history')->insert(['finalgradeid' => 999, 'revision' => 1, 'action' => 'deleted',
            'status' => 'draft', 'data' => json_encode(['studentid' => $student->id]), 'user_name' => 'Admin', 'created_at' => now()]);
        DB::table('formsdata_history')->insert(['formsdata_id' => 999, 'revision' => 1, 'action' => 'deleted',
            'status' => 'draft', 'data' => json_encode(['student_id' => $student->id]), 'user_name' => 'Admin', 'created_at' => now()]);
        $run = DB::table('workflow_runs')->insertGetId(['workflow' => 'course-completion', 'subject_type' => 'formsdata',
            'subject_id' => 999, 'student_id' => null]);
        $invitation = DB::table('course_completion_invitations')->insertGetId(['student_id' => $student->id, 'workflow_run_id' => $run,
            'token_hash' => str_repeat('a', 64), 'token_encrypted' => 'sample', 'expires_at' => now()]);
        DB::table('course_completions')->insert(['student_id' => $student->id, 'invitation_id' => $invitation, 'submitted_at' => now(),
            'replaces_previous' => false, 'cohort' => 'sample', 'instructor' => 'sample', 'certificate_name' => 'sample',
            'mailing_address' => 'sample', 'address_in_us' => true, 'survey_completed' => true, 'expected_graduation_date' => '2027-01-01']);
        Storage::disk('local')->put("workflows/$run/old.pdf", 'sample');
        $this->delete('/utilities/delete-learner', ['student_id' => $student->id, 'confirm_id' => $student->id,
            'confirm' => '1', 'version' => RecordVersion::of($student)])->assertSessionHasNoErrors();
        foreach (['student_enrollments', 'student_stage_enrollments', 'enrollment_events', 'finalgrades',
            'finalgrades_history', 'formsdata_history', 'workflow_runs', 'invoices', 'studenttransactions',
            'invoice_stage_allocations', 'transaction_stage_allocations', 'course_completions', 'course_completion_invitations'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Storage::disk('local')->assertMissing("workflows/$run/old.pdf");
    }

    public function test_failed_workflow_file_cleanup_is_reported_and_can_be_retried(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $student = new Student;
        $student->save();
        $run = DB::table('workflow_runs')->insertGetId(['workflow' => 'course-completion', 'subject_type' => 'formsdata',
            'subject_id' => 999, 'student_id' => $student->id]);
        $disk = \Mockery::mock();
        $disk->shouldReceive('directoryExists')->twice()->andReturn(true);
        $disk->shouldReceive('deleteDirectory')->twice()->andReturn(false, true);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->delete('/utilities/delete-learner', ['student_id' => $student->id, 'confirm_id' => $student->id,
            'confirm' => '1', 'version' => RecordVersion::of($student)])->assertSessionHasErrors('cleanup');
        $this->assertDatabaseMissing('students', ['id' => $student->id]);
        $this->assertDatabaseHas('workflow_file_cleanup', ['run_id' => $run]);
        $this->post('/utilities/delete-learner/cleanup')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('workflow_file_cleanup', 0);
    }

    public function test_deletion_blocks_a_cross_learner_payment_plan_reference_and_active_form_lock(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $student = new Student;
        $student->save();
        $other = new Student;
        $other->save();
        $plan = DB::table('studentpaymentplans')->insertGetId(['student_id' => $student->id]);
        DB::table('anticipatedpayment')->insert(['student_id' => $other->id, 'studentpaymentplanid_id' => $plan]);
        $data = ['student_id' => $student->id, 'confirm_id' => $student->id, 'confirm' => '1', 'version' => RecordVersion::of($student)];
        $this->delete('/utilities/delete-learner', $data)->assertSessionHasErrors('student_id');
        $this->assertDatabaseHas('anticipatedpayment', ['student_id' => $other->id, 'studentpaymentplanid_id' => $plan]);
        DB::table('anticipatedpayment')->delete();
        $form = DB::table('formsdata')->insertGetId(['student_id' => $student->id, 'form_type' => 'graduation-initiation', 'data' => '{}']);
        $session = hash('sha256', session()->getId());
        DB::table('form_edit_locks')->insert(['form_kind' => 'formsdata', 'form_id' => $form, 'session_id' => $session,
            'token' => str_repeat('a', 64), 'acquired_at' => now()->timestamp, 'last_activity' => now()->timestamp]);
        $this->delete('/utilities/delete-learner', $data)->assertSessionHasErrors('student_id');
        $this->assertDatabaseHas('formsdata', ['id' => $form]);
    }

    public function test_deletion_does_not_remove_another_learners_form_workflow(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $student = new Student;
        $student->save();
        $other = new Student;
        $other->save();
        $form = DB::table('formsdata')->insertGetId(['student_id' => $other->id, 'form_type' => 'graduation-initiation', 'data' => '{}']);
        $run = DB::table('workflow_runs')->insertGetId(['workflow' => 'course-completion', 'subject_type' => 'formsdata',
            'subject_id' => $form, 'student_id' => $student->id]);
        $this->delete('/utilities/delete-learner', ['student_id' => $student->id, 'confirm_id' => $student->id,
            'confirm' => '1', 'version' => RecordVersion::of($student)])->assertSessionHasErrors('student_id');
        $this->assertDatabaseHas('workflow_runs', ['id' => $run]);
        $this->assertDatabaseHas('students', ['id' => $student->id]);
    }

    private function message(array $overrides = []): array
    {
        return [...[
            'sender' => 'admin+test@example.org',
            'recipient' => 'staff+test@example.org',
            'subject' => 'Connection test',
            'body' => "First line.\nSecond line.",
        ], ...$overrides];
    }

    public function test_utilities_require_an_admin_and_navigation_is_hidden_from_other_users(): void
    {
        $this->get('/utilities')->assertRedirect('/login');
        $this->post('/utilities/mail', $this->message())->assertRedirect('/login');
        $this->get('/utilities/delete-learner?student_id=1')->assertRedirect('/login');
        $this->delete('/utilities/delete-learner')->assertRedirect('/login');
        $this->post('/utilities/delete-learner/cleanup')->assertRedirect('/login');
        foreach (array_keys(User::LEVELS) as $level) {
            $this->actingAs(User::factory()->create(['access_level' => $level]));
            $this->get('/utilities')->assertForbidden();
            $this->post('/utilities/mail', $this->message())->assertForbidden();
            $this->get('/utilities/delete-learner?student_id=1')->assertForbidden();
            $this->delete('/utilities/delete-learner')->assertForbidden();
            $this->post('/utilities/delete-learner/cleanup')->assertForbidden();
            $forms = $this->get('/forms');
            if ($level === 'education') {
                $forms->assertForbidden();
            } else {
                $forms->assertOk()->assertDontSee('href="'.route('utilities.index').'"', false);
            }
        }
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->get('/utilities')
            ->assertSee('href="'.route('utilities.index').'"', false)
            ->assertSee('Test mail connection')->assertSee(config('mail.from.address'))->assertSee($admin->email);
    }

    public function test_test_mail_uses_the_configured_mailer_and_all_entered_fields(): void
    {
        config(['mail.default' => 'array']);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->post('/utilities/mail', $this->message())->assertRedirect('/utilities')
            ->assertSessionHas('status', fn ($status) => str_contains($status, 'No email was delivered'));
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();
        $this->assertSame('admin+test@example.org', $email->getFrom()[0]->getAddress());
        $this->assertSame('staff+test@example.org', $email->getTo()[0]->getAddress());
        $this->assertSame('Connection test', $email->getSubject());
        $this->assertSame("First line.\nSecond line.", $email->getTextBody());
        $this->assertSame('adminteam@cgms.edu', config('mail.from.address'));
    }

    public function test_validation_rejects_bad_addresses_and_header_injection_without_sending(): void
    {
        Mail::shouldReceive('raw')->never();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        foreach ([
            ['sender' => 'not-an-email'],
            ['recipient' => 'one@example.org,two@example.org'],
            ['subject' => "Test\r\nBcc: other@example.org"],
            ['body' => ''],
        ] as $invalid) {
            $this->post('/utilities/mail', $this->message($invalid))->assertSessionHasErrors(array_keys($invalid));
        }
    }

    public function test_transport_failure_is_shown_and_the_form_is_preserved_without_leaking_diagnostics(): void
    {
        $exception = new TransportException('Failed to authenticate: private diagnostic; got code "535"');
        Mail::shouldReceive('raw')->once()->andThrow($exception);
        $reference = null;
        Log::shouldReceive('error')->once()->withArgs(function ($message, $context) use ($exception, &$reference) {
            $reference = $context['reference'];

            return $message === 'Mail connection test failed.' && $context['exception'] === $exception;
        });
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $response = $this->from('/utilities')->followingRedirects()->post('/utilities/mail', $this->message())
            ->assertOk()->assertSee('mail connection test failed')
            ->assertSee('SMTP authentication was rejected')->assertSee('SMTP response code: 535')
            ->assertSee('Connection test')->assertDontSee('private diagnostic');
        $this->assertNotNull($reference);
        $response->assertSee($reference);
    }

    #[DataProvider('transportFailures')]
    public function test_mail_test_reports_actionable_transport_failures(string $error, string $hint): void
    {
        Mail::shouldReceive('raw')->once()->andThrow(new TransportException($error));
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->from('/utilities')->followingRedirects()->post('/utilities/mail', $this->message())
            ->assertOk()->assertSee($hint);
    }

    public static function transportFailures(): array
    {
        return [
            'dns' => ['php_network_getaddresses: getaddrinfo failed', 'hostname could not be resolved'],
            'timeout' => ['Connection timed out', 'connection timed out'],
            'refused' => ['Connection refused', 'connection was refused'],
            'tls' => ['Unable to connect with STARTTLS', 'TLS connection failed'],
            'provider' => ['Expected response code "250" but got code "550"', 'SMTP response code: 550'],
        ];
    }

    public function test_smtp_configuration_does_not_expose_mail_url_or_credentials(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.org',
            'mail.mailers.smtp.port' => 587, 'mail.mailers.smtp.scheme' => null,
            'mail.mailers.smtp.password' => 'private-password', 'mail.mailers.smtp.url' => null]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->get('/utilities')->assertOk()->assertSee('smtp.example.org')->assertSee('587')
            ->assertSee('automatic')->assertDontSee('private-password');
        config(['mail.mailers.smtp.url' => 'smtp://private-user:private-password@other.example.org:587']);
        $this->get('/utilities')->assertOk()->assertSee('mail URL is configured')
            ->assertDontSee('private-user')->assertDontSee('private-password')->assertDontSee('other.example.org');
        config(['mail.mailers.smtp.url' => null, 'mail.mailers.smtp.host' => 'smtp://private-user:private-password@example.org']);
        $this->get('/utilities')->assertOk()->assertSee('invalid or unset')->assertDontSee('private-password');
    }

    public function test_invalid_mail_transport_is_reported_without_exposing_its_details(): void
    {
        config(['mail.default' => 'bad', 'mail.mailers.bad.transport' => 'private-invalid-transport']);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->from('/utilities')->followingRedirects()->post('/utilities/mail', $this->message())
            ->assertOk()->assertSee('mail configuration or transport is invalid')
            ->assertDontSee('Unsupported mail transport');
    }

    public function test_log_transport_does_not_claim_to_have_delivered_email(): void
    {
        config(['mail.default' => 'log']);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->get('/utilities')->assertOk()->assertSee('This transport does not deliver email.');
        $this->post('/utilities/mail', $this->message())->assertRedirect('/utilities')
            ->assertSessionHas('status', fn ($status) => str_contains($status, 'written to the configured mail log'));
    }

    public function test_delivery_transport_reports_acceptance_not_guaranteed_inbox_delivery(): void
    {
        config(['mail.default' => 'smtp']);
        $email = (new Email)->from('admin@example.org')->to('staff@example.org')->text('Test');
        $sent = new \Illuminate\Mail\SentMessage(new SentMessage($email, Envelope::create($email)));
        Mail::shouldReceive('raw')->once()->andReturn($sent);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->post('/utilities/mail', $this->message())->assertRedirect('/utilities')
            ->assertSessionHas('status', fn ($status) => str_contains($status, 'mailer accepted')
                && str_contains($status, 'does not confirm inbox delivery'));
    }

    public function test_cancelled_mail_is_reported_as_an_error(): void
    {
        Mail::shouldReceive('raw')->once()->andReturnNull();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->post('/utilities/mail', $this->message())->assertSessionHasErrors('mail')->assertSessionMissing('status');
    }
}
