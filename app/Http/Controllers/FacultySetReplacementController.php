<?php

namespace App\Http\Controllers;

use App\Faculty\FacultyDocumentNotifications;
use App\Faculty\FacultyOnboardingNotifications;
use App\Faculty\OnboardingRequirements;
use App\Faculty\OnboardingSettings;
use App\Faculty\ThirdPartyRequests;
use App\Models\Faculty;
use App\Models\FacultyDocumentSet;
use App\Models\FacultyReferral;
use App\Models\FacultySetAssignment;
use App\Workflows\Workflows;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class FacultySetReplacementController extends Controller
{
    public function store(Request $request, Faculty $faculty, FacultySetAssignment $assignment,
        OnboardingRequirements $requirements, FacultyOnboardingNotifications $onboardingNotifications,
        FacultyDocumentNotifications $documentNotifications)
    {
        $data = $request->validate([
            'pathway' => ['nullable', Rule::in(['standard', 'portfolio'])],
            'set_id' => ['nullable', 'integer'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);
        [$caseId, $referralId] = DB::transaction(function () use ($request, $faculty, $assignment, $data, $requirements) {
            $faculty = Faculty::whereKey($faculty->id)->lockForUpdate()->firstOrFail();
            $assignment = FacultySetAssignment::whereKey($assignment->id)->where('faculty_id', $faculty->id)
                ->with(['set', 'requirements'])->lockForUpdate()->firstOrFail();
            $case = $faculty->documentCases()->latest('id')->firstOrFail();
            abort_unless($assignment->case_id === $case->id && $case->workflowRun?->status === 'active', 409,
                'Only a set in the active request can be replaced.');
            $referral = FacultyReferral::where('case_id', $case->id)->lockForUpdate()->first();
            if ($referral) {
                abort_unless($referral->status === 'collecting', 409, 'Onboarding must be collecting documents to replace its set.');
                abort_if($referral->corrections()->whereNull('completed_at')->exists(), 409,
                    'Complete outstanding corrections before replacing the document set.');
                if (empty($data['pathway']) || $data['pathway'] === $referral->pathway) {
                    throw ValidationException::withMessages(['pathway' => 'Choose a different onboarding pathway.']);
                }
                if ($data['pathway'] === 'portfolio' && ! in_array($referral->level, ['infant-toddler', 'early-childhood'], true)) {
                    throw ValidationException::withMessages(['pathway' => 'The portfolio pathway is available only for Infant/Toddler and Early Childhood.']);
                }
                $settings = OnboardingSettings::get();
                [$set, $types] = $requirements->prepare($data['pathway'], (int) $settings['reminder_days']);
            } else {
                if (empty($data['set_id'])) {
                    throw ValidationException::withMessages(['set_id' => 'Choose a replacement document set.']);
                }
                $set = FacultyDocumentSet::whereNull('archived_at')
                    ->whereDoesntHave('documentTypes', fn ($query) => $query->whereNotNull('onboarding_key'))
                    ->with(['documentTypes' => fn ($query) => $query->whereNull('faculty_document_types.archived_at')])
                    ->findOrFail($data['set_id']);
                $types = $set->documentTypes->all();
            }
            if ($set->id === $assignment->set_id || $faculty->setAssignments()->where('case_id', $case->id)
                ->where('set_id', $set->id)->whereKeyNot($assignment->id)->exists()) {
                throw ValidationException::withMessages(['set_id' => 'Choose a different set that is not already assigned.']);
            }
            if ($types === []) {
                throw ValidationException::withMessages(['set_id' => 'The replacement set has no active document types.']);
            }
            $oldSet = $assignment->set;
            $oldRequirements = $assignment->requirements->map(fn ($item) => [
                'document_type_id' => $item->document_type_id, 'optional' => (bool) $item->optional,
            ])->all();
            $ids = array_map(fn ($type) => $type->id, $types);
            $assignment->requirements()->whereNotIn('document_type_id', $ids)->delete();
            foreach ($types as $type) {
                $assignment->requirements()->updateOrCreate(['document_type_id' => $type->id], [
                    'optional' => $referral !== null && in_array($type->onboarding_key, ['portfolio-education', 'portfolio-awards'], true),
                ]);
                $thirdParty = app(ThirdPartyRequests::class)->ensure($case, $type);
                if ($thirdParty && $referral) {
                    $thirdParty->update(['position' => $referral->position, 'reminder_days' => $settings['reminder_days']]);
                }
            }
            $assignment->update(['set_id' => $set->id, 'due_date' => $data['due_date'], 'completed_notified_at' => null]);
            if ($referral) {
                $referral->update([
                    'pathway' => $data['pathway'], 'ready_version' => $referral->ready_version + 1,
                    'ready_notified_at' => null, 'ready_claimed_at' => null,
                    'invitation_version' => $referral->invitation_version + 1, 'requirements_changed' => true,
                    'invitation_notified_at' => null, 'invitation_claimed_at' => null,
                ]);
            }
            Workflows::event($case->workflowRun, 'collect-documents', 'updated', $request->user(),
                "Document set replaced: {$oldSet->name} → {$set->name}.",
                ['previous_set_id' => $oldSet->id, 'new_set_id' => $set->id, 'previous_requirements' => $oldRequirements]);
            Workflows::signalSubject($case::SUBJECT_TYPE, $case->id);

            return [$case->id, $referral?->id];
        });

        try {
            if ($referralId !== null) {
                $sent = $onboardingNotifications->invitation(FacultyReferral::findOrFail($referralId));
            } else {
                $faculty->refresh();
                if ($faculty->upload_token_revoked_at !== null) {
                    throw new RuntimeException('The faculty portal link is revoked.');
                }
                if (! $faculty->hasUsableUploadLink()) {
                    $documentNotifications->issueLink($faculty, now()->addDays(60));
                }
                $sent = $documentNotifications->send($faculty->fresh(), false, true, null, $caseId, true);
                if ($sent) {
                    $documentNotifications->markMissingRequirementsNotified($faculty->fresh(), $caseId);
                }
            }
        } catch (Throwable $exception) {
            Log::warning('Faculty document set replacement notification failed.', ['faculty_id' => $faculty->id, 'case_id' => $caseId, 'exception' => $exception]);

            return back()->withErrors(['notification' => $referralId
                ? 'The set was replaced, but the candidate could not be notified. Notification will be retried.'
                : 'The set was replaced, but the candidate could not be notified. Issue a new portal link to retry.']);
        }

        return back()->with('status', $sent
            ? 'Document set replaced and the candidate notified.'
            : 'Document set replaced; the candidate notification is pending.');
    }
}
