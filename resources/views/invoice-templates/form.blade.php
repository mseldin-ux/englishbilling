@extends('layouts.app')
@section('content')
<div class="form-page">
<h2>{{ $template->exists ? 'Edit invoice template' : 'Create invoice template' }}</h2>
<p><a href="{{ route('invoice-templates.index') }}">Invoice templates</a></p>
<form method="post" action="{{ $template->exists ? route('invoice-templates.update', $template->id) : route('invoice-templates.store') }}" data-dirty>
    @csrf
    @if($template->exists)
        @method('PUT')
        <input type="hidden" name="version" value="{{ old('version', \App\Billing\RecordVersion::of($template)) }}">
    @endif
    <label>Name <input name="invoice_name" maxlength="120" value="{{ old('invoice_name', $template->invoice_name) }}" required></label>
    <label>Subject <input name="subject" maxlength="255" value="{{ old('subject', $template->subject) }}" required></label>
    <label><input type="hidden" name="is_html" value="0"><input type="checkbox" name="is_html" value="1" @checked(old('is_html', $template->is_html))> Treat body as HTML source</label>
    <label>Message <textarea name="body" rows="18" maxlength="20000" required>{{ old('body', $template->body) }}</textarea></label>
    <button>Save template</button><span class="form-status" role="status"></span>
</form>
<fieldset><legend>Available placeholders</legend>
    <p>Include the braces; fields are filled in when an email is prepared.</p>
    <table class="forms-table">@foreach($definition->placeholders as $name => $description)
        <tr><td><code>{{ '{'.$name.'}' }}</code></td><td>{{ $description }}</td></tr>
    @endforeach</table>
</fieldset>
</div>
@endsection
