<?php

namespace App\Http\Controllers;

use App\Billing\BillingRules;
use App\Billing\EditLocks;
use App\Billing\EnrollmentAttribution;
use App\Billing\Enrollments;
use App\Billing\Ledger;
use App\Billing\RecordsFields;
use App\Billing\RecordVersion;
use App\Billing\ReportCsv;
use App\Billing\StudentEdits;
use App\Billing\StudentFields;
use App\Billing\StudentHistory;
use App\Billing\StudentSearch;
use App\Models\Program;
use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class StudentController extends Controller
{
    public function index(Request $request)
    {
        if ($request->boolean('reset')) {
            $request->session()->forget('billing_search');
        } elseif ($request->hasAny(array_diff(array_keys(StudentSearch::rules()), ['page']))) {
            $filters = $request->validate(StudentSearch::rules());
            unset($filters['page']);
            if (! empty($filters['invoice_search'])) {
                $filters = array_intersect_key($filters, array_flip(['invoice_search', 'invoice_number',
                    'invoice_sent_from', 'invoice_sent_to', 'invoice_due_from', 'invoice_due_to',
                    'invoice_amount_min', 'invoice_amount_max']));
            } elseif (! empty($filters['transaction_search'])) {
                $filters = array_intersect_key($filters, array_flip(['transaction_search', 'transaction_number',
                    'transaction_invoice', 'transaction_search_type', 'transaction_date_from', 'transaction_date_to',
                    'transaction_processed_from', 'transaction_processed_to', 'transaction_amount_min', 'transaction_amount_max']));
            }
            $request->session()->put('billing_search', $filters);
        }
        $filters = $request->session()->get('billing_search', []);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $students = StudentSearch::query($filters)->orderBy('id')->paginate(40);
        $editingLocks = DB::table('student_edit_locks as l')->join('staff_sessions as s', 's.id', '=', 'l.session_id')
            ->join('users as u', 'u.id', '=', 's.user_id')->whereIn('l.student_id', $students->modelKeys())
            ->where('s.revoked', false)->where('s.last_activity', '>', now()->timestamp - EditLocks::minutes() * 60)
            ->select('l.student_id', 'u.name', 'u.username')->get()->keyBy('student_id');

        return view('students.index', compact('students', 'filters', 'editingLocks'));
    }

    public function create()
    {
        return view('students.form', ['student' => (new Student)->forceFill(['hasenrolled' => true, 'pronouns' => 'she/her']), 'groups' => StudentFields::GROUPS,
            'accessStatuses' => DB::table('student_access_statuses')->orderBy('id')->get(),
            'programs' => Program::orderBy('id')->get()]);
    }

    public function export(Request $request)
    {
        $filters = $request->hasAny(array_diff(array_keys(StudentSearch::rules()), ['page']))
            ? $request->validate(StudentSearch::rules())
            : $request->session()->get('billing_search', []);
        $fields = array_merge(...[...array_values(StudentFields::GROUPS), StudentFields::ACCESS_FIELDS]);
        $query = StudentSearch::query($filters)->orderBy('id');

        return ReportCsv::download('billing-students.tsv', function (callable $write) use ($query, $fields) {
            $write(['User ID', 'Status', 'Balance', ...array_column($fields, 0)]);
            foreach ($query->cursor() as $student) {
                $write([$student->id, $student->status(), $student->balance, ...array_values(RecordsFields::values($student, $fields))]);
            }
        }, "\t");
    }

    public function store(Request $request)
    {
        $data = StudentFields::copySponsorToPracticum($request->validate([
            ...StudentFields::rules(), 'sponsor_same_as_practicum' => ['sometimes', 'boolean'],
        ]));
        if (! array_key_exists('pronouns', $data)) {
            $data['pronouns'] = 'she/her';
        }
        $data['hasenrolled'] ??= true;
        if (! $data['hasenrolled'] && ! empty($data['graduated'])) {
            throw ValidationException::withMessages(['graduated' => 'A learner must be enrolled before being marked graduated.']);
        }
        $student = DB::transaction(function () use ($data) {
            $student = new Student;
            $student->forceFill($data);
            $student->balance = '0.00';
            $student->save();
            Enrollments::initialize($student);
            StudentHistory::record($student->fresh());

            return $student;
        });

        return redirect()->route('students.show', $student)->with('status', 'Learner created.');
    }

    public function show(Request $request, Student $student)
    {
        $editLock = EditLocks::claim($request, $student);
        $filters = $request->session()->get('billing_search', []);
        $query = StudentSearch::query($filters);
        $previous = (clone $query)->where('id', '<', $student->id)->orderByDesc('id')->value('id')
            ?? (clone $query)->orderByDesc('id')->value('id');
        $next = (clone $query)->where('id', '>', $student->id)->orderBy('id')->value('id')
            ?? (clone $query)->orderBy('id')->value('id');
        $position = (clone $query)->where('id', '<', $student->id)->count();
        $transactions = $student->transactions()->orderBy('transactiondate')->orderBy('id')->get();
        $allocations = config('billing.concurrent_stages')
            ? DB::table('transaction_stage_allocations')->whereIn('transaction_id', $transactions->modelKeys())
                ->get()->groupBy('transaction_id') : collect();
        $summary = Ledger::summary($transactions);
        $plannedQuery = $student->anticipatedPayments()->whereDate('paymentduedate', '>=', today());
        $invoicesQuery = $student->invoices();
        $concurrentStages = config('billing.concurrent_stages') && $student->currentEnrollment?->mode === 'staged';
        if ($concurrentStages) {
            $plannedQuery->where('enrollment_id', $student->current_enrollment_id);
            $invoicesQuery->where('enrollment_id', $student->current_enrollment_id);
        } elseif ($student->current_enrollment_id) {
            foreach (EnrollmentAttribution::current($student) as $field => $value) {
                $plannedQuery->where($field, $value);
                $invoicesQuery->where($field, $value);
            }
        }
        $payments = $concurrentStages
            ? $plannedQuery->orderBy('paymentduedate')->orderBy('id')->get()->unique('stage_enrollment_id')
            : collect(array_filter([$plannedQuery->orderBy('paymentduedate')->first()]));
        $plannedItems = $payments->map(function ($planned) use ($concurrentStages, $invoicesQuery) {
            $matching = clone $invoicesQuery;
            if ($concurrentStages) {
                $matching->where(function ($query) use ($planned) {
                    $query->where(function ($single) use ($planned) {
                        $single->where('stage_enrollment_id', $planned->stage_enrollment_id)
                            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('invoice_stage_allocations as allocation')
                                ->whereColumn('allocation.invoice_id', 'invoices.id'));
                    })->orWhereExists(fn ($q) => $q->selectRaw('1')->from('invoice_stage_allocations as allocation')
                        ->whereColumn('allocation.invoice_id', 'invoices.id')
                        ->where('allocation.stage_enrollment_id', $planned->stage_enrollment_id));
                });
            }

            return ['payment' => $planned, 'invoiceExists' => $matching->whereDate('nextdate', $planned->paymentduedate)->exists()];
        });

        return view('students.show', ['student' => $student, 'groups' => StudentFields::GROUPS,
            'accessStatuses' => DB::table('student_access_statuses')->orderBy('id')->get(),
            'programs' => Program::orderBy('id')->get(), 'previous' => $previous, 'next' => $next,
            'listPage' => intdiv($position, 40) + 1, 'transactions' => $transactions,
            'summary' => $summary, 'types' => BillingRules::TYPES, 'allocations' => $allocations,
            'plannedItems' => $plannedItems, 'editLock' => $editLock, 'history' => StudentHistory::for($student)]);
    }

    public function update(Request $request, Student $student)
    {
        $data = $request->validate(['version' => ['required', 'string'], ...StudentFields::rules()]);
        $version = $data['version'];
        unset($data['version']);
        $updated = StudentEdits::update($student, $data, $version, validateDetail: true);

        return $request->expectsJson()
            ? response()->json(['message' => 'All changes saved.', 'version' => RecordVersion::of($updated),
                'enrollmentHtml' => view('students.enrollments', ['student' => $updated->fresh(),
                    'programs' => Program::orderBy('id')->get(),
                    'editLock' => ['token' => (string) $request->header('X-Student-Lock', $request->input('_edit_lock', ''))]])->render(),
                'historyHtml' => view('students.history', ['student' => $updated, 'history' => StudentHistory::for($updated),
                    'accessStatuses' => DB::table('student_access_statuses')->orderBy('id')->get(),
                    'editLock' => ['token' => (string) $request->header('X-Student-Lock', $request->input('_edit_lock', ''))]])->render()])
            : back()->with('status', 'All changes saved.');
    }

    public function archive(Request $request, Student $student)
    {
        $data = $request->validate(['archived' => ['required', 'boolean'], 'version' => ['required', 'string']]);
        DB::transaction(function () use ($student, $data) {
            $locked = Student::whereKey($student->id)->lockForUpdate()->firstOrFail();
            RecordVersion::check($locked, $data['version']);
            $locked->archived = $data['archived'];
            $locked->save();
        });

        return back()->with('status', $data['archived'] ? 'Learner archived.' : 'Learner unarchived.');
    }

    public function recalculate(Request $request)
    {
        $request->validate(['confirm' => ['accepted']]);
        $count = 0;
        DB::transaction(function () use (&$count) {
            Student::orderBy('id')->chunkById(250, function ($students) use (&$count) {
                foreach ($students as $student) {
                    $locked = Student::whereKey($student->id)->lockForUpdate()->firstOrFail();
                    DB::table('student_edit_locks')->where('student_id', $student->id)->lockForUpdate()->first();
                    if ($lock = EditLocks::current($student->id)) {
                        throw new HttpException(423, "Balance recalculation is blocked: learner {$student->id} is being edited by {$lock->name} ({$lock->username}). Release editing locks first.");
                    }
                    Ledger::recalculate($locked);
                    $count++;
                }
            });
        });

        return back()->with('status', "Recalculated balances for {$count} learners.");
    }
}
