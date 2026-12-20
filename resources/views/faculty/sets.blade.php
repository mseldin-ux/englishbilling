@extends('layouts.app')

@section('content')
<p><a href="{{ route('faculty.index') }}">Back to faculty</a></p>
<h2>Faculty Document Sets and Types</h2>

<details>
    <summary>Create document type or set</summary>
    <div>
        <h3>Create document type</h3>
        <form method="post" action="{{ route('faculty.document-types.store') }}">
            @csrf
            <label>Name <input name="name" value="{{ old('name') }}" required maxlength="128"></label>
            <label>Instructions <textarea name="instructions" maxlength="4000">{{ old('instructions') }}</textarea></label>
            <label><input type="checkbox" name="staff_provided" value="1"> Records staff provides this document (default: faculty)</label>
            <button>Create document type</button>
        </form>

        <h3>Create document set</h3>
        <form method="post" action="{{ route('faculty.sets.store') }}">
            @csrf
            <label>Name <input name="name" value="{{ old('name') }}" required maxlength="128"></label>
            <label>Description <textarea name="description" maxlength="4000">{{ old('description') }}</textarea></label>
            <label>Completion/status notification email <input type="email" name="notify" value="{{ old('notify') }}" maxlength="255"></label>
            <label>Incomplete status frequency (days; blank disables)
                <input type="number" name="status_frequency" min="1" max="36500" value="{{ old('status_frequency') }}">
            </label>
            <label>Faculty reminder frequency (days)
                <input type="number" name="reminder_frequency" min="1" max="36500" value="{{ old('reminder_frequency', 1) }}" required>
            </label>
            <label>Required document types
                <select name="document_type_ids[]" multiple size="4" required>
                    @foreach($documentTypes->whereNull('archived_at') as $type)
                        <option value="{{ $type->id }}">{{ $type->name }}@if($type->staff_provided) (Records provides)@endif</option>
                    @endforeach
                </select>
            </label>
            <button>Create document set</button>
        </form>
    </div>
</details>

<h3>Document sets</h3>
<div class="table-responsive">
    <table>
        <thead>
            <tr>
                <th>Set</th>
                <th>Description</th>
                <th>Required types</th>
                <th>Notify email</th>
                <th>Status days</th>
                <th>Reminder days</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
        @forelse($sets->whereNull('archived_at') as $set)
            @php($formId = 'set-form-'.$set->id)
            <tr>
                <td>
                    <form id="{{ $formId }}" method="post" action="{{ route('faculty.sets.update', $set) }}">
                        @csrf
                        @method('put')
                    </form>
                    <input form="{{ $formId }}" name="name" value="{{ $set->name }}" required maxlength="128" aria-label="Set name">
                    <small>{{ $set->assignments_count }} assigned</small>
                </td>
                <td><textarea form="{{ $formId }}" name="description" maxlength="4000" aria-label="Set description">{{ $set->description }}</textarea></td>
                <td>
                    <select form="{{ $formId }}" name="document_type_ids[]" multiple size="4" required aria-label="Required document types">
                        @foreach($documentTypes as $type)
                            @if($type->archived_at === null)
                                <option value="{{ $type->id }}" @selected($set->documentTypes->contains('id', $type->id))>
                                    {{ $type->name }}@if($type->staff_provided) (Records provides)@endif
                                </option>
                            @elseif($set->documentTypes->contains('id', $type->id))
                                <option selected disabled>{{ $type->name }} (archived; retained)</option>
                            @endif
                        @endforeach
                    </select>
                    @foreach($set->documentTypes->whereNotNull('archived_at') as $archivedType)
                        <input form="{{ $formId }}" type="hidden" name="document_type_ids[]" value="{{ $archivedType->id }}">
                    @endforeach
                </td>
                <td><input form="{{ $formId }}" type="email" name="notify" value="{{ $set->notify }}" maxlength="255" aria-label="Completion and status notification email"></td>
                <td><input form="{{ $formId }}" type="number" name="status_frequency" min="1" max="36500" value="{{ $set->status_frequency }}" aria-label="Incomplete status frequency in days"></td>
                <td><input form="{{ $formId }}" type="number" name="reminder_frequency" min="1" max="36500" value="{{ $set->reminder_frequency ?? 1 }}" required aria-label="Faculty reminder frequency in days"></td>
                <td>
                    <button form="{{ $formId }}">Save set</button>
                    <form method="post" action="{{ route('faculty.sets.archive', $set) }}" onsubmit="return confirm('Archive this set? Existing assignments and uploads will be retained.');">
                        @csrf
                        @method('delete')
                        <button type="submit">Archive</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="7">No active document sets.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<h3>Document types</h3>
