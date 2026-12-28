<?php

namespace Tests\Feature;

use App\Faculty\OnboardingSettings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FacultyOnboardingSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_configures_shared_settings_and_replaces_blank_w9(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->get(route('workflows.settings.edit'))->assertOk()->assertSee('Faculty onboarding');
        $this->put(route('workflows.settings.faculty-onboarding.update'), [
            'records_email' => 'records@example.test',
            'finance_email' => 'finance@example.test',
            'reminder_days' => 2,
            'invitation_subject' => 'Welcome to faculty onboarding',
            'invitation_message' => 'Please complete the following steps.',
            'w9' => UploadedFile::fake()->create('w9.pdf', 5, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $settings = OnboardingSettings::get();
        $this->assertSame('records@example.test', $settings['records_email']);
        $this->assertSame('finance@example.test', $settings['finance_email']);
        $this->assertSame(2, $settings['reminder_days']);
        $this->assertSame('Welcome to faculty onboarding', $settings['invitation_subject']);
        $this->assertSame('Please complete the following steps.', $settings['invitation_message']);
        Storage::disk('local')->assertExists($settings['w9_path']);
        $this->get(route('workflows.settings.faculty-onboarding.w9'))->assertDownload('blank-w9.pdf');
        $this->put(route('workflows.settings.faculty-onboarding.update'), [
            'records_email' => 'not-an-email', 'reminder_days' => 2,
        ])->assertSessionHasErrors('records_email');
        $this->assertSame($settings, OnboardingSettings::get());
    }

    public function test_non_admin_cannot_change_or_download_shared_settings(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'records']));
        $this->put(route('workflows.settings.faculty-onboarding.update'), ['reminder_days' => 2])->assertForbidden();
        $this->get(route('workflows.settings.faculty-onboarding.w9'))->assertForbidden();
    }
}
