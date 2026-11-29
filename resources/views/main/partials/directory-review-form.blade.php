<form class="rv-form" id="write-review" action="{{ $reviewUrl }}" method="post" data-review-form>
    @csrf
    <h3>Оставить отзыв</h3>
    @if($reviewErrors->any())
        <div class="rv-errors" role="alert"><ul>@foreach($reviewErrors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <fieldset class="rv-picker" data-review-picker>
        <legend>Ваша оценка</legend>
        <div class="rv-pick-row">
            <div class="rv-picks">
                @foreach([1, 2, 3, 4, 5] as $point)
                    <label class="rv-pick" data-review-star>
                        <input type="radio" name="mark" value="{{ $point }}" required @checked($selectedMark === $point) aria-label="{{ $point }} из 5">
                        <span aria-hidden="true">★</span>
                        <small class="rv-native-value" aria-hidden="true">{{ $point }} из 5</small>
                    </label>
                @endforeach
            </div>
            <output class="rv-value" data-review-value aria-live="polite" aria-atomic="true">{{ $selectedMark ? $selectedMark . ' из 5' : 'Выберите оценку' }}</output>
        </div>
    </fieldset>
    <div class="rv-field">
        <label for="rv-description">Комментарий <small>по желанию</small></label>
        <textarea id="rv-description" name="description" rows="4" maxlength="5000" data-review-editor>{{ is_string(old('description')) ? old('description') : '' }}</textarea>
    </div>
    @if($clinicFields)
        <div class="rv-more-fields">
            <div class="rv-field">
                <label for="rv-positive">Что понравилось <small>по желанию</small></label>
                <textarea id="rv-positive" name="positive_feedback" rows="2" maxlength="255" data-review-editor>{{ is_string(old('positive_feedback')) ? old('positive_feedback') : '' }}</textarea>
            </div>
            <div class="rv-field">
                <label for="rv-negative">Что можно улучшить <small>по желанию</small></label>
                <textarea id="rv-negative" name="negative_feedback" rows="2" maxlength="255" data-review-editor>{{ is_string(old('negative_feedback')) ? old('negative_feedback') : '' }}</textarea>
            </div>
        </div>
    @endif
    <button class="rv-submit" type="submit">Опубликовать отзыв</button>
</form>
