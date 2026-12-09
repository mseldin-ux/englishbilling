<label>Invoice email template
    <select name="invoice_template_id" @required(!$creating)>
        @forelse($invoiceTemplates as $template)
            <option value="{{ $template->id }}">{{ $template->invoice_name }}</option>
        @empty
            <option value="">No invoice templates available</option>
        @endforelse
    </select>
</label>
