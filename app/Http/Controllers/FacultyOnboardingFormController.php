<?php

namespace App\Http\Controllers;

use App\Billing\PdfRenderer;
use App\Faculty\FacultyDocumentWorkflowSync;
use App\Models\Faculty;
use App\Models\FacultyDocumentType;
use App\Models\FacultyOnboardingCorrection;
use App\Models\FacultyOnboardingForm;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class FacultyOnboardingFormController extends Controller
{
    public function store(Request $request, string $token, FacultyDocumentType $type, PdfRenderer $renderer)
    {
        $faculty = Faculty::findByUploadToken($token);
        abort_if($faculty === null || ! $faculty->hasUsableUploadLink(), 410);
        $key = $type->onboarding_key;
        abort_unless(in_array($key, ['pd-chart', 'essay-philosophy', 'essay-experience', 'essay-summary'], true), 404);
        if ($key === 'pd-chart') {
            $data = $request->validate([
                'entries' => ['required', 'array', 'min:1', 'max:100'],
                'entries.*' => ['required', 'array:date,description,activity,hours'],
                'entries.*.date' => ['nullable', 'string', 'max:100'],
                'entries.*.description' => ['nullable', 'string', 'max:1000'],
                'entries.*.activity' => ['nullable', 'string', 'max:500'],
                'entries.*.hours' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            ]);
            $entries = collect($data['entries'])->filter(fn ($row) => collect($row)->contains(fn ($value) => $value !== null && $value !== ''))->values();
            if ($entries->isEmpty()) {
                throw ValidationException::withMessages(['entries' => 'Enter at least one professional development event.']);
            }
            foreach ($entries as $entry) {
                if (collect(['date', 'description', 'activity', 'hours'])->contains(fn ($field) => ! isset($entry[$field]) || $entry[$field] === '')) {
                    throw ValidationException::withMessages(['entries' => 'Complete all fields for every professional development event.']);
                }
            }
            $data['entries'] = $entries->all();
        } else {
            $data = $request->validate(['essay' => ['required', 'string', 'max:10000']]);
        }
        $path = null;
        try {
            DB::transaction(function () use ($faculty, $token, $type, $key, $data, $renderer, &$path) {
                $faculty = Faculty::whereKey($faculty->id)->lockForUpdate()->firstOrFail();
                abort_unless($faculty->hasUsableUploadLink() && hash_equals($faculty->upload_token_hash, Faculty::hashToken($token)), 410);
                $case = $faculty->documentCases()->whereHas('workflowRun', fn ($query) => $query->whereIn('status', ['active', 'paused']))
                    ->whereHas('referral', fn ($query) => $query->whereIn('status', ['collecting', 'corrections']))
                    ->latest('id')->firstOrFail();
                abort_unless($case->assignments()->whereHas('requirements', fn ($query) => $query->where('document_type_id', $type->id))->exists(), 404);
                $form = FacultyOnboardingForm::firstOrNew(['case_id' => $case->id, 'document_type_id' => $type->id]);
                $form->fill(['data' => $data, 'file_group_id' => $form->file_group_id ?? (string) Str::uuid()])->save();
                $pdf = $renderer->renderView('faculty.onboarding-form-pdf', [
                    'faculty' => $faculty, 'type' => $type, 'referral' => $case->referral, 'data' => $data, 'key' => $key,
                ]);
                $path = "faculty-documents/{$faculty->id}/{$type->id}/".Str::uuid().'.pdf';
                if (! Storage::disk('local')->put($path, $pdf)) {
                    throw new RuntimeException('The faculty form could not be stored.');
                }
                $faculty->uploads()->create([
                    'document_type_id' => $type->id, 'case_id' => $case->id, 'file_group_id' => $form->file_group_id,
                    'original_name' => $key.'.pdf', 'path' => $path, 'mime_type' => 'application/pdf',
                    'size' => strlen($pdf), 'uploaded_at' => now(),
                ]);
                FacultyOnboardingCorrection::whereHas('referral', fn ($query) => $query->where('case_id', $case->id))
                    ->where('document_type_id', $type->id)->whereNull('invitation_id')->whereNull('completed_at')
                    ->update(['completed_at' => now()]);
            });
        } catch (Throwable $exception) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }
        app(FacultyDocumentWorkflowSync::class)->documentChanged($faculty, $type->id);

        return redirect()->route('faculty.portal.show', $token)->with('upload_status', "{$type->name} saved.");
    }
}
