@extends('layouts.app')
@section('content')
<div class="form-page">
    <h2>Faculty Document Request</h2>
    <p class="hint">Creates a faculty record, assigns a document set, and emails a secure link. The selected set must include the online recommendation type if you want the faculty member to invite recommenders from that page.</p>
    @if($sets->isNotEmpty())
        <form method="post" action="{{ route('faculty.forms.store') }}">
            @csrf
            <label>First name <input name="first_name" value="{{ old('first_name') }}" required maxlength="100"></label>
            @error('first_name')<p class="workflow-failed">{{ $message }}</p>@enderror
            <label>Last name <input name="last_name" value="{{ old('last_name') }}" required maxlength="100"></label>
            @error('last_name')<p class="workflow-failed">{{ $message }}</p>@enderror
            <label>Email <input type="email" name="email" value="{{ old('email') }}" required maxlength="255"></label>
            @error('email')<p class="workflow-failed">{{ $message }}</p>@enderror
            <label>Document set
                <select name="set_id" required>
                    <option value="">Select a document set</option>
                    @foreach($sets as $set)
                        <option value="{{ $set->id }}" @selected((string)old('set_id') === (string)$set->id)>
                            {{ $set->name }} ({{ $set->documentTypes->count() }} documents@if($set->documentTypes->contains(fn ($type) => $type->third_party && $type->third_party_method === 'recommendation')), including online recommendation form@endif)
                        </option>
                    @endforeach
                </select>
            </label>
            @error('set_id')<p class="workflow-failed">{{ $message }}</p>@enderror
            <label>Due date
                <input type="date" name="due_date" value="{{ old('due_date', today()->addDays(30)->toDateString()) }}"
                    min="{{ today()->toDateString() }}" required>
            </label>
            @error('due_date')<p class="workflow-failed">{{ $message }}</p>@enderror
            <button>Create faculty and send request</button>
        </form>
    @else
        <p>No active document sets are available. <a href="{{ route('faculty.sets') }}">Create a document set</a> first.</p>
    @endif
</div>
@endsection
