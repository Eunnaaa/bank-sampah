@if ($paginator->hasPages())
    <nav class="app-pagination" aria-label="Navigasi halaman">
        <p class="app-pagination-summary">
            Menampilkan <strong>{{ $paginator->firstItem() }}</strong>–<strong>{{ $paginator->lastItem() }}</strong> dari <strong>{{ $paginator->total() }}</strong> data
        </p>

        <ul class="app-pagination-links">
            @if ($paginator->onFirstPage())
                <li><span class="app-page-link is-disabled" aria-disabled="true">Sebelumnya</span></li>
            @else
                <li><a class="app-page-link" href="{{ $paginator->previousPageUrl() }}" rel="prev">Sebelumnya</a></li>
            @endif

            @foreach ($elements as $element)
                @if (is_string($element))
                    <li class="app-page-number"><span class="app-page-link is-disabled" aria-hidden="true">{{ $element }}</span></li>
                @endif

                @if (is_array($element))
                    @foreach ($element as $page => $url)
                        @if ($page == $paginator->currentPage())
                            <li class="app-page-number"><span class="app-page-link is-current" aria-current="page">{{ $page }}</span></li>
                        @else
                            <li class="app-page-number"><a class="app-page-link" href="{{ $url }}" aria-label="Halaman {{ $page }}">{{ $page }}</a></li>
                        @endif
                    @endforeach
                @endif
            @endforeach

            @if ($paginator->hasMorePages())
                <li><a class="app-page-link" href="{{ $paginator->nextPageUrl() }}" rel="next">Berikutnya</a></li>
            @else
                <li><span class="app-page-link is-disabled" aria-disabled="true">Berikutnya</span></li>
            @endif
        </ul>
    </nav>
@endif
