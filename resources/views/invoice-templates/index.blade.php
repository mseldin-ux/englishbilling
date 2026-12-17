@extends('layouts.app')
@section('content')
<h2>Invoice email templates</h2>
<p><a href="{{ route('templates.index') }}">All email templates</a>
    @if(auth()->user()->canManageInvoiceTemplates()) | <a href="{{ route('invoice-templates.create') }}">Create invoice template</a>@endif</p>
<p>The first template shown is selected initially. Staff can choose a different template and edit its preview before sending.</p>
<table class="forms-table">
    <thead><tr><th>Name</th><th>Subject</th><th>Format</th><th>Actions</th></tr></thead>
    <tbody>@foreach($templates as $template)
        <tr><td>{{ $template->invoice_name }}</td><td>{{ $template->subject }}</td><td>{{ $template->is_html ? 'HTML' : 'Plain text' }}</td>
            <td><a href="{{ route('invoice-templates.edit', $template->id) }}">Edit</a>
                @if(auth()->user()->canManageInvoiceTemplates())
                <form method="post" action="{{ route('invoice-templates.destroy', $template->id) }}" class="inline" onsubmit="return confirm('Delete this invoice template?')">
                    @csrf @method('DELETE')
                    <input type="hidden" name="version" value="{{ \App\Billing\RecordVersion::of($template) }}">
                    <button>Delete</button>
                </form>
                @endif
            </td></tr>
    @endforeach</tbody>
</table>
@endsection
