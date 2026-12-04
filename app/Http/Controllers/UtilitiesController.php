<?php

namespace App\Http\Controllers;

use App\Billing\DeleteLearner;
use App\Billing\RecordVersion;
use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class UtilitiesController extends Controller
{
    public function index()
    {
        $mailer = config('mail.default');

        return view('utilities.index', [
            'mailer' => $mailer,
            'transport' => config("mail.mailers.{$mailer}.transport"),
            'pendingCleanup' => DB::table('workflow_file_cleanup')->count(),
        ]);
    }

    public function findLearner(Request $request)
    {
        $data = $request->validate(['student_id' => ['required', 'integer', 'min:1']]);
        $student = Student::findOrFail($data['student_id']);

        return response()->view('utilities.delete-learner', [
            'student' => $student, 'version' => RecordVersion::of($student),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function deleteLearner(Request $request)
    {
        $data = $request->validate([
            'student_id' => ['required', 'integer', 'min:1', 'exists:students,id'],
            'confirm_id' => ['required', 'same:student_id'],
            'confirm' => ['accepted'],
            'version' => ['required', 'string'],
        ]);
        $complete = DeleteLearner::delete((int) $data['student_id'], $data['version']);
        Log::notice('Administrator deleted learner.', ['student_id' => (int) $data['student_id'], 'user_id' => $request->user()->id,
            'file_cleanup_complete' => $complete]);
        if (! $complete) {
            return redirect()->route('utilities.index')->withErrors(['cleanup' => 'The learner records were deleted, but some workflow files could not be removed. Retry file cleanup below.']);
        }

        return redirect()->route('utilities.index')->with('status', 'Learner '.$data['student_id'].' and associated records were deleted.');
    }

    public function cleanupLearnerFiles()
    {
        if (! DeleteLearner::cleanup()) {
            return redirect()->route('utilities.index')->withErrors(['cleanup' => 'Some workflow files could not be removed. Check storage permissions and retry.']);
        }

        return redirect()->route('utilities.index')->with('status', 'Pending workflow file cleanup completed.');
    }

    public function testMail(Request $request)
    {
        $data = $request->validate([
            'sender' => ['required', 'string', 'email:rfc', 'max:254', 'not_regex:/[\r\n]/'],
            'recipient' => ['required', 'string', 'email:rfc', 'max:254', 'not_regex:/[\r\n]/'],
            'subject' => ['required', 'string', 'max:255', 'not_regex:/[\r\n]/'],
            'body' => ['required', 'string', 'max:20000'],
        ]);

        try {
            $sent = Mail::raw($data['body'], function (Message $message) use ($data) {
                $message->from($data['sender'])->to($data['recipient'])->subject($data['subject']);
            });
        } catch (TransportExceptionInterface $exception) {
            report($exception);

            return back()->withInput()->withErrors([
                'mail' => 'The mail connection test failed. Check the server mail configuration, sender authorization, and application log for details.',
            ]);
        }

        if ($sent === null) {
            Log::warning('Mail connection test was cancelled before sending.', ['user_id' => $request->user()->id]);

            return back()->withInput()->withErrors(['mail' => 'The message was not sent. A mail event listener may have cancelled it.']);
        }

        $mailer = config('mail.default');
        $transport = config("mail.mailers.{$mailer}.transport");
        $status = match ($transport) {
            'log' => 'Test message written to the configured mail log. No email was delivered because the mail transport is log.',
            'array' => 'Test message captured in memory only. No email was delivered because the mail transport is array.',
            default => 'The configured mailer accepted the test message. This does not confirm inbox delivery; check the recipient inbox and provider delivery logs. A failover mailer may have used a fallback transport.',
        };

        return redirect()->route('utilities.index')->withInput()->with('status', $status);
    }
}
