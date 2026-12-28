<?php

namespace App\Http\Controllers;

use App\Faculty\DocumentProgress;
use App\Faculty\FacultyDocumentNotifications;
use App\Faculty\FacultyDocumentUploadStore;
use App\Faculty\FacultyDocumentWorkflowSync;
use App\Faculty\ThirdPartyRequests;
use App\Models\Faculty;
use App\Models\FacultyDocumentCase;
use App\Models\FacultyDocumentSet;
use App\Models\FacultyDocumentType;
use App\Models\FacultyDocumentUpload;
use App\Models\FacultyReferral;
use App\Models\FacultySetAssignment;
use App\Models\FacultyThirdPartyRequest;
use App\Models\FacultyThirdPartySubmission;
use App\Models\FacultyThirdPartySubmissionFile;
use App\Models\User;
use App\Workflows\FacultyDocumentsWorkflow;
use App\Workflows\Workflows;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;
use ZipArchive;

class FacultyController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'set_id' => ['nullable', 'integer', 'exists:faculty_document_sets,id'],
            'missing' => ['nullable', Rule::in(['yes', 'no'])],
            'review_status' => ['nullable', Rule::in(['pending', 'reviewed'])],
            'sort' => ['nullable', Rule::in(['name', 'email', 'due', 'missing', 'review'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $query = Faculty::query()->with([
            'setAssignments.set.documentTypes',
            'setAssignments.requirements.documentType',
            'uploads',
            'documentCases.workflowRun',
        ]);
        if ($filters['search'] ?? null) {
            $search = '%'.$filters['search'].'%';
            $query->where(fn (Builder $builder) => $builder->where('first_name', 'like', $search)
                ->orWhere('last_name', 'like', $search)->orWhere('email', 'like', $search));
        }
        if ($filters['set_id'] ?? null) {
            $query->whereHas('setAssignments', fn (Builder $builder) => $builder
                ->where('set_id', $filters['set_id'])->whereRaw('faculty_set_assignments.case_id = '.$this->currentCaseSql()));
        }
        if (($filters['missing'] ?? null) === 'yes') {
            $this->whereMissingDocuments($query);
        } elseif (($filters['missing'] ?? null) === 'no') {
            $query->whereHas('setAssignments.requirements', fn (Builder $builder) => $builder
                ->whereRaw('faculty_set_assignments.case_id = '.$this->currentCaseSql()));
            $this->whereMissingDocuments($query, false);
        }
        if (($filters['review_status'] ?? null) === 'pending') {
            $this->whereReviewPending($query);
        } elseif (($filters['review_status'] ?? null) === 'reviewed') {
            $query->whereHas('setAssignments.requirements', fn (Builder $builder) => $builder
                ->whereRaw('faculty_set_assignments.case_id = '.$this->currentCaseSql()));
            $this->whereMissingDocuments($query, false);
            $this->whereReviewPending($query, false);
        }

        $direction = $filters['direction'] ?? 'asc';
        match ($filters['sort'] ?? 'name') {
            'email' => $query->orderBy('email', $direction)->orderBy('last_name')->orderBy('first_name'),
            'due' => $query->orderByRaw('(select min(due_date) from faculty_set_assignments where faculty_id = faculties.id and case_id = '.$this->currentCaseSql().') '.$direction)
                ->orderBy('last_name')->orderBy('first_name'),
            'missing' => $query->orderByRaw('case when exists ('.$this->missingExistsSql().') then 1 else 0 end '.$direction)
                ->orderBy('last_name')->orderBy('first_name'),
            'review' => $query->orderByRaw('case when exists ('.$this->reviewPendingExistsSql().') then 1 else 0 end '.$direction)
                ->orderBy('last_name')->orderBy('first_name'),
            default => $query->orderBy('last_name', $direction)->orderBy('first_name', $direction),
        };
        $faculty = $query->paginate(30)->withQueryString();
        $outstanding = Faculty::query()->whereHas('setAssignments.requirements', fn (Builder $builder) => $builder
            ->whereRaw('faculty_set_assignments.case_id = '.$this->currentCaseSql()));
        $this->whereMissingDocuments($outstanding);

        return view('faculty.index', [
            'faculty' => $faculty,
            'progress' => $faculty->getCollection()->mapWithKeys(fn (Faculty $person) => [$person->id => DocumentProgress::forCurrent($person)]),
            'sets' => FacultyDocumentSet::orderBy('name')->get(),
            'filters' => $filters,
            'outstandingCount' => $outstanding->count(),
            'facultyCount' => Faculty::count(),
        ]);
    }

    public function show(Faculty $faculty)
    {
        $faculty->load([
            'setAssignments.set.documentTypes',
            'setAssignments.requirements.documentType',
            'setAssignments.documentCase.workflowRun',
            'uploads.documentType',
            'uploads.reviewer',
            'documentCases.workflowRun',
        ]);
        $progress = DocumentProgress::for($faculty);
        $activeCaseId = DocumentProgress::currentCaseId($faculty);
        $availableSets = FacultyDocumentSet::whereNull('archived_at')
            ->whereDoesntHave('documentTypes', fn ($query) => $query->whereNotNull('onboarding_key'))
            ->whereNotIn('id', $faculty->setAssignments
                ->where('case_id', $activeCaseId)->pluck('set_id'))
            ->whereHas('documentTypes', fn (Builder $query) => $query->whereNull('faculty_document_types.archived_at'))
            ->with(['documentTypes' => fn ($query) => $query->whereNull('faculty_document_types.archived_at')])
            ->orderBy('name')
            ->get();

        return view('faculty.show', [
            'faculty' => $faculty,
            'progress' => $progress,
            'currentProgress' => DocumentProgress::forCurrent($faculty),
            'currentCaseId' => $activeCaseId,
            'availableSets' => $availableSets,
            'documentTypes' => FacultyDocumentType::whereNull('archived_at')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
        ]);
        $faculty = Faculty::create($data);

        return redirect()->route('faculty.show', $faculty)->with('status', 'Faculty member created.');
    }

    public function createFromForms()
    {
        $sets = FacultyDocumentSet::whereNull('archived_at')
            ->whereDoesntHave('documentTypes', fn ($query) => $query->whereNotNull('onboarding_key'))
            ->whereHas('documentTypes', fn ($query) => $query->whereNull('faculty_document_types.archived_at'))
            ->with(['documentTypes' => fn ($query) => $query->whereNull('faculty_document_types.archived_at')])
            ->orderBy('name')->get();

        return view('faculty.create', ['sets' => $sets]);
    }

    public function storeFromForms(Request $request, FacultyDocumentNotifications $notifications)
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'set_id' => ['required', Rule::exists('faculty_document_sets', 'id')
                ->where(fn ($query) => $query->whereNull('archived_at'))],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);
        $set = FacultyDocumentSet::whereNull('archived_at')
            ->whereDoesntHave('documentTypes', fn ($query) => $query->whereNotNull('onboarding_key'))
            ->with(['documentTypes' => fn ($query) => $query->whereNull('faculty_document_types.archived_at')])
            ->findOrFail($data['set_id']);
        abort_if($set->documentTypes->isEmpty(), 422, 'This document set has no active document types.');

        $faculty = DB::transaction(function () use ($data, $set, $request) {
            $faculty = Faculty::create([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'],
            ]);
            [$case] = $this->activeOrNewCase($faculty, $request->user());
            $assignment = $faculty->setAssignments()->create([
                'case_id' => $case->id,
                'set_id' => $set->id,
                'due_date' => $data['due_date'],
            ]);
            $assignment->requirements()->createMany($set->documentTypes->map(fn (FacultyDocumentType $type) => [
                'document_type_id' => $type->id,
            ])->all());
            foreach ($set->documentTypes as $type) {
                app(ThirdPartyRequests::class)->ensure($case, $type);
            }
            Workflows::trigger(FacultyDocumentsWorkflow::TRIGGER, $case->id, $request->user());

            return $faculty;
        });

        $faculty->refresh();
        $case = $faculty->documentCases()->latest('id')->firstOrFail();
        $progress = DocumentProgress::for($faculty, $case->id);
        $sent = false;
        if ($progress['faculty_missing_count'] > 0) {
            $notifications->issueLink($faculty, now()->addDays(60));
            $faculty->refresh();
            $sent = $notifications->send($faculty, false, false, null, $case->id);
        }
        if ($sent) {
            $notifications->markMissingRequirementsNotified($faculty, $case->id);
        }
        $notifications->sendCompletedSetNotifications($faculty, $case->id);

        $message = match (true) {
            $sent && $progress['staff_missing_count'] > 0 => 'Faculty created and set assigned. The upload invitation was sent; Records staff must also provide the internal documents.',
            $sent => 'Faculty created, document set assigned and upload invitation sent.',
            $progress['staff_missing_count'] > 0 => 'Faculty created and set assigned. Records staff must provide the required documents; no faculty email was sent.',
            default => 'Faculty created and document set assigned.',
        };

        return redirect()->route('faculty.show', $faculty)->with('status', $message);
    }

    public function update(Request $request, Faculty $faculty)
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
        ]);
        $faculty->update($data);

        return back()->with('status', 'Faculty information updated.');
    }

    public function assignSet(Request $request, Faculty $faculty, FacultyDocumentNotifications $notifications)
    {
        $data = $request->validate([
            'set_id' => ['required', Rule::exists('faculty_document_sets', 'id')
                ->where(fn ($query) => $query->whereNull('archived_at'))],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);
        $set = FacultyDocumentSet::with(['documentTypes' => fn ($query) => $query->whereNull('faculty_document_types.archived_at')])
            ->findOrFail($data['set_id']);
        abort_if($set->documentTypes->isEmpty(), 422, 'This document set has no document types.');
        [$assignment, $case, $isNew] = DB::transaction(function () use ($faculty, $set, $data, $request) {
            $lockedFaculty = Faculty::whereKey($faculty->id)->lockForUpdate()->firstOrFail();
            abort_if($lockedFaculty->documentCases()->latest('id')->first()?->referral !== null, 409,
                'Faculty onboarding requirements are managed on the referral page.');
            [$case, $isNew] = $this->activeOrNewCase($lockedFaculty, $request->user());
            abort_if($case->referral?->status === 'awaiting_setup', 409, 'Records must approve the referral setup before assigning documents.');
            if ($lockedFaculty->setAssignments()->where('case_id', $case->id)->where('set_id', $set->id)->exists()) {
                throw ValidationException::withMessages(['set_id' => 'This document set is already assigned in the current request.']);
            }
            $assignment = $lockedFaculty->setAssignments()->create([
                'case_id' => $case->id,
                'set_id' => $set->id,
                'due_date' => $data['due_date'],
            ]);
            $assignment->requirements()->createMany($set->documentTypes->map(fn (FacultyDocumentType $type) => [
                'document_type_id' => $type->id,
            ])->all());
            foreach ($set->documentTypes as $type) {
                app(ThirdPartyRequests::class)->ensure($case, $type);
            }

            if ($isNew) {
                Workflows::trigger(FacultyDocumentsWorkflow::TRIGGER, $case->id, $request->user());
            } else {
                Workflows::signalSubject(FacultyDocumentCase::SUBJECT_TYPE, $case->id);
            }

            return [$assignment, $case, $isNew];
        });

        $faculty->refresh();
        $progress = DocumentProgress::for($faculty, $case->id);
        $sent = false;
        $linkRevoked = $faculty->upload_token_revoked_at !== null;
        if ($progress['faculty_missing_count'] > 0 && (! $linkRevoked || $isNew)) {
            if (! $faculty->hasUsableUploadLink()) {
                $notifications->issueLink($faculty, now()->addDays(60));
                $faculty->refresh();
            }
            $sent = $notifications->send($faculty, false, false, null, $case->id);
        }
        if ($sent) {
            $notifications->markMissingRequirementsNotified($faculty, $case->id);
        }
        $notifications->sendCompletedSetNotifications($faculty, $case->id);

        return redirect()->route('faculty.show', $faculty)->with('status', $sent
            ? 'Document set assigned and faculty notified.'
            : ($linkRevoked && $progress['faculty_missing_count'] > 0
                ? 'Document set assigned, but the upload link is revoked. Issue a new link to notify faculty.'
                : ($progress['staff_missing_count'] > 0 && $progress['faculty_missing_count'] === 0
                    ? 'Document set assigned. Records staff must provide the remaining documents.'
                    : 'Document set assigned. Existing uploads already satisfy its upload requirements; review may still be pending.')));
    }

    public function updateAssignment(
        Request $request,
        Faculty $faculty,
        FacultySetAssignment $assignment,
        FacultyDocumentNotifications $notifications,
    ) {
        abort_unless($assignment->faculty_id === $faculty->id, 404);
        $assignment->load('documentCase.workflowRun');
        abort_if($assignment->documentCase?->referral?->status === 'approved', 409, 'The approved file is locked.');
        abort_unless(in_array($assignment->documentCase?->workflowRun?->status, ['active', 'paused'], true), 409,
            'Assignments in completed or cancelled request cycles are read-only.');
        $data = $request->validate([
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);
        $assignment->update(['due_date' => $data['due_date']]);
        $faculty->load(['setAssignments.set', 'setAssignments.requirements.documentType', 'uploads']);
        $progress = DocumentProgress::for($faculty, $assignment->case_id);
        $sent = false;
        if ($progress['faculty_missing_count'] > 0 && $faculty->upload_token_revoked_at === null) {
            if (! $faculty->hasUsableUploadLink()) {
                $notifications->issueLink($faculty, now()->addDays(60));
                $faculty->refresh();
            }
            $sent = $notifications->send($faculty, false, false, null, $assignment->case_id);
            if ($sent) {
                $notifications->markMissingRequirementsNotified($faculty, $assignment->case_id);
            }
        }

        return back()->with('status', $sent
            ? 'Due date updated and faculty notified of outstanding documents.'
            : ($progress['faculty_missing_count'] > 0 && $faculty->upload_token_revoked_at !== null
                ? 'Due date updated; the upload link remains revoked. Issue a new link to notify faculty.'
                : 'Due date updated.'));
    }

    public function removeSet(Faculty $faculty, FacultySetAssignment $assignment)
    {
        abort_unless($assignment->faculty_id === $faculty->id, 404);
        $assignment->load('documentCase.workflowRun');
        abort_if($assignment->documentCase?->referral !== null, 409, 'Onboarding requirements cannot be removed.');
        abort_unless(in_array($assignment->documentCase?->workflowRun?->status, ['active', 'paused'], true), 409,
            'Assignments in completed or cancelled request cycles are read-only.');
        $caseId = $assignment->case_id;
        $assignment->delete();
        Workflows::signalSubject(FacultyDocumentCase::SUBJECT_TYPE, $caseId);

        return back()->with('status', 'Document set assignment removed. Existing upload history was retained.');
    }

    public function storeSet(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:128', 'unique:faculty_document_sets,name'],
            'description' => ['nullable', 'string', 'max:4000'],
            'notify' => ['nullable', 'required_with:status_frequency', 'email', 'max:255'],
            'status_frequency' => ['nullable', 'integer', 'min:1', 'max:36500'],
            'reminder_frequency' => ['required', 'integer', 'min:1', 'max:36500'],
            'document_type_ids' => ['required', 'array', 'min:1'],
            'document_type_ids.*' => ['required', 'integer', 'distinct',
                Rule::exists('faculty_document_types', 'id')->where(fn ($query) => $query->whereNull('archived_at'))],
        ]);
        $this->assertGenericTypes($data['document_type_ids']);
        $set = DB::transaction(function () use ($data) {
            $set = FacultyDocumentSet::create([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'notify' => $data['notify'] ?? null,
                'status_frequency' => $data['status_frequency'] ?? null,
                'reminder_frequency' => $data['reminder_frequency'] ?? 1,
            ]);
            $set->documentTypes()->sync($data['document_type_ids']);

            return $set;
        });

        return redirect()->route('faculty.sets')->with('status', "{$set->name} document set created.");
    }

    public function updateSet(Request $request, FacultyDocumentSet $set, FacultyDocumentNotifications $notifications)
    {
        abort_if($set->archived_at !== null, 404);
        abort_if($set->documentTypes()->whereNotNull('onboarding_key')->exists(), 409, 'Onboarding requirements are managed by the onboarding workflow.');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:128', Rule::unique('faculty_document_sets', 'name')->ignore($set->id)],
            'description' => ['nullable', 'string', 'max:4000'],
            'notify' => ['sometimes', 'nullable', 'email', 'max:255'],
            'status_frequency' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:36500'],
            'reminder_frequency' => ['sometimes', 'required', 'integer', 'min:1', 'max:36500'],
            'document_type_ids' => ['required', 'array', 'min:1'],
            'document_type_ids.*' => ['required', 'integer', 'distinct', 'exists:faculty_document_types,id'],
        ]);
        $this->assertGenericTypes($data['document_type_ids']);
        $effectiveNotify = array_key_exists('notify', $data) ? $data['notify'] : $set->notify;
        $effectiveStatusFrequency = array_key_exists('status_frequency', $data)
            ? $data['status_frequency']
            : $set->status_frequency;
        if ($effectiveStatusFrequency !== null && $effectiveNotify === null) {
            throw ValidationException::withMessages([
                'notify' => 'Add a notification email address or leave status frequency blank.',
            ]);
        }
        $affectedAssignments = DB::transaction(function () use ($set, $data) {
            $requestedTypeIds = collect($data['document_type_ids'])->map(fn ($id) => (int) $id)->unique()->values()->all();
            $previousTypes = $set->documentTypes()->get();
            $previousTypeIds = $previousTypes->pluck('id')->all();
            $previousArchivedTypeIds = $previousTypes->whereNotNull('archived_at')->pluck('id')->all();
            $requestedArchivedTypeIds = FacultyDocumentType::whereIn('id', $requestedTypeIds)
                ->whereNotNull('archived_at')->pluck('id')->all();
            if (array_diff($requestedArchivedTypeIds, $previousArchivedTypeIds) !== []) {
                throw ValidationException::withMessages([
                    'document_type_ids' => 'Archived document types can only remain in sets they were already part of.',
                ]);
            }
            $activeTypeIds = FacultyDocumentType::whereIn('id', $requestedTypeIds)
                ->whereNull('archived_at')->pluck('id')->all();
            if ($activeTypeIds === []) {
                throw ValidationException::withMessages([
                    'document_type_ids' => 'An active document set must include at least one active document type.',
                ]);
            }
            $typeIdsToKeep = array_values(array_unique([...$activeTypeIds, ...$previousArchivedTypeIds]));
            $newTypeIds = array_diff($activeTypeIds, $previousTypeIds);
            $set->update([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'notify' => array_key_exists('notify', $data) ? $data['notify'] : $set->notify,
                'status_frequency' => array_key_exists('status_frequency', $data)
                    ? $data['status_frequency']
                    : $set->status_frequency,
                'reminder_frequency' => $data['reminder_frequency'] ?? $set->reminder_frequency ?? 1,
            ]);
            $set->documentTypes()->sync($typeIdsToKeep);
            $affected = [];
            foreach ($set->assignments()
                ->whereHas('documentCase.workflowRun', fn ($query) => $query->whereIn('status', ['active', 'paused']))
                ->get() as $assignment) {
                foreach ($newTypeIds as $typeId) {
                    $assignment->requirements()->firstOrCreate(['document_type_id' => $typeId]);
                    app(ThirdPartyRequests::class)->ensure($assignment->documentCase, FacultyDocumentType::findOrFail($typeId));
                }
                if ($newTypeIds !== []) {
                    $assignment->forceFill(['completed_notified_at' => null])->save();
                    $affected[] = $assignment->id;
                }
            }

            return $affected;
        });
        $this->notifyAssignments($affectedAssignments, $notifications);
        foreach (FacultySetAssignment::where('set_id', $set->id)
            ->with(['faculty', 'documentCase.workflowRun'])->get() as $assignment) {
            if (in_array($assignment->documentCase?->workflowRun?->status, ['active', 'paused'], true)) {
                $notifications->sendCompletedSetNotifications($assignment->faculty, $assignment->case_id);
            }
        }

        return back()->with('status', 'Document set updated. Existing assignments retain their original document requirements and uploads.');
    }

    public function storeDocumentType(Request $request, FacultyDocumentNotifications $notifications)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:128', 'unique:faculty_document_types,name'],
            'instructions' => ['nullable', 'string', 'max:4000'],
            'staff_provided' => ['sometimes', 'boolean'],
            ...$this->thirdPartyRules(),
            'set_ids' => ['sometimes', 'array'],
            'set_ids.*' => ['required', 'integer', 'distinct',
                Rule::exists('faculty_document_sets', 'id')->where(fn ($query) => $query->whereNull('archived_at'))],
        ]);
        $this->assertGenericSets($data['set_ids'] ?? []);
        $settings = $this->thirdPartySettings($request, $data);
        try {
            [$type, $affectedAssignments] = DB::transaction(function () use ($data, $settings) {
                $type = FacultyDocumentType::create([
                    'name' => $data['name'],
                    'instructions' => $data['instructions'] ?? null,
                    'staff_provided' => (bool) ($data['staff_provided'] ?? false),
                    ...$settings,
                ]);
                $type->sets()->sync($data['set_ids'] ?? []);
                $affected = [];
                foreach ($type->sets()->with('assignments')->get() as $set) {
                    foreach ($set->assignments()->whereHas('documentCase.workflowRun', fn ($query) => $query->whereIn('status', ['active', 'paused']))->get() as $assignment) {
                        $assignment->requirements()->firstOrCreate(['document_type_id' => $type->id]);
                        app(ThirdPartyRequests::class)->ensure($assignment->documentCase, $type);
                        $assignment->forceFill(['completed_notified_at' => null])->save();
                        $affected[] = $assignment->id;
                    }
                }

                return [$type, $affected];
            });
        } catch (Throwable $exception) {
            if ($request->hasFile('third_party_pdf') && $settings['third_party_pdf_path']) {
                Storage::disk('local')->delete($settings['third_party_pdf_path']);
            }
            throw $exception;
        }
        $this->notifyAssignments($affectedAssignments, $notifications);

        return redirect()->route('faculty.sets')->with('status', "{$type->name} document type created.");
    }

    public function updateDocumentType(Request $request, FacultyDocumentType $type, FacultyDocumentNotifications $notifications)
    {
        abort_if($type->archived_at !== null, 404);
        abort_if($type->onboarding_key !== null, 409, 'Onboarding requirements are managed by the onboarding workflow.');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:128', Rule::unique('faculty_document_types', 'name')->ignore($type->id)],
            'instructions' => ['nullable', 'string', 'max:4000'],
            'staff_provided' => ['sometimes', 'boolean'],
            ...$this->thirdPartyRules(),
            'set_ids' => ['sometimes', 'array'],
            'set_ids.*' => ['required', 'integer', 'distinct', 'exists:faculty_document_sets,id'],
        ]);
        $this->assertGenericSets($data['set_ids'] ?? []);
        $provider = $data['provider'] ?? ($type->third_party ? 'third_party' : (($data['staff_provided'] ?? $type->staff_provided) ? 'staff' : 'faculty'));
        $safeProviderPromotion = ! $type->third_party
            && ! $type->staff_provided
            && $provider === 'third_party'
            && ! $type->uploads()->exists();
        if ($type->requirements()->exists()
            && (($provider === 'third_party') !== $type->third_party
                || ($provider === 'staff') !== $type->staff_provided)
            && ! $safeProviderPromotion) {
            throw ValidationException::withMessages(['provider' => 'The provider cannot be changed after this type has been assigned. Create a new document type instead.']);
        }
        $settings = $this->thirdPartySettings($request, $data, $type);
        try {
            $affectedAssignments = DB::transaction(function () use ($type, $data, $settings, $safeProviderPromotion) {
                $previousSetIds = $type->sets()->pluck('faculty_document_sets.id')->all();
                $requestedSetIds = collect($data['set_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values()->all();
                $previousArchivedSetIds = $type->sets()->whereNotNull('archived_at')
                    ->pluck('faculty_document_sets.id')->all();
                $requestedArchivedSetIds = FacultyDocumentSet::whereIn('id', $requestedSetIds)
                    ->whereNotNull('archived_at')->pluck('id')->all();
                if (array_diff($requestedArchivedSetIds, $previousArchivedSetIds) !== []) {
                    throw ValidationException::withMessages([
                        'set_ids' => 'Archived document sets can only retain document types they already contained.',
                    ]);
                }
                $activeSetIds = FacultyDocumentSet::whereIn('id', $requestedSetIds)
                    ->whereNull('archived_at')->pluck('id')->all();
                $setIds = array_values(array_unique([...$activeSetIds, ...$previousArchivedSetIds]));
                $newSetIds = array_diff($activeSetIds, $previousSetIds);
                $promotedToThirdParty = $safeProviderPromotion && ($data['provider'] ?? null) === 'third_party';
                $type->update([
                    'name' => $data['name'],
                    'instructions' => $data['instructions'] ?? null,
                    'staff_provided' => (bool) ($data['staff_provided'] ?? $type->staff_provided),
                    ...$settings,
                ]);
                if ($type->third_party) {
                    $type->refresh();
                    FacultyThirdPartyRequest::where('document_type_id', $type->id)
                        ->whereHas('documentCase.workflowRun', fn ($query) => $query->whereIn('status', ['active', 'paused']))
                        ->update(app(ThirdPartyRequests::class)->settings($type));
                }
                $type->sets()->sync($setIds);

                $affected = [];
                if ($promotedToThirdParty) {
                    foreach ($type->requirements()->with('assignment.documentCase.workflowRun')->get() as $requirement) {
                        $assignment = $requirement->assignment;
                        if (in_array($assignment?->documentCase?->workflowRun?->status, ['active', 'paused'], true)) {
                            app(ThirdPartyRequests::class)->ensure($assignment->documentCase, $type);
                            $affected[] = $assignment->id;
                        }
                    }
                }
                foreach (FacultyDocumentSet::whereIn('id', $newSetIds)->get() as $set) {
                    foreach ($set->assignments()
                        ->whereHas('documentCase.workflowRun', fn ($query) => $query->whereIn('status', ['active', 'paused']))
                        ->get() as $assignment) {
                        $assignment->requirements()->firstOrCreate(['document_type_id' => $type->id]);
                        app(ThirdPartyRequests::class)->ensure($assignment->documentCase, $type);
                        $assignment->forceFill(['completed_notified_at' => null])->save();
                        $affected[] = $assignment->id;
                    }
                }

                return $affected;
            });
        } catch (Throwable $exception) {
            if ($request->hasFile('third_party_pdf') && $settings['third_party_pdf_path']) {
                Storage::disk('local')->delete($settings['third_party_pdf_path']);
            }
            throw $exception;
        }
        if ($type->third_party) {
            $affectedAssignments = array_merge($affectedAssignments, FacultySetAssignment::query()
                ->whereHas('requirements', fn ($query) => $query->where('document_type_id', $type->id))
                ->whereHas('documentCase.workflowRun', fn ($query) => $query->whereIn('status', ['active', 'paused']))
                ->pluck('id')->all());
            foreach (FacultySetAssignment::with('faculty')->whereIn('id', $affectedAssignments)->get() as $assignment) {
                $status = DocumentProgress::for($assignment->faculty, $assignment->case_id)['assignments']
                    ->first(fn ($status) => $status['assignment']->id === $assignment->id);
                if ($status !== null && ! $status['complete']) {
                    $assignment->update(['completed_notified_at' => null]);
                }
            }
        }
        $this->notifyAssignments($affectedAssignments, $notifications);

        return back()->with('status', "{$type->name} document type updated. Existing assignment requirements and uploads were retained.");
    }

    public function archiveDocumentType(FacultyDocumentType $type)
    {
        abort_if($type->archived_at !== null, 404);
        abort_if($type->onboarding_key !== null, 409);
        $type->forceFill(['archived_at' => now()])->save();

        return back()->with('status', "{$type->name} was archived. Existing assignments and upload history were retained.");
    }

    public function restoreDocumentType(FacultyDocumentType $type)
    {
        abort_if($type->archived_at === null, 404);
        $type->forceFill(['archived_at' => null])->save();

        return back()->with('status', "{$type->name} was restored for future assignments.");
    }

    public function archiveSet(FacultyDocumentSet $set)
    {
        abort_if($set->archived_at !== null, 404);
        abort_if($set->documentTypes()->whereNotNull('onboarding_key')->exists(), 409);
        $set->forceFill(['archived_at' => now()])->save();

        return back()->with('status', "{$set->name} was archived. Existing assignments and upload history were retained.");
    }

    public function restoreSet(FacultyDocumentSet $set)
    {
        abort_if($set->archived_at === null, 404);
        $set->forceFill(['archived_at' => null])->save();

        return back()->with('status', "{$set->name} was restored for future assignments.");
    }

    public function sets()
    {
        return view('faculty.sets', [
            'sets' => FacultyDocumentSet::whereDoesntHave('documentTypes', fn ($query) => $query->whereNotNull('onboarding_key'))
                ->with('documentTypes')->withCount('assignments')->orderBy('name')->get(),
            'documentTypes' => FacultyDocumentType::whereNull('onboarding_key')->with('sets')->withCount(['sets', 'requirements', 'uploads'])->orderBy('name')->get(),
        ]);
    }

    public function issueLink(Request $request, Faculty $faculty, FacultyDocumentNotifications $notifications)
    {
        abort_if($faculty->documentCases()->whereHas('referral', fn ($query) => $query->where('status', 'awaiting_setup'))
            ->whereHas('workflowRun', fn ($query) => $query->whereIn('status', ['active', 'paused']))->exists(),
            409, 'Records must approve the referral setup before sending a portal link.');
        abort_if($faculty->documentCases()->whereHas('referral', fn ($query) => $query->where('status', 'approved'))
            ->whereHas('workflowRun', fn ($query) => $query->whereIn('status', ['active', 'paused', 'completed']))->exists(),
            409, 'Request a correction before issuing another onboarding link.');
        $data = $request->validate([
            'expires_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);
        $expiresAt = isset($data['expires_at'])
            ? Carbon::parse($data['expires_at'])->endOfDay()
            : now()->addDays(60);
        $caseId = DocumentProgress::currentCaseId($faculty);
        $referral = FacultyReferral::where('case_id', $caseId)->first();
        $notifications->issueLink($faculty, $expiresAt);
        $faculty->refresh();
        $notifications->send($faculty, false, true, null, $caseId, $referral?->requirements_changed ?? false);
        $notifications->markMissingRequirementsNotified($faculty, $caseId);
        if ($referral) {
            FacultyReferral::whereKey($referral->id)->where('invitation_version', $referral->invitation_version)
                ->whereNull('invitation_notified_at')
                ->update(['invitation_notified_at' => now(), 'invitation_claimed_at' => null, 'requirements_changed' => false]);
        }

        return back()->with('status', 'A new secure upload link was emailed. The previous link no longer works.');
    }

    public function revokeLink(Faculty $faculty)
    {
        abort_if($faculty->upload_token_hash === null, 404);
        $faculty->forceFill(['upload_token_revoked_at' => now()])->save();

        return back()->with('status', 'The faculty upload link has been revoked.');
    }

    public function storeStaffUploads(
        Request $request,
        Faculty $faculty,
        FacultyDocumentType $type,
        FacultyDocumentUploadStore $uploadStore,
        FacultyDocumentNotifications $notifications,
        FacultyDocumentWorkflowSync $workflowSync,
    ) {
        abort_unless($type->staff_provided, 404);
        $data = $request->validate([
            'document' => ['nullable', 'required_with:replace_group', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,doc,docx'],
            'documents' => ['nullable', 'required_without:document', 'array', 'min:1', 'max:20'],
            'documents.*' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,doc,docx'],
            'replace_group' => ['nullable', 'string', 'max:36', function (string $attribute, mixed $value, \Closure $fail) {
                if ($value !== 'legacy' && ! Str::isUuid($value)) {
                    $fail('Choose a valid uploaded file to replace.');
                }
            }],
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

        $files = $data['documents'] ?? [$data['document']];
        $replaceGroupId = $data['replace_group'] ?? null;
        DB::transaction(function () use ($faculty, $type, $files, $replaceGroupId, $uploadStore, $request) {
            $lockedFaculty = Faculty::whereKey($faculty->id)->lockForUpdate()->firstOrFail();
            $caseId = DocumentProgress::currentCaseId($lockedFaculty);
            $onboarding = $caseId !== null && $lockedFaculty->documentCases()->whereKey($caseId)->whereHas('referral')->exists();
            abort_if($onboarding && $lockedFaculty->documentCases()->whereKey($caseId)
                ->whereHas('referral', fn ($query) => $query->where('status', 'approved'))->exists(), 409, 'The approved file is locked.');
            $eligible = $lockedFaculty->setAssignments()
                ->when($onboarding, fn ($query) => $query->where('case_id', $caseId))
                ->whereHas('requirements', fn ($query) => $query->where('document_type_id', $type->id))->exists();
            abort_unless($eligible, 404);
            if ($replaceGroupId !== null) {
                $groupQuery = $lockedFaculty->uploads()->where('document_type_id', $type->id);
                if ($onboarding) {
                    $groupQuery->where('case_id', $caseId);
                }
                if ($replaceGroupId === 'legacy') {
                    $groupQuery->whereNull('file_group_id');
                } else {
                    $groupQuery->where('file_group_id', $replaceGroupId);
                }
                abort_unless($groupQuery->exists(), 404);
            }

            $uploadStore->store($lockedFaculty, $type, $files, $replaceGroupId, $request->user()->id, $onboarding ? $caseId : null);
        });

        $workflowSync->documentChanged($faculty, $type->id, $request->user());
        $notifications->sendCompletedSetNotifications($faculty->fresh());

        return back()->with('status', count($files) > 1
            ? count($files)." {$type->name} files uploaded and marked reviewed."
            : "{$type->name} uploaded and marked reviewed.");
    }

    public function reviewUpload(
        Request $request,
        Faculty $faculty,
        FacultyDocumentUpload $upload,
        FacultyDocumentNotifications $notifications,
        FacultyDocumentWorkflowSync $workflowSync,
    ) {
        abort_unless($upload->faculty_id === $faculty->id, 404);
        DB::transaction(function () use ($request, $faculty, $upload) {
            $lockedFaculty = Faculty::whereKey($faculty->id)->lockForUpdate()->firstOrFail();
            abort_if($upload->case_id !== null && $lockedFaculty->documentCases()->whereKey($upload->case_id)
                ->whereHas('referral', fn ($query) => $query->where('status', 'approved'))->exists(), 409, 'The approved file is locked.');
            $query = $lockedFaculty->uploads()->where('document_type_id', $upload->document_type_id);
            if ($upload->file_group_id === null) {
                $query->whereNull('file_group_id');
            } else {
                $query->where('file_group_id', $upload->file_group_id);
            }
            $latest = $query->latest('id')->firstOrFail();
            abort_unless($latest->id === $upload->id, 409, 'Only the current upload can be marked reviewed.');
            $thirdPartySubmission = FacultyThirdPartySubmission::with('invitation')->where('upload_id', $upload->id)->first();
            $thirdPartySubmission ??= FacultyThirdPartySubmissionFile::with('submission.invitation')
                ->where('upload_id', $upload->id)->first()?->submission;
            if ($thirdPartySubmission !== null) {
                $invitation = $thirdPartySubmission->invitation;
                abort_if($invitation->revoked_at !== null || $invitation->reopened
                    || $invitation->submissions()->latest('id')->value('id') !== $thirdPartySubmission->id,
                    409, 'Only the current third-party submission can be marked reviewed.');
            }
            $latest->forceFill(['reviewed_at' => now(), 'reviewed_by' => $request->user()->id])->save();
        });
        $workflowSync->documentChanged($faculty, $upload->document_type_id, $request->user());
        $notifications->sendCompletedSetNotifications($faculty->fresh());

        return back()->with('status', 'The current document upload has been marked reviewed.');
    }

    public function downloadUpload(Faculty $faculty, FacultyDocumentUpload $upload)
    {
        abort_unless($upload->faculty_id === $faculty->id, 404);
        abort_unless(Storage::disk('local')->exists($upload->path), 404, 'The stored document file is unavailable.');

        return Storage::disk('local')->download($upload->path, $upload->original_name, [
            'Content-Type' => $upload->mime_type,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function downloadSet(Faculty $faculty, FacultySetAssignment $assignment)
    {
        abort_unless($assignment->faculty_id === $faculty->id, 404);
        abort_if($assignment->documentCase?->referral !== null, 409, 'Download the complete file from the approved referral.');
        $faculty->load(['setAssignments.set', 'setAssignments.requirements.documentType', 'uploads']);
        $progress = DocumentProgress::for($faculty, $assignment->case_id);
        $assignmentStatus = $progress['assignments']->first(
            fn (array $status) => $status['assignment']->id === $assignment->id,
        );
        abort_if($assignmentStatus === null, 404);
        abort_unless($assignmentStatus['complete'], 409, 'Every document in this set must be uploaded and reviewed before download.');

        $tempPath = tempnam(sys_get_temp_dir(), 'faculty-documents-');
        if ($tempPath === false) {
            throw new RuntimeException('Unable to allocate a temporary file for the document archive.');
        }
        $zip = new ZipArchive;
        if ($zip->open($tempPath, ZipArchive::OVERWRITE) !== true) {
            unlink($tempPath);
            throw new RuntimeException('Unable to create the faculty document archive.');
        }
        $ready = false;
        try {
            $usedNames = [];
            foreach ($assignmentStatus['documents'] as $document) {
                $typeName = Str::slug($document['type']->name) ?: 'document';
                $directory = $document['type']->id.'-'.$typeName;
                foreach ($document['uploads'] as $upload) {
                    if (! Storage::disk('local')->exists($upload->path)) {
                        abort(404, 'A required stored document file is unavailable.');
                    }
                    $baseName = basename($upload->original_name);
                    $filename = $directory.'/'.$baseName;
                    $suffix = 2;
                    while (isset($usedNames[$filename])) {
                        $extension = pathinfo($baseName, PATHINFO_EXTENSION);
                        $stem = pathinfo($baseName, PATHINFO_FILENAME);
                        $filename = $directory.'/'.$stem.'-'.$suffix++.($extension === '' ? '' : '.'.$extension);
                    }
                    $usedNames[$filename] = true;
                    if (! $zip->addFile(Storage::disk('local')->path($upload->path), $filename)) {
                        throw new RuntimeException('Unable to add a faculty document to the archive.');
                    }
                }
            }
            if (! $zip->close()) {
                throw new RuntimeException('Unable to finish the faculty document archive.');
            }
            $ready = true;
        } finally {
            if (! $ready) {
                $zip->close();
                unlink($tempPath);
            }
        }

        return response()->download(
            $tempPath,
            'faculty-'.$faculty->id.'-'.Str::slug($assignment->set->name).'.zip',
            ['Content-Type' => 'application/zip', 'X-Content-Type-Options' => 'nosniff'],
        )->deleteFileAfterSend(true);
    }

    private function whereMissingDocuments(Builder $query, bool $missing = true): void
    {
        $exists = $this->missingExistsSql();
        $query->whereRaw(($missing ? '' : 'not ').'exists ('.$exists.')');
    }

    private function whereReviewPending(Builder $query, bool $pending = true): void
    {
        $exists = $this->reviewPendingExistsSql();
        $query->whereRaw(($pending ? '' : 'not ').'exists ('.$exists.')');
    }

    private function missingExistsSql(): string
    {
        return 'select 1 from faculty_set_assignments as fsa '
            .'join faculty_assignment_documents as fad on fad.assignment_id = fsa.id '
            .'left join faculty_third_party_requests as ftr on ftr.case_id = fsa.case_id and ftr.document_type_id = fad.document_type_id '
            .'where fsa.faculty_id = faculties.id and fsa.case_id = '.$this->currentCaseSql().' '
            .'and (exists (select 1 from faculty_onboarding_corrections as foc '
            .'join faculty_referrals as fr on fr.id = foc.referral_id '
            .'where fr.case_id = fsa.case_id and foc.document_type_id = fad.document_type_id and foc.completed_at is null) '
            .'or (fad.optional = 0 and ((ftr.id is null and not exists (select 1 from faculty_document_uploads as fdu '
            .'where fdu.faculty_id = faculties.id and fdu.document_type_id = fad.document_type_id '
            .'and (not exists (select 1 from faculty_referrals as fr where fr.case_id = fsa.case_id) or fdu.case_id = fsa.case_id))) '
            .'or (ftr.id is not null and (select count(*) from faculty_third_party_invitations as fti '
            .'where fti.request_id = ftr.id and fti.revoked_at is null and fti.submitted_at is not null and fti.reopened = 0) < ftr.required_count))))';
    }

    private function reviewPendingExistsSql(): string
    {
        return 'select 1 from faculty_set_assignments as fsa '
            .'join faculty_assignment_documents as fad on fad.assignment_id = fsa.id '
            .'join faculty_document_uploads as fdu on fdu.faculty_id = faculties.id '
            .'and fdu.document_type_id = fad.document_type_id '
            .'and (not exists (select 1 from faculty_referrals as fr where fr.case_id = fsa.case_id) or fdu.case_id = fsa.case_id) '
            .'and not exists (select 1 from faculty_document_uploads as newer '
            .'where newer.faculty_id = fdu.faculty_id and newer.document_type_id = fdu.document_type_id '
            .'and (not exists (select 1 from faculty_referrals as fr where fr.case_id = fsa.case_id) or newer.case_id = fsa.case_id) '
            .'and ((newer.file_group_id is null and fdu.file_group_id is null) '
            .'or newer.file_group_id = fdu.file_group_id) and newer.id > fdu.id) '
            .'left join faculty_third_party_requests as ftr on ftr.case_id = fsa.case_id and ftr.document_type_id = fad.document_type_id '
            .'where fsa.faculty_id = faculties.id and fsa.case_id = '.$this->currentCaseSql().' and fdu.reviewed_at is null '
            .'and (ftr.id is null or exists (select 1 from faculty_third_party_invitations as fti '
            .'join faculty_third_party_submissions as fts on fts.invitation_id = fti.id '
            .'where fti.request_id = ftr.id and fti.revoked_at is null and fti.reopened = 0 '
            .'and (fts.upload_id = fdu.id or exists (select 1 from faculty_third_party_submission_files as ftsf where ftsf.submission_id = fts.id and ftsf.upload_id = fdu.id)) '
            .'and fts.id = (select max(fts2.id) from faculty_third_party_submissions as fts2 where fts2.invitation_id = fti.id)))';
    }

    private function currentCaseSql(): string
    {
        return "(select case when fwr.status in ('active', 'paused', 'completed') then fdc.id else null end "
            .'from faculty_document_cases as fdc '
            ."join workflow_runs as fwr on fwr.workflow = 'faculty-documents' "
            ."and fwr.subject_type = 'faculty_document_cases' and fwr.subject_id = fdc.id "
            .'where fdc.faculty_id = faculties.id '
            .'order by fdc.id desc limit 1)';
    }

    private function notifyAssignments(array $assignmentIds, FacultyDocumentNotifications $notifications): void
    {
        if ($assignmentIds === []) {
            return;
        }

        $assignments = FacultySetAssignment::with(['faculty', 'documentCase.workflowRun'])
            ->whereIn('id', $assignmentIds)->get();
        foreach ($assignments->unique('case_id') as $assignment) {
            $runStatus = $assignment->documentCase?->workflowRun?->status;
            if (! in_array($runStatus, ['active', 'paused'], true)) {
                continue;
            }
            $faculty = $assignment->faculty;
            $caseId = $assignment->case_id;
            Workflows::signalSubject(FacultyDocumentCase::SUBJECT_TYPE, $caseId);
            if ($runStatus === 'paused') {
                continue;
            }
            $progress = DocumentProgress::for($faculty, $caseId);
            if ($progress['faculty_missing_count'] === 0) {
                $notifications->sendCompletedSetNotifications($faculty, $caseId);

                continue;
            }
            if ($faculty->upload_token_revoked_at !== null) {
                continue;
            }
            if (! $faculty->hasUsableUploadLink()) {
                $notifications->issueLink($faculty, now()->addDays(60));
                $faculty->refresh();
            }
            if ($notifications->send($faculty, false, false, null, $caseId)) {
                $notifications->markMissingRequirementsNotified($faculty, $caseId);
            }
            $notifications->sendCompletedSetNotifications($faculty, $caseId);
        }
    }

    private function assertGenericSets(array $setIds): void
    {
        if (FacultyDocumentSet::whereIn('id', $setIds)->whereHas('documentTypes', fn ($query) => $query->whereNotNull('onboarding_key'))->exists()) {
            throw ValidationException::withMessages(['set_ids' => 'Onboarding requirements cannot be modified here.']);
        }
    }

    private function assertGenericTypes(array $typeIds): void
    {
        if (FacultyDocumentType::whereIn('id', $typeIds)->whereNotNull('onboarding_key')->exists()) {
            throw ValidationException::withMessages(['document_type_ids' => 'Onboarding requirements cannot be modified here.']);
        }
    }

    private function activeOrNewCase(Faculty $faculty, ?User $user): array
    {
        $case = $faculty->documentCases()
            ->whereHas('workflowRun', fn (Builder $query) => $query->whereIn('status', ['active', 'paused']))
            ->latest('id')->first();
        if ($case !== null) {
            return [$case, false];
        }

        return [$faculty->documentCases()->create(['created_by' => $user?->id]), true];
    }

    private function thirdPartyRules(): array
    {
        return [
            'provider' => ['sometimes', Rule::in(['faculty', 'staff', 'third_party'])],
            'third_party_count' => ['nullable', 'integer', 'min:1', 'max:100'],
            'third_party_reminder_days' => ['nullable', 'integer', 'min:1', 'max:36500'],
            'third_party_method' => ['nullable', Rule::in(['upload', 'recommendation'])],
            'third_party_form_url' => ['nullable', 'url:http,https', 'max:2048'],
            'third_party_pdf' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'remove_third_party_pdf' => ['sometimes', 'boolean'],
        ];
    }

    private function thirdPartySettings(Request $request, array $data, ?FacultyDocumentType $type = null): array
    {
        $provider = $data['provider'] ?? ($type?->third_party ? 'third_party' : (($data['staff_provided'] ?? $type?->staff_provided) ? 'staff' : 'faculty'));
        $method = $data['third_party_method'] ?? $type?->third_party_method ?? 'upload';
        if ($method === 'recommendation' && $provider !== 'third_party') {
            throw ValidationException::withMessages([
                'provider' => 'The online recommendation form requires Third party as the provider.',
            ]);
        }
        $url = array_key_exists('third_party_form_url', $data) ? $data['third_party_form_url'] : $type?->third_party_form_url;
        $pdfPath = ! empty($data['remove_third_party_pdf']) ? null : $type?->third_party_pdf_path;
        if ($provider === 'third_party' && $url && ($pdfPath || $request->hasFile('third_party_pdf'))) {
            throw ValidationException::withMessages(['third_party_form_url' => 'Choose a PDF or a form URL, not both.']);
        }
        if ($request->hasFile('third_party_pdf')) {
            $pdfPath = $request->file('third_party_pdf')->store('faculty-third-party-forms', 'local');
            if ($pdfPath === false) {
                throw new RuntimeException('The third-party form could not be stored.');
            }
        }

        return [
            'third_party' => $provider === 'third_party',
            'staff_provided' => $provider === 'staff',
            'third_party_count' => $data['third_party_count'] ?? $type?->third_party_count ?? 1,
            'third_party_reminder_days' => $data['third_party_reminder_days'] ?? $type?->third_party_reminder_days ?? 1,
            'third_party_method' => $method,
            'third_party_form_url' => $url,
            'third_party_pdf_path' => $pdfPath,
        ];
    }
}
