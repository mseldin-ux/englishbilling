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
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

class UtilitiesController extends Controller
{
    public function index()
    {
        $mailer = config('mail.default');
        $host = config("mail.mailers.{$mailer}.host");
        $port = config("mail.mailers.{$mailer}.port");
        $scheme = config("mail.mailers.{$mailer}.scheme");

        return view('utilities.index', [
            'mailer' => $mailer,
            'transport' => config("mail.mailers.{$mailer}.transport"),
            'smtp' => config("mail.mailers.{$mailer}.transport") === 'smtp' ? [
                'url_configured' => (bool) config("mail.mailers.{$mailer}.url"),
                'host' => is_string($host) && preg_match('/\A[a-z0-9._:\-\[\]]+\z/i', $host) ? $host : 'invalid or unset',
                'port' => filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) ?: 'invalid or unset',
                'scheme' => $scheme === null || $scheme === '' ? 'automatic' : (in_array($scheme, ['smtp', 'smtps'], true) ? $scheme : 'invalid or unsupported'),
            ] : null,
            'configCached' => app()->configurationIsCached(),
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
        } catch (TransportExceptionInterface|InvalidArgumentException $exception) {
            $reference = (string) Str::uuid();
            Log::error('Mail connection test failed.', ['reference' => $reference, 'user_id' => $request->user()->id, 'exception' => $exception]);

            return back()->withInput()->withErrors([
                'mail' => 'The mail connection test failed. '.$this->mailFailureHint($exception)
                    ." Reference: {$reference}. Search the application log for this reference; restrict access to the log because it may contain sensitive details.",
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

    private function mailFailureHint(Throwable $exception): string
    {
        $message = strtolower($exception->getMessage());
        $code = $exception->getCode();
        if (! is_int($code) || $code < 400 || $code > 599) {
            $code = preg_match('/\bgot code ["\']?([45]\d{2})\b/i', $message, $matches) ? (int) $matches[1] : null;
        }

        $hint = match (true) {
            $exception instanceof InvalidArgumentException => 'The mail configuration or transport is invalid. Check the configured mailer and server configuration.',
            str_contains($message, 'failed to authenticate') || $code === 535 || $code === 534 => 'SMTP authentication was rejected. Check the SMTP username, key permissions, and whether the running application has the current configuration.',
            str_contains($message, 'getaddrinfo') || str_contains($message, 'name or service not known') || str_contains($message, 'php_network_getaddresses') => 'The mail server hostname could not be resolved. Check the SMTP host and server DNS.',
            str_contains($message, 'timed out') || str_contains($message, 'timeout') => 'The mail connection timed out. Check outbound network access, firewall rules, SMTP host, and port.',
            str_contains($message, 'connection refused') => 'The connection was refused. Check the SMTP host, port, and outbound network rules.',
            str_contains($message, 'certificate') || str_contains($message, 'starttls') || str_contains($message, 'ssl operation failed') || str_contains($message, 'tls required') => 'The TLS connection failed. Check the SMTP port, encryption scheme, and server certificate trust.',
            $code !== null => 'The mail server rejected the request. Check the provider response in the application log and verify sender authorization.',
            default => 'The cause could not be classified safely. Check the provider response in the application log.',
        };

        return $hint.($code !== null ? " SMTP response code: {$code}." : '');
    }
}
