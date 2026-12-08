{{--
    Site Label + the live duplicate check, for the customer and intake forms.
    Goes inside the Customer Information .row, after Preferred Language.
    Params: $value (current label), $customerId (edit forms), $colClass,
    $labelClass, $inputClass. Script: customer.partials.site-label-script.
    See App\Services\ProjectSiteLabelService.
--}}
<div class="{{ $colClass ?? 'col-sm-4 mb-3' }}">
    <label for="site_label" class="form-label {{ $labelClass ?? '' }}">Site Label</label>
    <input type="text" class="{{ $inputClass ?? 'form-control' }}" id="site_label" name="site_label" maxlength="60"
        placeholder="e.g. Oak Street, Unit A, ADU" value="{{ $value ?? '' }}">
    <div class="site-label-hint" id="site-label-hint">Only needed when another project has the same name.</div>
    @error('site_label')
        <div class="text-danger message mt-2">{{ $message }}</div>
    @enderror
</div>
<div class="col-12 mb-3" id="same-name-check" hidden aria-live="polite"
    data-url="{{ route('customers.same-name-check') }}" data-customer-id="{{ $customerId ?? '' }}">
    <div class="same-name-box">
        <div class="same-name-title"></div>
        <div class="same-name-sub"></div>
        <div class="same-name-list"></div>
        <div class="same-name-foot"></div>
    </div>
</div>
