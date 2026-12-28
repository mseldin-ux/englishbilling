@extends('layouts.app')
@section('content')
<h2>Faculty referrals</h2>
<p><a href="{{ route('faculty-referrals.create') }}">New faculty referral</a></p>
<table>
    <thead><tr><th>Candidate</th><th>Position</th><th>Director</th><th>Status</th></tr></thead>
    <tbody>
    @forelse($referrals as $referral)
        <tr>
            <td><a href="{{ route('faculty-referrals.show', $referral) }}">{{ $referral->documentCase->faculty->displayName() }}</a></td>
            <td>{{ $referral->position }}</td><td>{{ $referral->director_name }}</td>
            <td>{{ str_replace('_', ' ', ucfirst($referral->status)) }}</td>
        </tr>
    @empty
        <tr><td colspan="4">No referrals yet.</td></tr>
    @endforelse
    </tbody>
</table>
{{ $referrals->links() }}
@endsection
