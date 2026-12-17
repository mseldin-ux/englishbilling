<?php

namespace Tests\Feature;

use App\Billing\InvoiceEmail;
use App\Billing\RecordVersion;
use App\Mail\TemplatedMail;
use App\Models\EmailTemplate;
use App\Models\Invoice;
use App\Models\Student;
use App\Models\User;
use App\Workflows\EmailTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class InvoiceTemplatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_update_and_delete_templates_without_changing_other_templates(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $default = InvoiceEmail::templates()->firstOrFail();
        $this->get('/invoice-templates')->assertOk()->assertSee('Default invoice');
        $this->post('/invoice-templates', ['invoice_name' => 'Follow-up', 'subject' => 'Reminder {invoice_id}',
            'body' => '<b>Dear {learner_name}</b>', 'is_html' => 1])->assertSessionHasNoErrors();
        $extra = InvoiceEmail::templates()->where('invoice_name', 'Follow-up')->firstOrFail();
        $this->assertTrue($extra->is_html);
        $this->assertSame(2, InvoiceEmail::templates()->count());
        $this->put('/invoice-templates/'.$extra->id, ['version' => RecordVersion::of($extra),
            'invoice_name' => 'Updated', 'subject' => 'Invalid {unknown}', 'body' => 'Hello'])
            ->assertSessionHasErrors('subject');
        $version = RecordVersion::of($extra->fresh());
        $this->put('/invoice-templates/'.$extra->id, ['version' => $version, 'invoice_name' => 'Updated',
            'subject' => 'Updated {invoice_id}', 'body' => 'Hello {learner_name}'])->assertSessionHasNoErrors();
        $this->delete('/invoice-templates/'.$extra->id, ['version' => $version])->assertSessionHasErrors('version');
        $this->assertSame('Updated', $extra->fresh()->invoice_name);
        $this->delete('/invoice-templates/'.$default->id, ['version' => RecordVersion::of($default)])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('email_templates', ['id' => $default->id]);
        $this->delete('/invoice-templates/'.$extra->id, ['version' => RecordVersion::of($extra->fresh())])
            ->assertSessionHasErrors('template');
        $this->assertDatabaseHas('email_templates', ['id' => $extra->id]);
    }

    public function test_senior_staff_can_manage_invoice_templates_without_using_the_old_default_editor(): void
    {
        $staff = User::factory()->create(['access_level' => 'staff']);
        $this->actingAs($staff);
        $this->get('/email-templates')->assertOk()->assertSee('Invoice email templates');
        $this->get('/invoice-templates')->assertOk();
        $this->get('/invoice-templates/create')->assertOk();
        $this->post('/invoice-templates', ['invoice_name' => 'Senior template', 'subject' => 'Invoice {invoice_id}',
            'body' => 'Hello {learner_name}'])->assertSessionHasNoErrors();
        $template = InvoiceEmail::templates()->where('invoice_name', 'Senior template')->firstOrFail();
        $this->assertSame($staff->id, $template->updated_by);
        $this->get('/invoice-templates/'.$template->id.'/edit')->assertOk();
        $version = RecordVersion::of($template);
        $this->put('/invoice-templates/'.$template->id, ['version' => $version,
            'invoice_name' => 'Revised', 'subject' => 'Invoice {invoice_id}', 'body' => 'Updated {learner_name}'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Revised', $template->fresh()->invoice_name);
        $this->delete('/invoice-templates/'.$template->id, ['version' => $version])->assertSessionHasErrors('version');
        $this->delete('/invoice-templates/'.$template->id, ['version' => RecordVersion::of($template->fresh())])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('email_templates', ['id' => $template->id]);
        $this->get('/email-templates/invoice-email')->assertForbidden();
        $this->put('/email-templates/invoice-email', [])->assertForbidden();
        $this->get('/users')->assertForbidden();
    }

    public function test_admin_flag_overrides_a_lower_stored_level_for_invoice_template_management(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'access_level' => 'forms']));
        $this->get('/email-templates')->assertOk()->assertSee('Invoice email templates');
        $this->get('/invoice-templates')->assertOk();
    }

    public function test_other_levels_cannot_manage_invoice_templates_or_use_the_old_default_editor(): void
    {
        $template = InvoiceEmail::templates()->firstOrFail();
        foreach (['records', 'forms'] as $level) {
            $this->actingAs(User::factory()->create(['access_level' => $level]));
            if ($level !== 'forms') {
                $this->get('/email-templates')->assertOk()->assertDontSee('Invoice email templates');
            }
            $this->get('/invoice-templates')->assertForbidden();
            $this->get('/invoice-templates/create')->assertForbidden();
            $this->post('/invoice-templates', [])->assertForbidden();
            $this->get('/invoice-templates/'.$template->id.'/edit')->assertForbidden();
            $this->put('/invoice-templates/'.$template->id, [])->assertForbidden();
            $this->delete('/invoice-templates/'.$template->id, [])->assertForbidden();
            $this->get('/email-templates/invoice-email')->assertForbidden();
            $this->put('/email-templates/invoice-email', [])->assertForbidden();
        }
    }

    public function test_billing_staff_can_view_and_edit_invoice_templates(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'billing_no_reports']));
        $template = InvoiceEmail::templates()->firstOrFail();
        $this->get('/email-templates')->assertOk()->assertSee('Invoice email templates');
        $this->get('/invoice-templates')->assertOk()->assertDontSee('Create invoice template')->assertDontSee('>Delete<', false);
        $this->get('/invoice-templates/'.$template->id.'/edit')->assertOk();
        $this->put('/invoice-templates/'.$template->id, ['version' => RecordVersion::of($template),
            'invoice_name' => 'Billing update', 'subject' => 'Invoice {invoice_id}', 'body' => 'Hello {learner_name}'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Billing update', $template->fresh()->invoice_name);
        $this->get('/invoice-templates/create')->assertForbidden();
        $this->post('/invoice-templates', [])->assertForbidden();
        $this->delete('/invoice-templates/'.$template->id, [])->assertForbidden();
    }

    public function test_staff_choose_template_for_new_and_existing_invoices_and_can_send_edits(): void
    {
        Mail::fake();
        $this->actingAs(User::factory()->create(['email' => 'staff@example.test']));
        $student = new Student;
        $student->forceFill(['first_name' => 'Ada', 'emailaddr' => 'ada@example.test'])->save();
        $invoice = new Invoice;
        $invoice->forceFill(['student_id' => $student->id, 'amount' => '42.00', 'invoice_file' => '%PDF-test'])->save();
        $other = EmailTemplate::create(['key' => 'invoice-alternative', 'invoice_name' => 'Reminder',
            'subject' => 'Reminder {invoice_id}', 'body' => '<b>{learner_first_name}: {invoice_amount}</b>', 'is_html' => true]);
        $unrelated = EmailTemplates::get('course-completion-invitation');
        $this->obtainEditingLock($student);
        $this->get('/students/'.$student->id.'/invoices')->assertOk()->assertSee('Default invoice')->assertSee('Reminder');
        $url = '/students/'.$student->id.'/invoices/email-preview';
        $new = $this->postJson($url, ['invoice_template_id' => $other->id, 'amount' => '12.34'])
            ->assertOk()->assertJsonPath('subject', 'Reminder {invoice_id}')
            ->assertJsonPath('source', '<b>Ada: 12.34</b>')->assertJsonPath('is_html', true)->json();
        $this->postJson($url, ['invoice_template_id' => $other->id, 'invoice_id' => $invoice->id])
            ->assertOk()->assertJsonPath('source', '<b>Ada: 42.00</b>');
        $this->postJson($url, ['invoice_template_id' => $unrelated->id])->assertUnprocessable()
            ->assertJsonValidationErrors('invoice_template_id');
        $this->postJson($url, ['invoice_template_id' => 99999])->assertUnprocessable()
            ->assertJsonValidationErrors('invoice_template_id');
        $this->postJson('/students/'.$student->id.'/invoices/'.$invoice->id.'/email', [
            'email_previewed' => 1, 'email_is_html' => 1, 'email_subject' => $new['subject'],
            'email_message' => $new['source'].'<p>Custom edit</p>',
        ])->assertOk();
        Mail::assertSent(TemplatedMail::class, fn (TemplatedMail $mail) => $mail->subjectLine === 'Reminder '.$invoice->id
            && str_contains($mail->htmlBody, '<p>Custom edit</p>'));
    }
}
