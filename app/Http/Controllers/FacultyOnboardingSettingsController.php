<?php

namespace App\Http\Controllers;

use App\Faculty\OnboardingSettings;
use App\Workflows\EmailStep;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class FacultyOnboardingSettingsController extends Controller
{
    public function update(Request $request)
    {
        $data = $request->validate([
            'records_email' => ['nullable', 'string', 'max:2000'],
            'finance_email' => ['nullable', 'string', 'max:2000'],
            'reminder_days' => ['required', 'integer', 'min:1', 'max:365'],
            'invitation_subject' => ['nullable', 'string', 'max:200', 'not_regex:/[\r\n]/'],
            'invitation_message' => ['nullable', 'string', 'max:5000'],
            'w9' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
        ]);
        foreach (['records_email', 'finance_email'] as $field) {
            $addresses = preg_split('/[\s,;]+/', $data[$field] ?? '', -1, PREG_SPLIT_NO_EMPTY);
            foreach ($addresses as $address) {
                if (EmailStep::addresses($address) === []) {
                    throw ValidationException::withMessages([$field => 'Enter valid email addresses separated by commas.']);
                }
            }
        }
        $path = null;
        if ($request->hasFile('w9')) {
            $path = $request->file('w9')->store('faculty-onboarding/forms', 'local');
            if ($path === false) {
                throw new RuntimeException('The W-9 could not be stored.');
            }
        }
        try {
            DB::transaction(function () use ($data, $path, $request) {
                $settings = OnboardingSettings::get();
                $settings['records_email'] = implode(', ', EmailStep::addresses($data['records_email'] ?? ''));
                $settings['finance_email'] = implode(', ', EmailStep::addresses($data['finance_email'] ?? ''));
                $settings['reminder_days'] = (int) $data['reminder_days'];
                if (array_key_exists('invitation_subject', $data)) {
                    $settings['invitation_subject'] = $data['invitation_subject'] ?: 'Faculty documents are requested';
                }
                if (array_key_exists('invitation_message', $data)) {
                    $settings['invitation_message'] = $data['invitation_message'] ?? '';
                }
                if ($path !== null) {
                    $settings['w9_path'] = $path;
                }
                OnboardingSettings::save($settings, $request->user());
            });
        } catch (Throwable $exception) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }

        return redirect()->route('workflows.settings.edit')->with('status', 'Faculty onboarding settings saved.');
    }

    public function downloadW9()
    {
        $path = OnboardingSettings::get()['w9_path'];
        abort_if($path === null || ! Storage::disk('local')->exists($path), 404, 'No blank W-9 is configured.');

        return Storage::disk('local')->download($path, 'blank-w9.pdf', [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
