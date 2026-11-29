@if($reviewSuccess)<p class="rv-message" role="status">{{ $reviewSuccess }}</p>@endif
@if(!$canReview && $reviewErrors->any())
    <div class="rv-errors" role="alert"><ul>@foreach($reviewErrors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
@endif
<div class="rv-layout @if(!$canReview) rv-layout--read @endif">
    @include('main.partials.directory-rating', ['ratingLabel' => $ratingLabel, 'ratingSummary' => $ratingSummary])
    @if($canReview)
        @include('main.partials.directory-review-form', ['selectedMark' => in_array(old('mark'), [1, 2, 3, 4, 5, '1', '2', '3', '4', '5'], true) ? (int) old('mark') : null])
    @endif
</div>
@if(!$canReview && $postedReview)
    <p class="rv-message">{{ $clinicFields ? 'Вы уже оставили отзыв об этой клинике.' : 'Вы уже оставили отзыв об этом враче.' }}</p>
@elseif(!$canReview && !auth()->check())
    <button type="button" class="rv-signin" data-bs-toggle="modal" data-bs-target="#authorization-block">Войти, чтобы оставить отзыв</button>
@endif
