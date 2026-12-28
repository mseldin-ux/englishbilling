<?php

namespace App\Faculty;

use App\Mail\FacultyThirdPartyMail;
use App\Models\FacultyDocumentCase;
use App\Models\FacultyDocumentType;
use App\Models\FacultyThirdPartyInvitation;
use App\Models\FacultyThirdPartyRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;

class ThirdPartyRequests
{
    public function ensure(FacultyDocumentCase $case, FacultyDocumentType $type): ?FacultyThirdPartyRequest
    {
        if (! $type->third_party) {
            return null;
        }

        return FacultyThirdPartyRequest::firstOrCreate([
            'case_id' => $case->id,
            'document_type_id' => $type->id,
        ], $this->settings($type));
    }

    public function settings(FacultyDocumentType $type): array
    {
        return [
            'required_count' => $type->third_party_count,
            'reminder_days' => $type->third_party_reminder_days,
            'method' => $type->third_party_method,
            'form_url' => $type->third_party_form_url,
            'pdf_path' => $type->third_party_pdf_path,
        ];
    }

    public function issueToken(FacultyThirdPartyInvitation $invitation): void
    {
        $token = Str::random(64);
        $invitation->forceFill([
            'token_hash' => hash('sha256', $token),
            'token_encrypted' => Crypt::encryptString($token),
            'expires_at' => now()->addDays(60),
        ])->save();
    }

    public function send(FacultyThirdPartyInvitation $invitation): bool
    {
        $invitation->refresh()->load('thirdPartyRequest.documentCase.faculty',
            'thirdPartyRequest.documentCase.workflowRun', 'thirdPartyRequest.documentType');
        $request = $invitation->thirdPartyRequest;
        if ($request->documentCase->workflowRun?->status !== 'active'
            || ($request->documentCase->referral !== null && ! in_array($request->documentCase->referral->status, ['collecting', 'corrections'], true))
            || $invitation->revoked_at !== null
            || ($invitation->submitted_at !== null && ! $invitation->reopened)
            || ! $request->documentCase->assignments()
                ->whereHas('requirements', fn ($query) => $query->where('document_type_id', $request->document_type_id))->exists()) {
            return false;
        }
        if ($invitation->expires_at->isPast()) {
            $this->issueToken($invitation);
        }
        $due = $request->documentCase->assignments()
            ->whereHas('requirements', fn ($query) => $query->where('document_type_id', $request->document_type_id))
            ->min('due_date');
        $sent = Mail::to($invitation->email)->send(new FacultyThirdPartyMail(
            $invitation, $request, $due, $invitation->last_sent_at !== null,
        ));
        if ($sent === null) {
            throw new RuntimeException('The third-party invitation email was cancelled before sending.');
        }
        $invitation->forceFill(['last_sent_at' => now()])->save();

        return true;
    }
}
