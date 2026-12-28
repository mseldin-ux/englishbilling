<?php

namespace App\Http\Controllers;

use App\Faculty\FacultyDocumentNotifications;
use App\Faculty\FacultyOnboardingNotifications;
use App\Faculty\OnboardingRequirements;
use App\Faculty\OnboardingSettings;
use App\Faculty\ThirdPartyRequests;
use App\Models\Faculty;
use App\Models\FacultyReferral;
use App\Workflows\Workflows;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class FacultyOnboardingSetupController extends Controller
{
    public function store(Request $request, FacultyReferral $referral, OnboardingRequirements $requirements, FacultyOnboardingNotifications $notifications)
    {
        abort_unless($request->user()->canManageFacultyDocuments(), 403);
        $data = $request->validate([
            'level' => ['required', Rule::in(['infant-toddler', 'early-childhood', 'elementary', 'secondary', 'leadership'])],
            'pathway' => ['required', Rule::in(['standard', 'portfolio'])],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'contract' => ['required', 'file', 'mimes:pdf,doc,docx', 'max:20480'],
        ]);
        if ($data['pathway'] === 'portfolio' && ! in_array($data['level'], ['infant-toddler', 'early-childhood'], true)) {
            throw ValidationException::withMessages(['pathway' => 'The portfolio pathway is available only for Infant/Toddler and Early Childhood.']);
        }
        $settings = OnboardingSettings::get();
        if (! $settings['w9_path'] || ! Storage::disk('local')->exists($settings['w9_path'])) {
            throw ValidationException::withMessages(['contract' => 'An admin must configure the blank W-9 in Workflow Settings before approval.']);
        }
        $contract = $request->file('contract')->store('faculty-onboarding/contracts', 'local');
        if ($contract === false) {
            throw new RuntimeException('The contract could not be stored.');
        }
        try {
            DB::transaction(function () use ($data, $referral, $request, $settings, $requirements, $contract) {
                $faculty = Faculty::whereKey($referral->documentCase->faculty_id)->lockForUpdate()->firstOrFail();
                $referral = FacultyReferral::whereKey($referral->id)->lockForUpdate()->firstOrFail();
                abort_unless($referral->status === 'awaiting_setup', 409, 'This referral has already been processed.');
                $case = $referral->documentCase;
                abort_unless($case->workflowRun?->status === 'active', 409, 'Resume the workflow before approving setup.');
                [$set, $types] = $requirements->prepare($data['pathway'], (int) $settings['reminder_days']);
                $assignment = $faculty->setAssignments()->create([
                    'case_id' => $case->id, 'set_id' => $set->id, 'due_date' => $data['due_date'],
                ]);
                foreach ($types as $type) {
                    $assignment->requirements()->create([
                        'document_type_id' => $type->id,
                        'optional' => in_array($type->onboarding_key, ['portfolio-education', 'portfolio-awards'], true),
                    ]);
                    $thirdParty = app(ThirdPartyRequests::class)->ensure($case, $type);
                    if ($thirdParty) {
                        $thirdParty->update(['position' => $referral->position, 'reminder_days' => $settings['reminder_days']]);
                    }
                    if ($type->onboarding_key === 'resume') {
                        foreach ($referral->attachments()->where('kind', 'resume')->get() as $attachment) {
                            $faculty->uploads()->create([
                                'document_type_id' => $type->id, 'case_id' => $case->id,
                                'file_group_id' => (string) Str::uuid(), 'original_name' => $attachment->original_name,
                                'path' => $attachment->path, 'mime_type' => $attachment->mime_type,
                                'size' => Storage::disk('local')->size($attachment->path), 'uploaded_at' => now(),
                            ]);
                        }
                    }
                }
                $referral->update([
                    'status' => 'collecting', 'level' => $data['level'], 'pathway' => $data['pathway'],
                    'contract_path' => $contract, 'setup_approved_at' => now(), 'setup_approved_by' => $request->user()->id,
                ]);
                $notifications = app(FacultyDocumentNotifications::class);
                $notifications->issueLink($faculty, now()->addDays(60));
                Workflows::signalSubject($case::SUBJECT_TYPE, $case->id);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($contract);
            throw $exception;
        }
        try {
            $notifications->invitation($referral->fresh());
        } catch (Throwable $exception) {
            Log::warning('Faculty onboarding invitation failed.', ['referral_id' => $referral->id, 'exception' => $exception]);

            return back()->with('status', 'Setup approved, but the invitation could not be sent. It will be retried.');
        }

        return back()->with('status', 'Setup approved and the faculty invitation sent.');
    }

    public function download(string $token, string $kind)
    {
        $faculty = Faculty::findByUploadToken($token);
        abort_if($faculty === null || ! $faculty->hasUsableUploadLink(), 410);
        $case = $faculty->documentCases()->whereHas('workflowRun', fn ($query) => $query->whereIn('status', ['active', 'paused']))
            ->whereHas('referral', fn ($query) => $query->whereIn('status', ['collecting', 'corrections']))
            ->latest('id')->firstOrFail();
        $path = match ($kind) {
            'contract' => $case->referral->contract_path,
            'w9' => OnboardingSettings::get()['w9_path'],
            default => abort(404),
        };
        abort_if($path === null || ! Storage::disk('local')->exists($path), 404, 'The requested document is unavailable.');

        return Storage::disk('local')->download($path, $kind.'.'.pathinfo($path, PATHINFO_EXTENSION), ['X-Content-Type-Options' => 'nosniff']);
    }
}
