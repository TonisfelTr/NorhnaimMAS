<div class="nr-field">
    <label for="{{ $id }}">{{ $label }}</label>
    <input class="form-control" id="{{ $id }}" type="{{ $type ?? 'text' }}" name="{{ $name }}"
           @if(isset($autocomplete)) autocomplete="{{ $autocomplete }}" @endif
           @if(isset($mode)) inputmode="{{ $mode }}" @endif
           @if(isset($maxLength)) maxlength="{{ $maxLength }}" @endif
           @if(isset($minLength)) minlength="{{ $minLength }}" @endif
           @if(isset($max)) max="{{ $max }}" @endif
           @if(isset($min)) min="{{ $min }}" @endif
           @if(isset($placeholder)) placeholder="{{ $placeholder }}" @endif
           @if(in_array($name, ['login', 'email'], true)) value="{{ old($name) }}" @endif
           @required($required ?? true)
           @error($name) aria-invalid="true" aria-describedby="{{ $id }}-error" @enderror>
    @error($name)<small id="{{ $id }}-error" class="nr-error">{{ $message }}</small>@enderror
</div>
