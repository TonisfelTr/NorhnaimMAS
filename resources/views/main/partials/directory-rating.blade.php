<section class="rv-rating" aria-label="{{ $ratingLabel }}" data-directory-rating data-rating-count="{{ $ratingSummary['count'] }}" data-rating-average="{{ $ratingSummary['average'] }}">
    <div class="rv-rating-main">
        <h3 class="rv-rating-title">{{ $ratingLabel }}</h3>
        @if($ratingSummary['count'] > 0)
            <span class="rv-sr">Средняя оценка</span>
            <div class="rv-rating-number"><strong>{{ str_replace('.', ',', (string) $ratingSummary['average']) }}</strong><span>из 5</span></div>
            <span class="rv-stars" aria-hidden="true"><span>★★★★★</span><span class="rv-stars-fill" style="width: {{ round($ratingSummary['average'] * 20, 2) }}%">★★★★★</span></span>
        @else
            <div class="rv-rating-empty">Пока нет оценок</div>
            <span class="rv-stars" aria-hidden="true">☆☆☆☆☆</span>
        @endif
        <p class="rv-rating-count">Всего оценок <b>{{ $ratingSummary['count'] }}</b></p>
    </div>
    @if($ratingSummary['count'] > 0)
        <ul class="rv-breakdown" aria-label="Распределение оценок">
            @foreach($ratingSummary['counts'] as $mark => $votes)
                <li>
                    <span class="rv-sr">Балл {{ $mark }} из 5. Количество оценок {{ $votes }}.</span>
                    <span class="rv-bin" aria-hidden="true">{{ $mark }} ★</span>
                    <span class="rv-track" aria-hidden="true"><span style="width: {{ round($votes * 100 / $ratingSummary['count'], 2) }}%"></span></span>
                    <b aria-hidden="true">{{ $votes }}</b>
                </li>
            @endforeach
        </ul>
    @endif
</section>
