@php
    $map = [
        'completed' => ['ok', 'Completed'],
        'cancelled' => ['warn', 'Cancelled'],
        'failed_delivery' => ['bad', 'Failed Delivery'],
        'processing' => ['info', 'Processing'],
        'unknown' => ['neutral', 'Unknown'],
    ];
    [$cls, $label] = $map[$status] ?? ['neutral', ucfirst((string) $status)];
@endphp
<span class="badge-mkt {{ $cls }}">{{ $label }}</span>
