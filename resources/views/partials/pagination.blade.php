@php
    /** @var \Illuminate\Contracts\Pagination\LengthAwarePaginator $paginator */
    $paginator = $paginator ?? null;
@endphp
@if ($paginator && $paginator->total() > 0)
    <div class="pagination-mkt">
        <div>Menampilkan {{ $paginator->firstItem() }}–{{ $paginator->lastItem() }} dari {{ format_angka($paginator->total()) }} data</div>
        <div class="pages">
            @if ($paginator->onFirstPage())
                <span class="pg is-disabled">‹</span>
            @else
                <a class="pg" href="{{ $paginator->previousPageUrl() }}" rel="prev">‹</a>
            @endif
            @php
                $start = max(1, $paginator->currentPage() - 2);
                $end = min($paginator->lastPage(), $paginator->currentPage() + 2);
            @endphp
            @if ($start > 1)
                <a class="pg" href="{{ $paginator->url(1) }}">1</a>
                @if ($start > 2)<span class="pg is-disabled">…</span>@endif
            @endif
            @for ($p = $start; $p <= $end; $p++)
                @if ($p === $paginator->currentPage())
                    <span class="pg is-active">{{ $p }}</span>
                @else
                    <a class="pg" href="{{ $paginator->url($p) }}">{{ $p }}</a>
                @endif
            @endfor
            @if ($end < $paginator->lastPage())
                @if ($end < $paginator->lastPage() - 1)<span class="pg is-disabled">…</span>@endif
                <a class="pg" href="{{ $paginator->url($paginator->lastPage()) }}">{{ $paginator->lastPage() }}</a>
            @endif
            @if ($paginator->hasMorePages())
                <a class="pg" href="{{ $paginator->nextPageUrl() }}" rel="next">›</a>
            @else
                <span class="pg is-disabled">›</span>
            @endif
        </div>
    </div>
@endif
