<?php

namespace App\Http\Controllers;

use App\Faculty\DocumentProgress;
use App\Faculty\FacultyDocumentUploadStore;
use App\Faculty\FacultyDocumentWorkflowSync;
use App\Models\Faculty;
use App\Models\FacultyDocumentCase;
use App\Models\FacultyDocumentType;
use App\Models\FacultyDocumentUpload;
use App\Models\FacultyOnboardingCorrection;
use App\Models\FacultyOnboardingForm;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class FacultyPortalController extends Controller
{
    public function show(string $token)
    {
        $faculty = $this->faculty($token);
        abort_if(! $faculty->hasUsableUploadLink(), 410, 'This faculty document link has expired or been revoked.');
        $case = $this->currentCase($faculty);
        $faculty->load([
            'setAssignments.set',
            'setAssignments.requirements.documentType',
            'uploads',
        ]);
        $progress = DocumentProgress::for($faculty, $case->id);
        $progress['assignments'] = $progress['assignments']
            ->map(function (array $status) {
                $status['documents'] = $status['documents']
                    ->reject(fn (array $document) => $document['type']->staff_provided)
                    ->values();

                return $status;
            })
            ->filter(fn (array $status) => $status['documents']->isNotEmpty())
            ->values();

        $forms = FacultyOnboardingForm::where('case_id', $case->id)->get()->keyBy('document_type_id');

        $editable = $case->referral === null || in_array($case->referral->status, ['collecting', 'corrections'], true);
        $corrections = FacultyOnboardingCorrection::whereHas('referral', fn ($query) => $query->where('case_id', $case->id))
            ->whereNull('invitation_id')->whereNull('completed_at')->with('documentType')->get();

        return view('faculty.portal', ['faculty' => $faculty, 'progress' => $progress, 'token' => $token, 'onboardingForms' => $forms, 'editable' => $editable, 'corrections' => $corrections]);
    }

    public function store(
        Request $request,
        string $token,
        FacultyDocumentType $type,
        FacultyDocumentUploadStore $uploadStore,
        FacultyDocumentWorkflowSync $workflowSync,
    ) {
        $faculty = $this->faculty($token);
        abort_if(! $faculty->hasUsableUploadLink(), 410, 'This faculty document link has expired or been revoked.');
        abort_if($type->staff_provided || $type->third_party, 404);
        $isCredential = $type->onboarding_key === 'montessori-credential';
        $data = $request->validate([
            'document' => ['nullable', 'required_with:replace_group', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,doc,docx'],
            'documents' => ['nullable', 'required_without:document', 'array', 'min:1', 'max:20'],
            'documents.*' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,doc,docx'],
            'replace_group' => ['nullable', 'string', 'max:36', function (string $attribute, mixed $value, \Closure $fail) {
                if ($value !== 'legacy' && ! Str::isUuid($value)) {
                    $fail('Choose a valid uploaded file to replace.');
                }
            }],
            ...($isCredential ? [
                'credential_level' => ['required', 'string', Rule::in(FacultyDocumentUpload::CREDENTIAL_LEVELS)],
                'credential_affiliation' => ['required', 'string', Rule::in(FacultyDocumentUpload::CREDENTIAL_AFFILIATIONS)],
                'credential_program' => ['required', 'string', 'max:128'],
            ] : []),
        ], [
            'document.max' => 'The document may not be larger than 20 MB.',
            'document.mimes' => 'Upload a PDF, JPEG, PNG, DOC, or DOCX file.',
            'documents.max' => 'Upload no more than 20 files at a time.',
            'documents.*.max' => 'Each document may not be larger than 20 MB.',
            'documents.*.mimes' => 'Upload PDF, JPEG, PNG, DOC, or DOCX files.',
        ]);
        if (isset($data['replace_group']) && isset($data['documents'])) {
            throw ValidationException::withMessages(['documents' => 'Replace one file at a time.']);
        }
        if ($isCredential && isset($data['documents'])) {
            throw ValidationException::withMessages(['documents' => 'Upload one credential at a time, with its own details.']);
        }
        $isEssay = in_array($type->onboarding_key, ['essay-philosophy', 'essay-experience', 'essay-summary'], true);
        if ($isEssay && isset($data['documents'])) {
            throw ValidationException::withMessages(['documents' => 'Submit one essay file at a time.']);
        }
        $files = $data['documents'] ?? [$data['document']];
        $appendMany = isset($data['documents']);
        $replaceGroupId = $data['replace_group'] ?? null;
        $credential = $isCredential ? [
            'credential_level' => $data['credential_level'],
            'credential_affiliation' => $data['credential_affiliation'],
            'credential_program' => $data['credential_program'],
        ] : null;

        $storedPaths = [];
        try {
            DB::transaction(function () use ($faculty, $token, $type, $files, $appendMany, $isEssay, $credential, &$replaceGroupId, $uploadStore, &$storedPaths) {
                $lockedFaculty = Faculty::whereKey($faculty->id)->lockForUpdate()->firstOrFail();
                abort_if(
                    ! $lockedFaculty->hasUsableUploadLink()
                        || ! hash_equals($lockedFaculty->upload_token_hash, Faculty::hashToken($token)),
                    410,
                    'This faculty document link has expired or been revoked.',
                );
                $case = $this->currentCase($lockedFaculty);
                abort_if($case->referral !== null && ! in_array($case->referral->status, ['collecting', 'corrections'], true), 409, 'This onboarding portal is locked.');
                $eligible = $lockedFaculty->setAssignments()
                    ->where('case_id', $case->id)
                    ->whereHas('requirements', fn ($query) => $query->where('document_type_id', $type->id))->exists();
                abort_unless($eligible, 404);

                if ($replaceGroupId === null && ! $appendMany && $credential === null) {
                    $currentUploads = DocumentProgress::for($lockedFaculty, $case->id)['assignments']
                        ->flatMap(fn (array $status) => $status['documents']
                            ->filter(fn (array $document) => $document['type']->id === $type->id)
                            ->flatMap(fn (array $document) => $document['uploads']))
                        ->unique(fn ($upload) => $upload->file_group_id ?? 'legacy');
                    if ($currentUploads->count() === 1) {
                        $replaceGroupId = $currentUploads->first()->file_group_id ?? 'legacy';
                    }
                }
                if ($replaceGroupId !== null) {
                    $groupQuery = $lockedFaculty->uploads()->where('document_type_id', $type->id);
                    if ($case->referral !== null) {
                        $groupQuery->where('case_id', $case->id);
                    }
                    if ($replaceGroupId === 'legacy') {
                        $groupQuery->whereNull('file_group_id');
                    } else {
                        $groupQuery->where('file_group_id', $replaceGroupId);
                    }
                    abort_unless($groupQuery->exists(), 404);
                }

                $stored = $uploadStore->store($lockedFaculty, $type, $files, $replaceGroupId, caseId: $case->id, credential: $credential);
                $storedPaths = array_map(fn ($upload) => $upload->path, $stored);
                if ($isEssay && $case->referral !== null) {
                    FacultyOnboardingForm::updateOrCreate(['case_id' => $case->id, 'document_type_id' => $type->id], [
                        'data' => [], 'file_group_id' => $stored[0]->file_group_id,
                    ]);
                }
                FacultyOnboardingCorrection::whereHas('referral', fn ($query) => $query->where('case_id', $case->id))
                    ->where('document_type_id', $type->id)->whereNull('invitation_id')->whereNull('completed_at')
                    ->update(['completed_at' => now()]);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);
            throw $exception;
        }

        $workflowSync->documentChanged($faculty, $type->id);
        $message = $replaceGroupId !== null
            ? 'File replaced successfully.'
            : (count($files) > 1 ? count($files).' files uploaded successfully.' : "{$type->name} uploaded successfully.");

        return redirect()->route('faculty.portal.show', $token)->with('upload_status', $message);
    }

    private function faculty(string $token): Faculty
    {
        $faculty = Faculty::findByUploadToken($token);
        abort_if($faculty === null, 404, 'This faculty document link is not valid.');

        return $faculty;
    }

    private function currentCase(Faculty $faculty): FacultyDocumentCase
    {
        $case = $faculty->documentCases()
            ->whereHas('workflowRun', fn ($query) => $query->whereIn('status', ['active', 'paused']))
            ->latest('id')->first();
        if ($case !== null) {
            return $case;
        }

        return $faculty->documentCases()
            ->whereHas('workflowRun', fn ($query) => $query->where('status', 'completed'))
            ->latest('id')->firstOrFail();
    }
}
