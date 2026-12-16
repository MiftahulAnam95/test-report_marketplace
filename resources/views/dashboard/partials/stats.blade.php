@php
    $s = $summary;
    $p = $previous;
    $prevLabel = $previousLabel ?? 'periode lalu';
    $delta = function (float $now, float $prev) use ($prevLabel): string {
        if ($prev <= 0) { return $now > 0 ? 'baru' : '—'; }
        $d = ($now - $prev) / $prev * 100;
        return ($d >= 0 ? '+' : '') . number_format($d, 1, ',', '.') . '% vs '.$prevLabel;
    };
@endphp
<div class="stat-grid cols-5" style="grid-template-columns:repeat(5,minmax(0,1fr))">
    <div class="stat-card total">
        <span class="stat-ico"><x-icon name="layers" /></span>
        <div class="min-w-0">
            <div class="stat-label">Total Transaksi</div>
            <div class="stat-value">{{ format_angka($s['orders']) }}</div>
            <div class="stat-note">{{ $delta($s['orders'], $p['orders']) }}</div>
        </div>
    </div>
    <div class="stat-card ok">
        <span class="stat-ico"><x-icon name="check" /></span>
        <div class="min-w-0">
            <div class="stat-label">Success</div>
            <div class="stat-value">{{ format_angka($s['completed']) }} <small>({{ format_persen($s['success_pct']) }})</small></div>
            <div class="stat-note">Omzet {{ format_rupiah($s['omzet']) }}</div>
        </div>
    </div>
    <div class="stat-card cancel">
        <span class="stat-ico"><x-icon name="x" /></span>
        <div class="min-w-0">
            <div class="stat-label">Cancel</div>
            <div class="stat-value">{{ format_angka($s['cancelled']) }} <small>({{ format_persen($s['orders'] > 0 ? $s['cancelled'] / $s['orders'] * 100 : 0) }})</small></div>
            <div class="stat-note">Pesanan dibatalkan</div>
        </div>
    </div>
    <div class="stat-card return">
        <span class="stat-ico"><x-icon name="undo" /></span>
        <div class="min-w-0">
            <div class="stat-label">Return</div>
            <div class="stat-value">{{ format_angka($s['returns']) }} <small>({{ format_persen($s['orders'] > 0 ? $s['returns'] / $s['orders'] * 100 : 0) }})</small></div>
            <div class="stat-note">Refund {{ format_rupiah($s['refund']) }}</div>
        </div>
    </div>
    <div class="stat-card bad">
        <span class="stat-ico"><x-icon name="alert" /></span>
        <div class="min-w-0">
            <div class="stat-label">Failed</div>
            <div class="stat-value">{{ format_angka($s['failed_delivery']) }} <small>({{ format_persen($s['orders'] > 0 ? $s['failed_delivery'] / $s['orders'] * 100 : 0) }})</small></div>
            <div class="stat-note">Gagal kirim</div>
        </div>
    </div>
</div>
<div class="panel panel-pad mb-4" style="padding:14px 18px">
    <div class="d-flex flex-wrap gap-4 small-mkt">
        <div><span class="text-muted-mkt">Total pesanan:</span> <strong>{{ format_angka($s['orders']) }}</strong></div>
        <div><span class="text-muted-mkt">Total produk terjual:</span> <strong>{{ format_angka($s['items']) }}</strong></div>
        <div><span class="text-muted-mkt">Total omzet (Completed):</span> <strong>{{ format_rupiah($s['omzet']) }}</strong></div>
        <div><span class="text-muted-mkt">Total nilai refund:</span> <strong>{{ format_rupiah($s['refund']) }}</strong></div>
        <div><span class="text-muted-mkt">Processing:</span> <strong>{{ format_angka($s['processing']) }}</strong></div>
        <div><span class="text-muted-mkt">Unknown:</span> <strong>{{ format_angka($s['unknown']) }}</strong></div>
        <div><span class="text-muted-mkt">Persentase keberhasilan:</span> <strong>{{ format_persen($s['success_pct']) }}</strong></div>
    </div>
</div>
