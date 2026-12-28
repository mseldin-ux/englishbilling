@extends('layouts.app')
@section('content')
<p><a href="{{ route('faculty-directory.reviews') }}">Back to reviews</a></p>
<h2>Review {{ $source->source_label }}</h2>
<p>{{ $source->reason }}</p>
<section class="faculty-set">
    <h3>Incoming faculty information</h3>
    <dl>
        @foreach($source->payload['person'] as $field => $value)
            @if($value !== null && $value !== '' && $value !== false)
                <dt>{{ str_replace('_', ' ', ucfirst($field)) }}</dt><dd class="pre-line">{{ is_bool($value) ? 'Yes' : $value }}</dd>
            @endif
        @endforeach
    </dl>
    <h3>Incoming details</h3>
    @forelse($source->payload['details'] as $detail)
        <dl>@foreach($detail as $field => $value)
            @if($value !== null && $value !== '' && $value !== false)
                <dt>{{ str_replace('_', ' ', ucfirst($field)) }}</dt><dd class="pre-line">{{ is_bool($value) ? 'Yes' : $value }}</dd>
            @endif
        @endforeach</dl>
    @empty
        <p>No additional details.</p>
    @endforelse
</section>
@if($source->state === 'pending' && $source->directory_id !== null)
<section class="faculty-set">
    <h3>Already added to the directory</h3>
    <p>This source has already been added or merged. Review the issue above and correct the directory entry if needed.</p>
    @if($mergedPerson && ! $mergedPerson->trashed())
        <p><a href="{{ route('faculty-directory.edit', $mergedPerson) }}">Open {{ $mergedPerson->name }}</a></p>
        <form method="post" action="{{ route('faculty-directory.resolve', $source) }}">
            @csrf
            <button name="action" value="reviewed">Mark issue reviewed</button>
        </form>
    @else
        <p>The directory entry was deleted. Restore it before completing this review.</p>
    @endif
</section>
@else
<section class="faculty-set">
    <h3>Possible existing entries</h3>
    @forelse($matches as $match)
        <p>{{ $match->name }} — {{ $match->personal_email }} — {{ $match->status }}
            @if($match->trashed()) (deleted; restore before merging)
            @else <a href="{{ route('faculty-directory.edit', $match) }}" target="_blank" rel="noopener">View entry</a> @endif
        </p>
    @empty
        <p>No possible matches found. Search the directory if needed before deciding.</p>
    @endforelse
    @if($source->state === 'pending')
        <p>Merging adds details and fills empty fields; it does not overwrite existing values. The original source is retained for review.</p>
        <form method="post" action="{{ route('faculty-directory.resolve', $source) }}">
            @csrf
            <label>Name for a new entry <input name="name" value="{{ old('name', $source->payload['person']['name'] ?? '') }}" maxlength="255"></label>
            <label>Incoming status <select name="status"><option value="">Not specified</option>
                @foreach(['active' => 'Active', 'inactive' => 'Inactive'] as $value => $label)<option value="{{ $value }}" @selected(old('status', $source->payload['person']['status'] ?? '') === $value)>{{ $label }}</option>@endforeach
            </select></label>
            <label>Existing entry to merge into <select name="directory_id"><option value="">Choose an existing entry</option>
                @foreach($people as $person)<option value="{{ $person->id }}">{{ $person->name }} — {{ $person->personal_email }}</option>@endforeach
            </select></label>
            <button name="action" value="merge">Merge into selected entry</button>
            <button name="action" value="create">Create separate entry</button>
        </form>
    @else
        <p>This review was resolved.</p>
    @endif
</section>
@endif
@endsection
