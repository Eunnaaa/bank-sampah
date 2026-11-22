@props(['action', 'label'])

<form method="POST" action="{{ $action }}" aria-labelledby="reversal-heading">
    @csrf
    <h2 id="reversal-heading">{{ $label }}</h2>
    {{ $slot }}
    <div class="calc-field">
        <label for="reversal-reason">Alasan koreksi</label>
        <textarea id="reversal-reason" name="reason" class="calc-input" rows="3" maxlength="255" required @error('reason') aria-invalid="true" aria-describedby="reversal-error" @enderror>{{ is_string(old('reason')) ? old('reason') : '' }}</textarea>
        @error('reason')
            <p id="reversal-error" role="alert">{{ $message }}</p>
        @enderror
    </div>
    <button type="submit" class="primary-button">{{ $label }}</button>
</form>
