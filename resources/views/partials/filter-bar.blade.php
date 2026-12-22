{{-- Filter bar bersama: toko, marketplace, tahun, bulan, rentang tanggal. Variabel: $shops, $years, $filter (ReportFilter), $action (opsional), $marketplaces (opsional) --}}
@php
    $action = $action ?? url()->current();
    $selectedShop = $filter->shopCode ?? '';
    $selectedYear = $filter->year;
    $selectedMonth = $filter->month;
    $selectedMarketplace = $filter->marketplace ?? '';
    $marketplaceList = $marketplaces ?? [['code' => (string) config('marketplace.marketplace.key', 'shopee'), 'label' => (string) config('marketplace.marketplace.label', 'Shopee')]];
    $usingRange = ($filter->from ?? null) !== null;
@endphp
<form class="filter-bar{{ ! empty($fill ?? false) ? ' filter-fill' : '' }}" method="get" action="{{ $action }}">
    <div class="f-item">
        <label for="f-shop">Toko</label>
        <select class="form-select form-select-sm" id="f-shop" name="shop">
            <option value="">Semua Toko</option>
            @foreach ($shops as $s)
                <option value="{{ $s['code'] }}" @selected($selectedShop === $s['code'])>{{ $s['name'] }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item">
        <label for="f-marketplace">Marketplace</label>
        <select class="form-select form-select-sm" id="f-marketplace" name="marketplace">
            <option value="">Semua Marketplace</option>
            @foreach ($marketplaceList as $mp)
                <option value="{{ $mp['code'] }}" @selected($selectedMarketplace === $mp['code'])>{{ $mp['label'] }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item">
        <label for="f-year">Tahun</label>
        <select class="form-select form-select-sm" id="f-year" name="year">
            @foreach (array_unique(array_merge($years, [$selectedYear ?? now()->year])) as $y)
                <option value="{{ $y }}" @selected((int) $selectedYear === (int) $y)>{{ $y }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item">
        <label for="f-month">Bulan</label>
        <select class="form-select form-select-sm" id="f-month" name="month">
            <option value="">Semua Bulan</option>
            @for ($m = 1; $m <= 12; $m++)
                <option value="{{ $m }}" @selected((int) $selectedMonth === $m)>{{ period_label_id(2026, $m) }}</option>
            @endfor
        </select>
    </div>
    <div class="f-item">
        <label for="f-from">Dari Tanggal</label>
        <input class="form-control form-control-sm" type="date" id="f-from" name="from" value="{{ $filter->from ?? '' }}" title="Bila diisi, rentang tanggal menggantikan filter tahun/bulan">
    </div>
    <div class="f-item">
        <label for="f-to">Sampai Tanggal</label>
        <input class="form-control form-control-sm" type="date" id="f-to" name="to" value="{{ $filter->to ?? '' }}" title="Bila diisi, rentang tanggal menggantikan filter tahun/bulan">
    </div>
    <div class="d-flex gap-2">
        <button class="btn btn-mkt-primary btn-sm" type="submit">Terapkan</button>
        <a class="btn btn-mkt-outline btn-sm" href="{{ $action }}">Reset</a>
    </div>
    @if (! empty($extraFilter))
        <div class="ms-auto small-mkt text-muted-mkt">
            Periode: <strong>{{ $filter->rangeLabel() }}</strong>
            @if ($usingRange)
                <span class="badge-mkt info">Rentang tanggal</span>
            @endif
        </div>
    @endif
</form>
