<?php

namespace App\Http\Controllers;

use App\Faculty\ThirdPartyRequests;
use App\Models\Faculty;
use App\Models\FacultyOnboardingCorrection;
use App\Models\FacultyThirdPartyInvitation;
use App\Models\FacultyThirdPartyRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FacultyThirdPartyController extends Controller
{
    public function addFromFaculty(Request $request, string $token, FacultyThirdPartyRequest $thirdPartyRequest, ThirdPartyRequests $service)
    {
        $faculty = $this->faculty($token, $thirdPartyRequest);
        $this->add($request, $faculty, $thirdPartyRequest, $service, $token);

        return redirect()->route('faculty.portal.show', $token)->with('upload_status', 'The third-party invitation was created.');
    }

    public function replaceFromFaculty(Request $request, string $token, FacultyThirdPartyInvitation $invitation, ThirdPartyRequests $service)
    {
        $this->faculty($token, $invitation->thirdPartyRequest);
        $this->replace($request, $invitation, $service, $token);

        return redirect()->route('faculty.portal.show', $token)->with('upload_status', 'The prior link was revoked and the replacement saved. Invitations are emailed while the workflow is active.');
    }

    public function reopen(Faculty $faculty, FacultyThirdPartyInvitation $invitation, ThirdPartyRequests $service)
    {
        abort_unless($invitation->thirdPartyRequest->documentCase->faculty_id === $faculty->id, 404);
        $status = DB::transaction(function () use ($faculty, $invitation) {
            Faculty::whereKey($faculty->id)->lockForUpdate()->firstOrFail();
            $invitation = FacultyThirdPartyInvitation::whereKey($invitation->id)->lockForUpdate()->firstOrFail();
            $invitation->load('thirdPartyRequest.documentCase.workflowRun');
            $thirdPartyRequest = $invitation->thirdPartyRequest;
            abort_if($thirdPartyRequest->documentCase->referral !== null, 409, 'Request onboarding corrections from the referral review page.');
            $status = $thirdPartyRequest->documentCase->workflowRun?->status;
            abort_unless(in_array($status, ['active', 'paused'], true), 409);
            abort_unless(in_array($thirdPartyRequest->method, ['recommendation', 'letter'], true), 409, 'Uploaded files may be replaced without reopening.');
            abort_unless($thirdPartyRequest->documentCase->assignments()
                ->whereHas('requirements', fn ($query) => $query->where('document_type_id', $thirdPartyRequest->document_type_id))->exists(), 409);
            abort_if($invitation->revoked_at !== null || $invitation->submitted_at === null || $invitation->reopened, 409);
            $invitation->forceFill(['reopened' => true])->save();
            $thirdPartyRequest->documentCase->assignments()
                ->whereHas('requirements', fn ($query) => $query->where('document_type_id', $thirdPartyRequest->document_type_id))
                ->update(['completed_notified_at' => null]);

            return $status;
        });
        if ($status === 'active') {
            $service->send($invitation->fresh());
        }

        return back()->with('status', 'The response was reopened; a new submission is required.');
    }

    private function add(Request $request, Faculty $faculty, FacultyThirdPartyRequest $thirdPartyRequest, ThirdPartyRequests $service, string $token): void
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'position' => ['nullable', 'string', 'max:255'],
        ]);
        $invitation = DB::transaction(function () use ($faculty, $thirdPartyRequest, $data, $service, $token) {
            $lockedFaculty = Faculty::whereKey($faculty->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedFaculty->hasUsableUploadLink()
                && hash_equals($lockedFaculty->upload_token_hash, Faculty::hashToken($token)), 410);
            $thirdPartyRequest->refresh()->load('documentCase.workflowRun', 'documentCase.referral', 'documentType');
            abort_if($thirdPartyRequest->documentCase->referral !== null
                && ! in_array($thirdPartyRequest->documentCase->referral->status, ['collecting', 'corrections'], true), 409, 'This onboarding portal is locked.');
            if ($thirdPartyRequest->method === 'recommendation' && ! ($data['position'] ?? $thirdPartyRequest->position)) {
                throw ValidationException::withMessages(['position' => 'Enter the faculty position before inviting a recommender.']);
            }
            abort_unless(in_array($thirdPartyRequest->documentCase->workflowRun?->status, ['active', 'paused'], true), 409);
            abort_unless($thirdPartyRequest->documentCase->assignments()
                ->whereHas('requirements', fn ($query) => $query->where('document_type_id', $thirdPartyRequest->document_type_id))->exists(), 409);
            if ($thirdPartyRequest->documentCase->referral) {
                $key = $thirdPartyRequest->documentType->onboarding_key;
                $limit = $key === 'recommendation' ? 5 : (str_starts_with($key ?? '', 'letter-') ? 1 : null);
                if ($limit !== null && $thirdPartyRequest->invitations()->whereNull('revoked_at')->count() >= $limit) {
                    throw ValidationException::withMessages(['email' => "This request allows at most {$limit} active invitation(s)."]);
                }
            }
            if ($thirdPartyRequest->invitations()->whereNull('revoked_at')->whereRaw('LOWER(email) = ?', [mb_strtolower($data['email'])])->exists()) {
                throw ValidationException::withMessages(['email' => 'This email address has already been invited for this request.']);
            }
            if (! empty($data['position'])) {
                $thirdPartyRequest->update(['position' => $data['position']]);
            }
            $invitation = new FacultyThirdPartyInvitation(['request_id' => $thirdPartyRequest->id,
                'name' => $data['name'], 'email' => $data['email']]);
            $service->issueToken($invitation);

            return $invitation;
        });
        if ($thirdPartyRequest->documentCase->workflowRun->status === 'active') {
            $service->send($invitation);
        }
    }

    private function replace(Request $request, FacultyThirdPartyInvitation $invitation, ThirdPartyRequests $service, string $token): void
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'max:255']]);
        $thirdPartyRequest = $invitation->thirdPartyRequest;
        $faculty = $thirdPartyRequest->documentCase->faculty;
        $replacement = DB::transaction(function () use ($faculty, $thirdPartyRequest, $invitation, $data, $service, $token) {
            $lockedFaculty = Faculty::whereKey($faculty->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedFaculty->hasUsableUploadLink()
                && hash_equals($lockedFaculty->upload_token_hash, Faculty::hashToken($token)), 410);
            $invitation->refresh();
            $thirdPartyRequest->load('documentCase.workflowRun');
            abort_if($thirdPartyRequest->documentCase->referral !== null
                && ! in_array($thirdPartyRequest->documentCase->referral->status, ['collecting', 'corrections'], true), 409, 'This onboarding portal is locked.');
            abort_unless(in_array($thirdPartyRequest->documentCase->workflowRun?->status, ['active', 'paused'], true), 409);
            abort_unless($thirdPartyRequest->documentCase->assignments()
                ->whereHas('requirements', fn ($query) => $query->where('document_type_id', $thirdPartyRequest->document_type_id))->exists(), 409);
            abort_if($invitation->revoked_at !== null, 409);
            if ($thirdPartyRequest->invitations()->whereNull('revoked_at')->whereKeyNot($invitation->id)
                ->whereRaw('LOWER(email) = ?', [mb_strtolower($data['email'])])->exists()) {
                throw ValidationException::withMessages(['email' => 'This email address has already been invited for this request.']);
            }
            $invitation->forceFill(['revoked_at' => now()])->save();
            $thirdPartyRequest->documentCase->assignments()
                ->whereHas('requirements', fn ($query) => $query->where('document_type_id', $thirdPartyRequest->document_type_id))
                ->update(['completed_notified_at' => null]);
            $replacement = new FacultyThirdPartyInvitation(['request_id' => $thirdPartyRequest->id,
                'name' => $data['name'], 'email' => $data['email']]);
            $service->issueToken($replacement);
            FacultyOnboardingCorrection::where('invitation_id', $invitation->id)->whereNull('completed_at')
                ->update(['invitation_id' => $replacement->id, 'notified_at' => null, 'notification_claimed_at' => null]);

            return $replacement;
        });
        if ($thirdPartyRequest->documentCase->workflowRun->status === 'active') {
            $service->send($replacement);
        }
    }

    private function faculty(string $token, FacultyThirdPartyRequest $thirdPartyRequest): Faculty
    {
        $faculty = Faculty::findByUploadToken($token);
        abort_if($faculty === null || ! $faculty->hasUsableUploadLink(), 404);
        abort_unless($thirdPartyRequest->documentCase->faculty_id === $faculty->id, 404);

        return $faculty;
    }
}
