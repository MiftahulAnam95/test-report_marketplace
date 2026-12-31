{{-- Tabel history upload satu file — kolom & isi sel disamakan dengan tabel
     Rekap File Periode (No., Nama File, Jenis File, Tanggal Upload, Total Data,
     Total Pesanan, Total Item, Total Nilai, Status Parsing, Aksi). --}}
@php
    $typeMeta = [
        'order_all' => ['Order All', 'ok'],
        'cancel' => ['Cancel', 'warn'],
        'return' => ['Return', 'purple'],
        'failed_delivery' => ['Failed', 'bad'],
    ];
@endphp
<div class="table-wrap table-scroll-mobile">
    <table class="table-mkt table-recap-file">
        <thead>
            <tr>
                <th>No.</th>
                <th>Nama File</th>
                <th>Jenis File</th>
                <th>Tanggal Upload</th>
                <th class="num">Total Data</th>
                <th class="num">Total Pesanan</th>
                <th class="num">Total Item</th>
                <th class="num">Total Nilai</th>
                <th>Status Parsing</th>
                <th>Aksi</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($tableFiles as $i => $f)
                @php
                    $st = $fileStats[$f->id] ?? ['orders' => 0, 'items' => 0, 'amount' => 0.0];
                    $meta = $typeMeta[$f->file_type] ?? ['—', 'neutral'];
                @endphp
                <tr @class(['table-active' => ($currentFileId ?? null) === $f->id])>
                    <td>{{ $i + 1 }}</td>
                    <td>
                        <div>{{ $f->original_name }}</div>
                        <div class="small-mkt text-muted-mkt"><span class="mono">{{ $f->standard_name }}</span></div>
                        <div class="small-mkt text-muted-mkt">{{ $f->shop?->name }}</div>
                    </td>
                    <td><span class="badge-mkt {{ $meta[1] }}">{{ $meta[0] }}</span></td>
                    <td class="text-nowrap">{{ $f->created_at?->format('d M Y H:i') }}</td>
                    <td class="num">{{ format_angka($f->total_rows) }}</td>
                    <td class="num">{{ format_angka((int) $st['orders']) }}</td>
                    <td class="num">{{ format_angka((int) $st['items']) }}</td>
                    <td class="num">{{ format_rupiah($st['amount']) }}</td>
                    <td>
                        @if ($f->status === 'completed')
                            <span class="badge-mkt ok">✓ Berhasil</span>
                        @elseif ($f->status === 'partial')
                            <span class="badge-mkt warn">⚠ Sebagian</span>
                        @elseif ($f->status === 'failed')
                            <span class="badge-mkt bad">✕ Gagal</span>
                        @elseif ($f->status === 'processing')
                            <span class="badge-mkt info">Diproses</span>
                        @else
                            <span class="badge-mkt neutral">Menunggu</span>
                        @endif
                    </td>
                    <td class="text-nowrap">
                        <div class="recap-action-buttons">
                        <a class="btn btn-mkt-outline btn-sm" href="{{ route('imports.show', $f) }}" title="Detail file" aria-label="Detail file"><x-icon name="eye" /></a>
                        <a class="btn btn-mkt-outline btn-sm" href="{{ route('imports.download', $f) }}" title="Unduh file asli" aria-label="Unduh file asli"><x-icon name="download" /></a>
                        @if (auth()->user()->canManage())
                            <form method="post" action="{{ route('recap.file.destroy', $f) }}" class="d-inline" data-confirm="Hapus seluruh periode file ini? Semua file pada periode yang sama (Order All, Cancel, Failed Delivery, Return) beserta data transaksi pesanan dan return pada bulan ini akan dihapus permanen. Tindakan ini tidak bisa dibatalkan.">
                                @csrf @method('DELETE')
                                <button class="btn btn-mkt-outline btn-sm text-danger" type="submit" title="Hapus seluruh periode ini dari rekap" aria-label="Hapus seluruh periode ini dari rekap"><x-icon name="trash" /></button>
                            </form>
                        @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr class="empty-row"><td colspan="10">Belum ada riwayat upload untuk file ini.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
