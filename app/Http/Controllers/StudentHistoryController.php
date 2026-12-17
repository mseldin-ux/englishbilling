<?php

namespace App\Http\Controllers;

use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class StudentHistoryController extends Controller
{
    public function update(Request $request, Student $student, int $event)
    {
        $data = $request->validate([
            'status_code' => ['nullable', 'integer', 'exists:student_access_statuses,id'],
            'event_date' => ['nullable', 'date_format:Y-m-d'],
            'revision' => ['required', 'integer', 'min:0'],
        ]);
        $history = DB::table('student_status_history')->where('student_id', $student->id)->where('id', $event);
        abort_unless((clone $history)->exists(), 404);
        if (! $history->where('revision', $data['revision'])->update([
            'status_code' => $data['status_code'] ?? null, 'event_date' => $data['event_date'] ?? null,
            'revision' => DB::raw('revision + 1'),
        ])) {
            throw ValidationException::withMessages(['history' => 'This status event changed. Reload before editing it.']);
        }
        Log::notice('Status history event corrected.', ['student_id' => $student->id, 'event_id' => $event, 'user_id' => $request->user()->id]);

        return back()->with('status', 'Status history updated. The current status was not changed.');
    }

    public function destroy(Request $request, Student $student, int $event)
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:0']]);
        $history = DB::table('student_status_history')->where('student_id', $student->id)->where('id', $event);
        abort_unless((clone $history)->exists(), 404);
        if (! $history->where('revision', $data['revision'])->delete()) {
            throw ValidationException::withMessages(['history' => 'This status event changed. Reload before deleting it.']);
        }
        Log::notice('Status history event deleted.', ['student_id' => $student->id, 'event_id' => $event, 'user_id' => $request->user()->id]);

        return back()->with('status', 'Status history event deleted. The current status was not changed.');
    }
}
