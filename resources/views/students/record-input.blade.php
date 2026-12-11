@if($type === 'type')
    @php $customType = $value !== null && $value !== '' && !in_array($value, $types, true); @endphp
    <select name="{{ $name }}" form="{{ $formId ?? $newForm }}" aria-label="{{ $label }}" data-transaction-type @required($creating) @disabled($readOnly ?? false)>
        <option value="">Choose type</option>
        @foreach($types as $transactionType)<option value="{{ $transactionType }}" @selected($value === $transactionType)>{{ $transactionType }}</option>@endforeach
        <option value="__other__" @selected($customType)>Other</option>
    </select>
    <input name="transactiontype_other" form="{{ $formId ?? $newForm }}" value="{{ $customType ? $value : '' }}"
        aria-label="Other transaction type" maxlength="255" data-transaction-type-other @if(!$customType) hidden disabled @else required @endif @disabled($readOnly ?? false)>
@else
    <input name="{{ $name }}" form="{{ $formId ?? $newForm }}" value="{{ $value }}" aria-label="{{ $label }}"
        type="{{ $type === 'date' ? 'date' : 'text' }}"
        @if($type === 'money') inputmode="decimal" @endif
        @if($type === 'id') inputmode="numeric" @endif
        @if(($creating && in_array($name,['transactiondate','transactionamount','nextdate','amount','invoicereference','loa_start'])) || ($name === 'processeddate' && ! ($readOnly ?? false))) required @endif @disabled($readOnly ?? false)>
@endif
