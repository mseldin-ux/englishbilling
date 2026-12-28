@extends('layouts.app')
@section('content')
<h2>Faculty verification and referral</h2>
<p>Complete this referral after interviewing and verifying the candidate. Records will set up the requirements before the candidate is invited.</p>
<form method="post" action="{{ route('faculty-referrals.store') }}" enctype="multipart/form-data">
    @csrf
    <label>Your name <input name="director_name" value="{{ old('director_name', $user->name) }}" maxlength="255" required></label>
    <label>Your title <input name="director_title" value="{{ old('director_title') }}" maxlength="255" required></label>
    <label>Position recommended for <input name="position" value="{{ old('position') }}" maxlength="255" required></label>
    <label>Candidate first name <input name="first_name" value="{{ old('first_name') }}" maxlength="100" required></label>
    <label>Candidate last name <input name="last_name" value="{{ old('last_name') }}" maxlength="100" required></label>
    <label>Candidate email <input name="email" type="email" value="{{ old('email') }}" maxlength="255" required></label>
    <label>Candidate phone <input name="phone" type="tel" value="{{ old('phone') }}" maxlength="32" required></label>
    <label>Other contact information <textarea name="other_contact" maxlength="4000">{{ old('other_contact') }}</textarea></label>
    <label>Does the candidate have a college degree?
        <select name="has_degree" required>
            <option value="">Select</option>
            <option value="1" @selected(old('has_degree') === '1')>Yes</option>
            <option value="0" @selected(old('has_degree') === '0')>No</option>
        </select>
    </label>
    <label>Résumé, if available <input type="file" name="resume" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx"></label>
    <label>Other available documents (up to 20 files, 20 MB each)
        <input type="file" name="documents[]" multiple accept=".pdf,.jpg,.jpeg,.png,.doc,.docx">
    </label>
    <button>Submit referral</button>
</form>
@endsection
