<?php

namespace App\Http\Controllers;

use App\Faculty\DirectoryIntake;
use App\Models\FacultyDirectory;
use App\Models\FacultyDirectoryDetail;
use App\Models\FacultyDirectorySource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FacultyDirectoryController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'deleted'])],
            'program' => ['nullable', Rule::in(array_keys(FacultyDirectory::PROGRAMS))],
            'role' => ['nullable', Rule::in(array_keys(FacultyDirectory::ROLES))],
        ]);
        $query = FacultyDirectory::query();
        if (($filters['status'] ?? '') === 'deleted') {
            $query->onlyTrashed();
        } elseif (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['search']).'%';
            $query->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('personal_email', 'like', $term)
                ->orWhere('cgms_email', 'like', $term)->orWhere('phone', 'like', $term)
                ->orWhere('city', 'like', $term)->orWhere('state', 'like', $term)->orWhere('country', 'like', $term)
                ->orWhere('position', 'like', $term)->orWhere('source_name_and_role', 'like', $term)
                ->orWhereHas('details', fn ($d) => $d->where('name', 'like', $term)->orWhere('institution', 'like', $term)
                    ->orWhere('program', 'like', $term)->orWhere('affiliation', 'like', $term)->orWhere('activity', 'like', $term)));
        }
        if (! empty($filters['program'])) {
            $query->where('program_'.$filters['program'], true);
        }
        if (! empty($filters['role'])) {
            $query->where('role_'.$filters['role'], true);
        }

        return view('faculty-directory.index', [
            'people' => $query->orderBy('name')->paginate(30)->withQueryString(), 'filters' => $filters,
            'pending' => FacultyDirectorySource::where('state', 'pending')->count(),
        ]);
    }

    public function create()
    {
        return view('faculty-directory.edit', ['person' => new FacultyDirectory(['status' => 'active'])]);
    }

    public function store(Request $request, DirectoryIntake $intake)
    {
        $data = $this->personData($request);
        $person = DB::transaction(function () use ($data, $intake) {
            $intake->lock();
            $matches = $intake->matches($data['name'], $data['personal_email'] ?? null);
            if ($matches->isNotEmpty() && ! request()->boolean('confirm_duplicate')) {
                throw ValidationException::withMessages(['name' => 'A possible match already exists. Search the directory or confirm creating a separate entry.']);
            }

            return FacultyDirectory::create($data);
        });

        return redirect()->route('faculty-directory.edit', $person)->with('status', 'Faculty directory entry created.');
    }

    public function edit(FacultyDirectory $person)
    {
        $person->load('details', 'sources');
        $deletedDetails = $person->details()->onlyTrashed()->get();

        return view('faculty-directory.edit', compact('person', 'deletedDetails'));
    }

    public function update(Request $request, FacultyDirectory $person, DirectoryIntake $intake)
    {
        $data = $this->personData($request);
        $version = $request->validate(['version' => ['required', 'integer', 'min:1']])['version'];
        DB::transaction(function () use ($person, $data, $version, $intake) {
            $intake->lock();
            $person = FacultyDirectory::whereKey($person->id)->lockForUpdate()->firstOrFail();
            $this->assertVersion($person, $version);
            $person->fill($data);
            $person->version++;
            $person->save();
        });

        return redirect()->route('faculty-directory.edit', $person)->with('status', 'Faculty directory entry saved.');
    }

    public function destroy(Request $request, FacultyDirectory $person, DirectoryIntake $intake)
    {
        $version = $request->validate(['version' => ['required', 'integer', 'min:1']])['version'];
        DB::transaction(function () use ($person, $version, $intake) {
            $intake->lock();
            $person = FacultyDirectory::whereKey($person->id)->lockForUpdate()->firstOrFail();
            $this->assertVersion($person, $version);
            $person->version++;
            $person->save();
            $person->delete();
        });

        return redirect()->route('faculty-directory.index')->with('status', 'Entry deleted; it can be restored.');
    }

    public function restore(int $id, DirectoryIntake $intake)
    {
        $person = DB::transaction(function () use ($id, $intake) {
            $intake->lock();
            $person = FacultyDirectory::onlyTrashed()->whereKey($id)->lockForUpdate()->firstOrFail();
            $person->version++;
            $person->restore();

            return $person;
        });

        return redirect()->route('faculty-directory.edit', $person)->with('status', 'Entry restored.');
    }

    public function storeDetail(Request $request, FacultyDirectory $person)
    {
        $data = $this->detailData($request);
        $version = $request->validate(['version' => ['required', 'integer', 'min:1']])['version'];
        DB::transaction(function () use ($person, $version, $data) {
            $person = FacultyDirectory::whereKey($person->id)->lockForUpdate()->firstOrFail();
            $this->assertVersion($person, $version);
            $person->details()->create($data);
            $person->increment('version');
        });

        return redirect()->route('faculty-directory.edit', $person)->with('status', 'Detail added.');
    }

    public function updateDetail(Request $request, FacultyDirectory $person, FacultyDirectoryDetail $detail)
    {
        abort_unless($detail->directory_id === $person->id, 404);
        $data = $this->detailData($request);
        $version = $request->validate(['version' => ['required', 'integer', 'min:1']])['version'];
        DB::transaction(function () use ($person, $detail, $version, $data) {
            $person = FacultyDirectory::whereKey($person->id)->lockForUpdate()->firstOrFail();
            $this->assertVersion($person, $version);
            $detail->update($data);
            $person->increment('version');
        });

        return redirect()->route('faculty-directory.edit', $person)->with('status', 'Detail saved.');
    }

    public function destroyDetail(Request $request, FacultyDirectory $person, FacultyDirectoryDetail $detail)
    {
        abort_unless($detail->directory_id === $person->id, 404);
        $version = $request->validate(['version' => ['required', 'integer', 'min:1']])['version'];
        DB::transaction(function () use ($person, $detail, $version) {
            $person = FacultyDirectory::whereKey($person->id)->lockForUpdate()->firstOrFail();
            $this->assertVersion($person, $version);
            $detail->delete();
            $person->increment('version');
        });

        return redirect()->route('faculty-directory.edit', $person)->with('status', 'Detail deleted.');
    }

    public function restoreDetail(Request $request, FacultyDirectory $person, int $id)
    {
        $version = $request->validate(['version' => ['required', 'integer', 'min:1']])['version'];
        DB::transaction(function () use ($person, $version, $id) {
            $person = FacultyDirectory::whereKey($person->id)->lockForUpdate()->firstOrFail();
            $this->assertVersion($person, $version);
            $person->details()->onlyTrashed()->whereKey($id)->firstOrFail()->restore();
            $person->increment('version');
        });

        return redirect()->route('faculty-directory.edit', $person)->with('status', 'Detail restored.');
    }

    public function reviews()
    {
        return view('faculty-directory.reviews', ['sources' => FacultyDirectorySource::where('state', 'pending')->orderBy('id')->paginate(30)]);
    }

    public function review(FacultyDirectorySource $source, DirectoryIntake $intake)
    {
        abort_unless($source->payload !== null, 404);
        $person = $source->payload['person'];

        return view('faculty-directory.review', ['source' => $source,
            'matches' => $intake->matches($person['name'] ?? '', $person['personal_email'] ?? null),
            'mergedPerson' => $source->directory_id ? FacultyDirectory::withTrashed()->find($source->directory_id) : null,
            'people' => FacultyDirectory::orderBy('name')->get(['id', 'name', 'personal_email'])]);
    }

    public function resolve(Request $request, FacultyDirectorySource $source, DirectoryIntake $intake)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['create', 'merge', 'reviewed'])],
            'directory_id' => ['nullable', 'required_if:action,merge', 'integer', Rule::exists('faculty_directory', 'id')->whereNull('deleted_at')],
            'name' => ['nullable', 'string', 'max:255'], 'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);
        $person = $data['action'] === 'reviewed'
            ? $intake->markReviewed($source, $request->user())
            : $intake->resolve($source, $request->user(), $data['action'] === 'merge' ? (int) $data['directory_id'] : null,
                $data['name'] ?? null, $data['status'] ?? null);

        return redirect()->route('faculty-directory.edit', $person)->with('status', 'Review resolved. Check the directory entry for any conflicting values.');
    }

    private function personData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'personal_email' => ['nullable', 'string', 'max:255'], 'cgms_email' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:64'], 'other_contact' => ['nullable', 'string', 'max:4000'],
            'address' => ['nullable', 'string', 'max:255'], 'city' => ['nullable', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:255'], 'postal_code' => ['nullable', 'string', 'max:32'],
            'country' => ['nullable', 'string', 'max:255'], 'position' => ['nullable', 'string', 'max:255'],
            'has_degree' => ['nullable', 'boolean'], 'onboarding_level' => ['nullable', 'string', 'max:32'],
            'onboarding_pathway' => ['nullable', 'string', 'max:32'], 'onboarding_approved_at' => ['nullable', 'date'],
            'essay_philosophy' => ['nullable', 'string', 'max:10000'], 'essay_experience' => ['nullable', 'string', 'max:10000'],
            'essay_summary' => ['nullable', 'string', 'max:10000'], 'source_name_and_role' => ['nullable', 'string', 'max:10000'],
            'programs' => ['nullable', 'array'], 'programs.*' => [Rule::in(array_keys(FacultyDirectory::PROGRAMS))],
            'roles' => ['nullable', 'array'], 'roles.*' => [Rule::in(array_keys(FacultyDirectory::ROLES))],
        ]);
        foreach (array_keys(FacultyDirectory::PROGRAMS) as $key) {
            $data['program_'.$key] = in_array($key, $data['programs'] ?? [], true);
        }
        foreach (array_keys(FacultyDirectory::ROLES) as $key) {
            $data['role_'.$key] = in_array($key, $data['roles'] ?? [], true);
        }
        unset($data['programs'], $data['roles']);

        return $data;
    }

    private function detailData(Request $request): array
    {
        $partialDate = function (string $attribute, mixed $value, \Closure $fail) {
            if (! preg_match('/^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$/', (string) $value, $match)
                || (isset($match[2]) && ((int) $match[2] < 1 || (int) $match[2] > 12))
                || (isset($match[3]) && ! checkdate((int) $match[2], (int) $match[3], (int) $match[1]))) {
                $fail('Use a valid year, year-month, or full date.');
            }
        };
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(FacultyDirectoryDetail::KINDS))],
            'name' => ['nullable', 'string', 'max:10000'], 'institution' => ['nullable', 'string', 'max:10000'],
            'affiliation' => ['nullable', 'string', 'max:255'], 'program' => ['nullable', 'string', 'max:255'],
            'start_date' => ['nullable', $partialDate], 'end_date' => ['nullable', $partialDate],
            'source_date' => ['nullable', 'string', 'max:10000'], 'ongoing' => ['nullable', 'boolean'],
            'activity' => ['nullable', 'string', 'max:10000'], 'hours' => ['nullable', 'numeric', 'min:0', 'max:10000'],
        ]);
        if (! empty($data['start_date']) && ! empty($data['end_date'])) {
            $start = $data['start_date'].match (strlen($data['start_date'])) {
                4 => '-01-01', 7 => '-01', default => '',
            };
            $end = $data['end_date'].match (strlen($data['end_date'])) {
                4 => '-12-31', 7 => '-31', default => '',
            };
            if ($start > $end) {
                throw ValidationException::withMessages(['end_date' => 'The end date must not be before the start date.']);
            }
        }
        $data['ongoing'] = $request->boolean('ongoing');

        return $data;
    }

    private function assertVersion(FacultyDirectory $person, int $version): void
    {
        if ((int) $person->version !== $version) {
            throw ValidationException::withMessages(['version' => 'This entry changed in another session. Reload it before saving.']);
        }
    }
}
