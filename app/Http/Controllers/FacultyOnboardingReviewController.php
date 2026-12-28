<?php

namespace App\Http\Controllers;

use App\Faculty\DocumentProgress;
use App\Faculty\FacultyDocumentNotifications;
use App\Faculty\FacultyOnboardingArchive;
use App\Faculty\FacultyOnboardingNotifications;
use App\Faculty\ThirdPartyRequests;
use App\Models\Faculty;
use App\Models\FacultyDocumentType;
use App\Models\FacultyReferral;
use App\Models\FacultyThirdPartyInvitation;
use App\Workflows\Workflows;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class FacultyOnboardingReviewController extends Controller
{
    public function approve(Request $request, FacultyReferral $referral, FacultyOnboardingArchive $archive, FacultyOnboardingNotifications $notifications)
    {
        abort_unless($request->user()->canManageFacultyDocuments(), 403);
        DB::transaction(function () use ($request, $referral, $archive) {
            $faculty = Faculty::whereKey($referral->documentCase->faculty_id)->lockForUpdate()->firstOrFail();
            $referral = FacultyReferral::whereKey($referral->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($referral->status, ['collecting', 'corrections'], true), 409);
            abort_unless($referral->documentCase->workflowRun?->status === 'active', 409, 'The workflow must be active before approval.');
            $progress = DocumentProgress::for($faculty, $referral->case_id);
            if (! $progress['all_reviewed']) {
                throw ValidationException::withMessages(['approval' => 'All required materials and corrections must be received and reviewed before approval.']);
            }
            try {
                $archive->files($referral);
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages(['approval' => $exception->getMessage()]);
            }
            $version = $referral->approval_version + 1;
            $approvedAt = now();
            $referral->approvals()->create(['version' => $version, 'approved_at' => $approvedAt, 'approved_by' => $request->user()->id]);
            $referral->update(['status' => 'approved', 'approved_at' => $approvedAt, 'approved_by' => $request->user()->id,
                'approval_version' => $version,
                'finance_notified_at' => null, 'finance_claimed_at' => null]);
            Workflows::signalSubject($referral->documentCase::SUBJECT_TYPE, $referral->case_id);
        });
        try {
            $notifications->finance($referral->fresh());
        } catch (Throwable $exception) {
            Log::warning('Faculty Finance notification failed.', ['referral_id' => $referral->id, 'exception' => $exception]);

            return back()->with('status', 'Approved and locked, but Finance was not notified. The notification will be retried.');
        }

        return back()->with('status', 'Faculty onboarding approved and Finance notified.');
    }

    public function requestCorrection(Request $request, FacultyReferral $referral, FacultyOnboardingNotifications $notifications)
    {
        abort_unless($request->user()->canManageFacultyDocuments(), 403);
        $data = $request->validate([
            'document_type_id' => ['required', 'integer', 'exists:faculty_document_types,id'],
            'invitation_id' => ['nullable', 'integer', 'exists:faculty_third_party_invitations,id'],
            'instructions' => ['required', 'string', 'max:4000'],
        ]);
        $correction = DB::transaction(function () use ($request, $referral, $data) {
            $faculty = Faculty::whereKey($referral->documentCase->faculty_id)->lockForUpdate()->firstOrFail();
            $referral = FacultyReferral::whereKey($referral->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($referral->status, ['collecting', 'corrections', 'approved'], true), 409);
            $case = $referral->documentCase;
            $run = $case->workflowRun;
            abort_unless(in_array($run?->status, ['active', 'completed'], true), 409, 'Resume the workflow before requesting a correction.');
            abort_if($run->status === 'completed', 409, 'Completed onboarding cannot be corrected. Start a new workflow instead.');
            $type = FacultyDocumentType::findOrFail($data['document_type_id']);
            abort_unless($case->assignments()->whereHas('requirements', fn ($query) => $query->where('document_type_id', $type->id))->exists(), 404);
            abort_if($type->staff_provided, 409, 'Records must correct staff-provided documents directly.');
            $invitation = null;
            if ($type->third_party) {
                if (empty($data['invitation_id'])) {
                    throw ValidationException::withMessages(['invitation_id' => 'Choose the recommender who needs to revise their response.']);
                }
                $invitation = FacultyThirdPartyInvitation::whereKey($data['invitation_id'])
                    ->whereHas('thirdPartyRequest', fn ($query) => $query->where('case_id', $case->id)->where('document_type_id', $type->id))
                    ->lockForUpdate()->firstOrFail();
                abort_if($invitation->revoked_at !== null || $invitation->submitted_at === null || $invitation->reopened, 409);
                $invitation->update(['reopened' => true]);
                if ($invitation->expires_at->isPast()) {
                    app(ThirdPartyRequests::class)->issueToken($invitation);
                }
            } elseif (! empty($data['invitation_id'])) {
                throw ValidationException::withMessages(['invitation_id' => 'This document is not a recommender response.']);
            }
            if ($referral->corrections()->where('document_type_id', $type->id)
                ->where('invitation_id', $invitation?->id)->whereNull('completed_at')->exists()) {
                throw ValidationException::withMessages(['document_type_id' => 'A correction is already outstanding for this item.']);
            }
            if ($invitation === null && ! $faculty->hasUsableUploadLink()) {
                app(FacultyDocumentNotifications::class)->issueLink($faculty, now()->addDays(60));
            }
            $wasApproved = $referral->status === 'approved';
            $referral->update(['status' => 'corrections', 'approved_at' => null, 'approved_by' => null,
                'ready_notified_at' => null, 'ready_claimed_at' => null, 'ready_version' => $referral->ready_version + 1,
                'finance_notified_at' => null, 'finance_claimed_at' => null]);
            $correction = $referral->corrections()->create([
                'document_type_id' => $type->id, 'invitation_id' => $invitation?->id,
                'requested_by' => $request->user()->id, 'instructions' => $data['instructions'],
            ]);
            if ($wasApproved) {
                Workflows::sendBack($run, 'collect-documents', 'Records requested an onboarding correction.', $request->user());
            }

            return $correction;
        });
        try {
            $notifications->correction($correction);
        } catch (Throwable $exception) {
            Log::warning('Faculty correction notification failed.', ['correction_id' => $correction->id, 'exception' => $exception]);

            return back()->with('status', 'Correction requested, but the notification could not be sent. It will be retried.');
        }

        return back()->with('status', 'Correction requested and the recipient notified.');
    }

    public function archive(Request $request, FacultyReferral $referral, FacultyOnboardingArchive $archive)
    {
        $path = null;
        try {
            DB::transaction(function () use ($referral, $archive, &$path) {
                Faculty::whereKey($referral->documentCase->faculty_id)->lockForUpdate()->firstOrFail();
                $referral = FacultyReferral::whereKey($referral->id)->lockForUpdate()->firstOrFail();
                abort_unless($referral->status === 'approved', 409, 'The file must be approved before download.');
                try {
                    $path = $archive->create($referral);
                } catch (RuntimeException $exception) {
                    throw ValidationException::withMessages(['archive' => $exception->getMessage()]);
                }
            });
        } catch (Throwable $exception) {
            if ($path !== null && is_file($path)) {
                unlink($path);
            }
            throw $exception;
        }

        return response()->download($path, 'faculty-onboarding-'.$referral->id.'.zip', [
            'Content-Type' => 'application/zip', 'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend(true);
    }
}
