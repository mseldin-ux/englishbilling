@extends('layouts.app')
@section('content')
<h2>Education Workspace</h2>
<p>Use Student Records to find and update adult learner profiles, enrollment information, support teams, and practicum records.</p>
<p><a href="{{ route('education.index') }}">Open Student Records</a></p>
<p><a href="{{ route('workflows.index') }}">Open Workflows</a></p>
@endsection
