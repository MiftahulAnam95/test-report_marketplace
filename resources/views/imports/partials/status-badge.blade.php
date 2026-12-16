@php
    $map = [
        'queued' => ['info', 'Menunggu'],
        'processing' => ['warn', 'Diproses'],
        'completed' => ['ok', 'Selesai'],
        'partial' => ['warn', 'Sebagian gagal'],
        'failed' => ['bad', 'Gagal'],
    ];
    [$cls, $label] = $map[$status] ?? ['neutral', ucfirst((string) $status)];
@endphp
<span class="badge-mkt {{ $cls }}">{{ $label }}</span>
