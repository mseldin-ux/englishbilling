@extends('layouts.app')
@section('content')
<p><a href="{{ route('faculty-directory.index') }}">Faculty Directory</a></p>
<h2>Directory imports requiring review</h2>
<p>Review possible matches and incomplete or ambiguous spreadsheet entries. Some entries may already have been added or merged and still need their data checked.</p>
<ul>
    @forelse($sources as $source)
        <li><a href="{{ route('faculty-directory.review', $source) }}">{{ $source->source_label }}</a>
            — {{ $source->payload['person']['name'] ?? 'Name not supplied' }} — {{ $source->reason }}@if($source->directory_id) (added; issue needs review)@endif</li>
    @empty
        <li>No entries need review.</li>
    @endforelse
</ul>
{{ $sources->links() }}
@endsection
