@extends('layouts.app')
@section('content')
<div class="form-page">
    <h2>Permanently delete Adult Learner</h2>
    <p><strong>Record {{ $student->id }}: {{ $student->displayName() ?: 'Unnamed learner' }}</strong></p>
    <p>This permanently deletes this learner and associated invoices, transactions, payment plans, enrollments, forms, grades, workflows, histories and uploaded workflow files. This cannot be undone. Backups and previously sent emails are not changed.</p>
    <p>Any transaction belonging to a different learner will be kept and unlinked from this learner's invoices.</p>
    <form method="post" action="{{ route('utilities.learner.delete') }}">
        @csrf @method('DELETE')
        <input type="hidden" name="student_id" value="{{ $student->id }}">
        <input type="hidden" name="version" value="{{ $version }}">
        <label>Type the learner record ID {{ $student->id }} to confirm
            <input name="confirm_id" inputmode="numeric" required>
        </label>
        <label><input type="checkbox" name="confirm" value="1" required> I understand that this deletion is permanent.</label>
        <button>Delete learner permanently</button>
        <a href="{{ route('utilities.index') }}">Cancel</a>
    </form>
</div>
@endsection
