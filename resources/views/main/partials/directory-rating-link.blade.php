<a class="rv-rating-link" href="#reviews" data-rating-link>
    <span class="rv-link-star" aria-hidden="true">★</span>
    <span class="rv-link-copy">
        <span class="rv-link-label">{{ $ratingLabel }}</span>
        @if($ratingSummary['count'] > 0)
            <span class="rv-link-detail"><strong>{{ str_replace('.', ',', (string) $ratingSummary['average']) }}</strong> из 5 · оценок {{ $ratingSummary['count'] }}</span>
        @else
            <span class="rv-link-detail">Пока нет оценок</span>
        @endif
    </span>
</a>
