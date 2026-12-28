@extends('layouts.app')
@section('content')
<h2>Education Workspace</h2>
<p>Find adult learners, view their profiles and enrollment information, and update practicum information and visits.</p>
<p><a href="{{ route('education.index') }}">Open Student Records</a></p>
<p><a href="{{ route('workflows.index') }}">Open Workflows</a></p>
@endsection
