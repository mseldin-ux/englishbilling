<?php

namespace App\Http\Controllers;

use App\Billing\PdfRenderer;
use App\Faculty\FacultyDocumentNotifications;
use App\Faculty\FacultyDocumentUploadStore;
use App\Faculty\FacultyDocumentWorkflowSync;
use App\Models\Faculty;
use App\Models\FacultyOnboardingCorrection;
use App\Models\FacultyThirdPartyInvitation;
use App\Models\FacultyThirdPartyRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class FacultyThirdPartyPortalController extends Controller
{
    public const AREAS = [
        'philosophy' => 'Knowledge and commitment to Montessori philosophy and practice',
        'children' => 'Supporting the development of children',
        'classroom' => 'Classroom leadership and guidance',
        'environment' => 'Learning environment design and preparation',
        'curriculum' => 'Material making and curriculum development',
        'mentoring' => 'Mentoring, training, or supporting new teachers',
        'adult_learning' => 'Staff development, presentations, parent education, course instruction, or other adult learning',
        'integrity' => 'Organizational skills, responsibility, and integrity',
    ];

    public function show(string $token)
    {
        $invitation = $this->invitation($token);

        return view('faculty.third-party-portal', [
            'invitation' => $invitation,
            'thirdPartyRequest' => $invitation->thirdPartyRequest,
            'token' => $token,
            'areas' => self::AREAS,
            'corrections' => FacultyOnboardingCorrection::where('invitation_id', $invitation->id)
                ->whereNull('completed_at')->get(),
        ]);
    }

    public function store(Request $request, string $token, FacultyDocumentUploadStore $uploadStore, PdfRenderer $pdfRenderer)
    {
        $invitation = $this->invitation($token);
        $thirdPartyRequest = $invitation->thirdPartyRequest;
        abort_if(in_array($thirdPartyRequest->method, ['recommendation', 'letter'], true)
            && $invitation->submitted_at !== null && ! $invitation->reopened, 409, 'This response was already submitted.');
        if ($thirdPartyRequest->method === 'recommendation') {
            $rules = [
                'name' => ['required', 'string', 'max:255'],
                'organization' => ['required', 'string', 'max:255'],
                'relationship' => ['required', 'string', 'max:10000'],
                'additional_comments' => ['nullable', 'string', 'max:10000'],
                'signature' => ['required', 'string', 'max:255'],
                'confirm' => ['accepted'],
                'attachments' => ['nullable', 'array', 'max:20'],
                'attachments.*' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,doc,docx'],
            ];
            foreach (array_keys(self::AREAS) as $key) {
                $rules["areas.{$key}.choice"] = ['required', Rule::in(['can_comment', 'no_comment'])];
                $rules["areas.{$key}.comment"] = ['nullable', 'string', 'max:5000'];
            }
            $data = $request->validate($rules);
            foreach ($data['areas'] as $key => $area) {
                if ($area['choice'] === 'no_comment' && ! empty($area['comment'])) {
                    throw ValidationException::withMessages([
                        "areas.{$key}.comment" => 'Remove the comment or select "Can comment" for '.self::AREAS[$key].'.',
                    ]);
                }
            }
        } elseif ($thirdPartyRequest->method === 'letter') {
            $data = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'organization' => ['nullable', 'string', 'max:255'],
                'response' => ['required', 'string', 'max:10000'],
                'signature' => ['required', 'string', 'max:255'],
                'confirm' => ['accepted'],
                'attachments' => ['nullable', 'array', 'max:20'],
                'attachments.*' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,doc,docx'],
            ]);
        } else {
            $data = $request->validate(['document' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,doc,docx']]);
        }

        $storedPaths = [];
        try {
            $submission = DB::transaction(function () use ($invitation, $token, $data, $thirdPartyRequest, $uploadStore, $pdfRenderer, &$storedPaths) {
                $faculty = Faculty::whereKey($thirdPartyRequest->documentCase->faculty_id)->lockForUpdate()->firstOrFail();
                $locked = FacultyThirdPartyInvitation::whereKey($invitation->id)->lockForUpdate()->firstOrFail();
                $settings = FacultyThirdPartyRequest::whereKey($locked->request_id)->lockForUpdate()->firstOrFail();
                $settings->load('documentCase.workflowRun', 'documentType');
                $locked->setRelation('thirdPartyRequest', $settings);
                $this->assertUsable($locked, $token);
                abort_unless($settings->method === $thirdPartyRequest->method, 409, 'The requested submission method changed. Reload this page.');
                abort_if(in_array($settings->method, ['recommendation', 'letter'], true)
                    && $locked->submitted_at !== null && ! $locked->reopened, 409, 'This response was already submitted.');

                if (in_array($settings->method, ['recommendation', 'letter'], true)) {
                    $formData = [...$data, 'position' => $settings->position, 'faculty_name' => $faculty->displayName(),
                        'submitted_at' => now()->toIso8601String()];
                    unset($formData['confirm'], $formData['attachments']);
                    $view = $settings->method === 'letter' ? 'faculty.support-letter-pdf' : 'faculty.recommendation-pdf';
                    $pdf = $pdfRenderer->renderView($view, ['data' => $formData, 'areas' => self::AREAS]);
                    $storedPath = "faculty-documents/{$faculty->id}/{$settings->document_type_id}/".Str::uuid().'.pdf';
                    if (! Storage::disk('local')->put($storedPath, $pdf)) {
                        throw new RuntimeException('The submitted form could not be stored.');
                    }
                    $storedPaths[] = $storedPath;
                    $upload = $faculty->uploads()->create([
                        'document_type_id' => $settings->document_type_id, 'case_id' => $settings->case_id, 'file_group_id' => (string) Str::uuid(),
                        'original_name' => $settings->method === 'letter' ? 'support-letter.pdf' : 'faculty-recommendation.pdf', 'path' => $storedPath,
                        'mime_type' => 'application/pdf', 'size' => strlen($pdf), 'uploaded_at' => now(),
                    ]);
                } else {
                    $formData = null;
                    $upload = $uploadStore->store($faculty, $settings->documentType, [$data['document']], caseId: $settings->case_id)[0];
                    $storedPaths[] = $upload->path;
                }
                $submission = $locked->submissions()->create([
                    'upload_id' => $upload->id, 'form_data' => $formData, 'submitted_at' => now(),
                ]);
                if (in_array($settings->method, ['recommendation', 'letter'], true) && ! empty($data['attachments'])) {
                    $attachments = $uploadStore->store($faculty, $settings->documentType, $data['attachments'], caseId: $settings->case_id);
                    foreach ($attachments as $attachment) {
                        $storedPaths[] = $attachment->path;
                        $submission->attachments()->create(['upload_id' => $attachment->id]);
                    }
                }
                $locked->forceFill(['submitted_at' => now(), 'reopened' => false, 'draft_data' => null])->save();
                FacultyOnboardingCorrection::where('invitation_id', $locked->id)->whereNull('completed_at')
                    ->update(['completed_at' => now()]);
                $settings->documentCase->assignments()
                    ->whereHas('requirements', fn ($query) => $query->where('document_type_id', $settings->document_type_id))
                    ->update(['completed_notified_at' => null]);

                return $submission;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);
            throw $exception;
        }
        $faculty = $submission->invitation->thirdPartyRequest->documentCase->faculty;
        app(FacultyDocumentWorkflowSync::class)->documentChanged($faculty, $thirdPartyRequest->document_type_id);
        app(FacultyDocumentNotifications::class)->sendCompletedSetNotifications($faculty->fresh(), $thirdPartyRequest->case_id);

        return redirect()->route('faculty.third-party.portal', $token)->with('submitted', true);
    }

    public function saveDraft(Request $request, string $token)
    {
        $invitation = $this->invitation($token);
        $rules = [
            'name' => ['nullable', 'string', 'max:255'],
            'organization' => ['nullable', 'string', 'max:255'],
            'relationship' => ['nullable', 'string', 'max:10000'],
            'additional_comments' => ['nullable', 'string', 'max:10000'],
            'signature' => ['nullable', 'string', 'max:255'],
            'response' => ['nullable', 'string', 'max:10000'],
            'areas' => ['nullable', 'array:'.implode(',', array_keys(self::AREAS))],
        ];
        foreach (array_keys(self::AREAS) as $key) {
            $rules["areas.{$key}"] = ['nullable', 'array:choice,comment'];
            $rules["areas.{$key}.choice"] = ['nullable', Rule::in(['can_comment', 'no_comment'])];
            $rules["areas.{$key}.comment"] = ['nullable', 'string', 'max:5000'];
        }
        $data = $request->validate($rules);
        DB::transaction(function () use ($invitation, $token, $data) {
            Faculty::whereKey($invitation->thirdPartyRequest->documentCase->faculty_id)->lockForUpdate()->firstOrFail();
            $locked = FacultyThirdPartyInvitation::whereKey($invitation->id)->lockForUpdate()->firstOrFail();
            $settings = FacultyThirdPartyRequest::whereKey($locked->request_id)->lockForUpdate()->firstOrFail();
            $settings->load('documentCase.workflowRun', 'documentType');
            $locked->setRelation('thirdPartyRequest', $settings);
            $this->assertUsable($locked, $token);
            abort_unless(in_array($settings->method, ['recommendation', 'letter'], true), 409);
            abort_if($locked->submitted_at !== null && ! $locked->reopened, 409, 'This response was already submitted.');
            $locked->forceFill(['draft_data' => $data])->save();
        });

        return redirect()->route('faculty.third-party.portal', $token)->with('draft_saved', true);
    }

    private function invitation(string $token): FacultyThirdPartyInvitation
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{64}$/', $token) === 1, 404);
        $invitation = FacultyThirdPartyInvitation::where('token_hash', hash('sha256', $token))
            ->with('thirdPartyRequest.documentCase.faculty', 'thirdPartyRequest.documentCase.workflowRun', 'thirdPartyRequest.documentType')
            ->firstOrFail();
        $this->assertUsable($invitation, $token);

        return $invitation;
    }

    private function assertUsable(FacultyThirdPartyInvitation $invitation, string $token): void
    {
        abort_unless(hash_equals($invitation->token_hash, hash('sha256', $token)), 404);
        abort_if($invitation->revoked_at !== null || ! $invitation->expires_at->isFuture(), 410, 'This link has expired or been revoked.');
        $case = $invitation->thirdPartyRequest->documentCase;
        abort_unless(in_array($case->workflowRun?->status, ['active', 'paused'], true), 410, 'This request is no longer active.');
        abort_if($case->referral !== null && ! in_array($case->referral->status, ['collecting', 'corrections'], true), 410, 'This request is locked.');
        abort_unless($case->assignments()->whereHas('requirements', fn ($query) => $query
            ->where('document_type_id', $invitation->thirdPartyRequest->document_type_id))->exists(), 410);
    }
}
