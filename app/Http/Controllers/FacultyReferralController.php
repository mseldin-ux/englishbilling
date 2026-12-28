<?php

namespace App\Http\Controllers;

use App\Faculty\DocumentProgress;
use App\Faculty\FacultyReferralNotifications;
use App\Models\Faculty;
use App\Models\FacultyDocumentUpload;
use App\Models\FacultyReferral;
use App\Models\FacultyReferralAttachment;
use App\Workflows\FacultyDocumentsWorkflow;
use App\Workflows\Workflows;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class FacultyReferralController extends Controller
{
    public function index()
    {
        return view('faculty.referrals.index', [
            'referrals' => FacultyReferral::with('documentCase.faculty')->orderByDesc('id')->paginate(30),
        ]);
    }

    public function create(Request $request)
    {
        return view('faculty.referrals.create', ['user' => $request->user()]);
    }

    public function store(Request $request, FacultyReferralNotifications $notifications)
    {
        $data = $request->validate([
            'director_name' => ['required', 'string', 'max:255'],
            'director_title' => ['required', 'string', 'max:255'],
            'position' => ['required', 'string', 'max:255'],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:32'],
            'has_degree' => ['required', 'boolean'],
            'other_contact' => ['nullable', 'string', 'max:4000'],
            'resume' => ['nullable', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,doc,docx'],
            'documents' => ['nullable', 'array', 'max:20'],
            'documents.*' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,doc,docx'],
        ]);
        $storedPaths = [];
        try {
            $referral = DB::transaction(function () use ($data, $request, &$storedPaths) {
                $faculty = Faculty::create([
                    'first_name' => $data['first_name'], 'last_name' => $data['last_name'], 'email' => $data['email'],
                ]);
                $case = $faculty->documentCases()->create(['created_by' => $request->user()->id]);
                $referral = $case->referral()->create([
                    'submitted_by' => $request->user()->id,
                    'director_name' => $data['director_name'], 'director_title' => $data['director_title'],
                    'position' => $data['position'], 'phone' => $data['phone'],
                    'has_degree' => $data['has_degree'], 'other_contact' => $data['other_contact'] ?? null,
                ]);
                $files = collect($data['documents'] ?? [])->map(fn ($file) => ['file' => $file, 'kind' => 'other']);
                if (isset($data['resume'])) {
                    $files->prepend(['file' => $data['resume'], 'kind' => 'resume']);
                }
                foreach ($files as $item) {
                    $file = $item['file'];
                    $path = $file->store('faculty-referrals/'.$referral->id, 'local');
                    if ($path === false) {
                        throw new RuntimeException('A referral document could not be stored.');
                    }
                    $storedPaths[] = $path;
                    $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
                    $name = mb_substr(preg_replace('/[\x00-\x1F\x7F]/', '', $name), 0, 255);
                    $referral->attachments()->create([
                        'path' => $path, 'original_name' => $name ?: Str::uuid().'.'.$file->guessExtension(),
                        'mime_type' => $file->getMimeType() ?: 'application/octet-stream', 'kind' => $item['kind'],
                    ]);
                }
                Workflows::trigger(FacultyDocumentsWorkflow::TRIGGER, $case->id, $request->user());

                return $referral;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);
            throw $exception;
        }

        try {
            $notifications->send($referral);
        } catch (Throwable $exception) {
            Log::warning('Faculty referral notification failed.', ['referral_id' => $referral->id, 'exception' => $exception]);

            return redirect()->route('faculty-referrals.show', $referral)->with('status',
                'Referral saved, but Records could not be notified. Please contact Records; notification will be retried.');
        }

        return redirect()->route('faculty-referrals.show', $referral)
            ->with('status', 'Referral saved and Records notified. Awaiting Records setup.');
    }

    public function show(FacultyReferral $referral)
    {
        $referral->load('documentCase.faculty', 'documentCase.workflowRun.events.user', 'attachments',
            'corrections.documentType', 'corrections.invitation', 'approvals.approver');
        $progress = DocumentProgress::for($referral->documentCase->faculty, $referral->case_id);
        $uploads = $referral->documentCase->faculty->uploads()->where('case_id', $referral->case_id)
            ->with('documentType')->orderBy('id')->get();

        return view('faculty.referrals.show', compact('referral', 'progress', 'uploads'));
    }

    public function download(FacultyReferral $referral, FacultyReferralAttachment $attachment)
    {
        abort_unless($attachment->referral_id === $referral->id, 404);
        abort_unless(Storage::disk('local')->exists($attachment->path), 404, 'The referral document is unavailable.');

        return Storage::disk('local')->download($attachment->path, $attachment->original_name, [
            'Content-Type' => $attachment->mime_type,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function downloadDocument(FacultyReferral $referral, FacultyDocumentUpload $upload)
    {
        abort_unless($upload->case_id === $referral->case_id && $upload->faculty_id === $referral->documentCase->faculty_id, 404);
        abort_unless(Storage::disk('local')->exists($upload->path), 404, 'The stored document file is unavailable.');

        return Storage::disk('local')->download($upload->path, $upload->original_name, [
            'Content-Type' => $upload->mime_type,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function downloadContract(FacultyReferral $referral)
    {
        abort_if($referral->contract_path === null || ! Storage::disk('local')->exists($referral->contract_path), 404);

        return Storage::disk('local')->download($referral->contract_path, 'personalized-contract.'.pathinfo($referral->contract_path, PATHINFO_EXTENSION), [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