<div class="table-responsive">
    <table>
        <thead>
            <tr><th>Document type</th><th>Instructions</th><th>Provider</th><th>Included in sets</th><th>Actions</th></tr>
        </thead>
        <tbody>
        @forelse($documentTypes->whereNull('archived_at') as $type)
            @php($formId = 'type-form-'.$type->id)
            <tr>
                <td>
                    <form id="{{ $formId }}" method="post" action="{{ route('faculty.document-types.update', $type) }}">
                        @csrf
                        @method('put')
                        <input type="hidden" name="staff_provided" value="0">
                    </form>
                    <input form="{{ $formId }}" name="name" value="{{ $type->name }}" required maxlength="128" aria-label="Document type name">
                    <small>{{ $type->requirements_count }} requirements / {{ $type->uploads_count }} uploads</small>
                </td>
                <td><textarea form="{{ $formId }}" name="instructions" maxlength="4000" aria-label="Faculty instructions">{{ $type->instructions }}</textarea></td>
                <td>
                    <label><input form="{{ $formId }}" type="checkbox" name="staff_provided" value="1" @checked($type->staff_provided)> Records upload</label>
                    <small>Unchecked: faculty</small>
                </td>
                <td>
                    <select form="{{ $formId }}" name="set_ids[]" multiple size="4" aria-label="Sets containing this type">
                        @foreach($sets as $set)
                            @if($set->archived_at === null)
                                <option value="{{ $set->id }}" @selected($type->sets->contains('id', $set->id))>{{ $set->name }}</option>
                            @elseif($type->sets->contains('id', $set->id))
                                <option selected disabled>{{ $set->name }} (archived; retained)</option>
                            @endif
                        @endforeach
                    </select>
                    @foreach($type->sets->whereNotNull('archived_at') as $archivedSet)
                        <input form="{{ $formId }}" type="hidden" name="set_ids[]" value="{{ $archivedSet->id }}">
                    @endforeach
                </td>
                <td>
                    <button form="{{ $formId }}">Save document type</button>
                    <form method="post" action="{{ route('faculty.document-types.archive', $type) }}" onsubmit="return confirm('Archive this document type? Existing assignments and uploads will be retained.');">
                        @csrf
                        @method('delete')
                        <button type="submit">Archive</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="5">No active document types.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<h3>Archived sets</h3>
<table>
    <thead><tr><th>Set</th><th>Existing assignments</th><th>Action</th></tr></thead>
    <tbody>
    @forelse($sets->whereNotNull('archived_at') as $set)
        <tr>
            <td>{{ $set->name }} <small>Archived {{ $set->archived_at->format('M j, Y') }}</small></td>
            <td>{{ $set->assignments_count }}</td>
            <td>
                <form method="post" action="{{ route('faculty.sets.restore', $set) }}">
                    @csrf
                    <button>Restore</button>
                </form>
            </td>
        </tr>
    @empty
        <tr><td colspan="3">No archived sets.</td></tr>
    @endforelse
    </tbody>
</table>

<h3>Archived document types</h3>
<table>
    <thead><tr><th>Document type</th><th>Existing requirements / uploads</th><th>Action</th></tr></thead>
    <tbody>
    @forelse($documentTypes->whereNotNull('archived_at') as $type)
        <tr>
            <td>{{ $type->name }} <small>Archived {{ $type->archived_at->format('M j, Y') }}</small></td>
            <td>{{ $type->requirements_count }} / {{ $type->uploads_count }}</td>
            <td>
                <form method="post" action="{{ route('faculty.document-types.restore', $type) }}">
                    @csrf
                    <button>Restore</button>
                </form>
            </td>
        </tr>
    @empty
        <tr><td colspan="3">No archived document types.</td></tr>
    @endforelse
    </tbody>
</table>
@endsection
