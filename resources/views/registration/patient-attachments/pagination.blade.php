@if($pager instanceof \Illuminate\Contracts\Pagination\Paginator && $pager->hasPages())
    <nav class="nh-ap-pages" aria-label="Страницы списка">
        @if($pager->previousPageUrl())<a class="nh-ap-btn nh-ap-secondary" href="{{ $pager->previousPageUrl() }}">← Назад</a>@endif
        <span>Страница {{ $pager->currentPage() }}</span>
        @if($pager->nextPageUrl())<a class="nh-ap-btn nh-ap-secondary" href="{{ $pager->nextPageUrl() }}">Далее →</a>@endif
    </nav>
@endif
