@extends('layouts.app')
@section('content')
<div class="form-page">
    <h2>Utilities</h2>
    <h3>Delete an Adult Learner</h3>
    <p>Permanent maintenance action: removes the learner and associated billing, enrollment, form, grade and workflow records. Backups and emails already sent are not changed.</p>
    <form method="get" action="{{ route('utilities.learner.find') }}">
        <label>Learner record primary key ID <input type="number" name="student_id" min="1" required></label>
        <button>Find learner to delete</button>
    </form>
    @if($pendingCleanup)
        <p role="alert">{{ $pendingCleanup }} workflow file cleanup task(s) remain. Check private storage permissions and retry.</p>
        <form method="post" action="{{ route('utilities.learner.cleanup') }}">@csrf <button>Retry file cleanup</button></form>
    @endif
    <h3>Enrollment settings</h3>
    <p><a href="{{ route('programs.index') }}">Manage programs and stage sequences</a></p>
    <h3>Document templates</h3>
    <p><a href="{{ route('document-templates.index') }}">Edit invoice and statement layouts</a></p>
    <h3>Test mail connection</h3>
    <p>Configured mailer: <strong>{{ $mailer }}</strong> (transport: {{ $transport }}).</p>
    <p>Configuration cache: {{ $configCached ? 'enabled' : 'not enabled' }}. Changes to .env require refreshing the cache when enabled.</p>
    @if($smtp)
        @if($smtp['url_configured'])
            <p>A mail URL is configured; it can override the individual SMTP settings. Its contents are hidden to protect credentials.</p>
        @else
            <p>SMTP host: {{ $smtp['host'] }}; port: {{ $smtp['port'] }}; scheme: {{ $smtp['scheme'] ?: 'automatic' }}.</p>
        @endif
    @endif
    <p>This sends a plain-text message immediately using the application's current mail configuration.
        It does not change the default sender or any workflow settings. The sender must be authorized by your email provider.</p>
    @if(in_array($transport, ['log', 'array'], true))
        <p><strong>This transport does not deliver email.</strong> To test a real mail connection, configure a delivery transport such as SMTP on the server and rebuild the configuration cache.</p>
    @endif
    <form method="post" action="{{ route('utilities.mail') }}">
        @csrf
        <label>Sender
            <input type="email" name="sender" value="{{ old('sender', config('mail.from.address')) }}" maxlength="254" required>
        </label>
        <label>Recipient
            <input type="email" name="recipient" value="{{ old('recipient', auth()->user()->email) }}" maxlength="254" required>
        </label>
        <label>Subject
            <input type="text" name="subject" value="{{ old('subject', 'CGMS billing mail connection test') }}" maxlength="255" required>
        </label>
        <label>Mail body
            <textarea name="body" rows="8" maxlength="20000" required>{{ old('body', 'This is a test message from the CGMS billing system.') }}</textarea>
        </label>
        <button type="submit">Send Test Email</button>
    </form>
</div>
@endsection
