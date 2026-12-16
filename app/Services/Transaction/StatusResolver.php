<?php

namespace App\Services\Transaction;

/**
 * Resolusi konflik status antar file memakai prioritas di config marketplace.status_priority.
 * Return tidak pernah mengubah status transaksi utama.
 */
class StatusResolver
{
    public function priority(string $status): int
    {
        return (int) config('marketplace.status_priority.'.$status, 0);
    }

    /**
     * Status hasil akhir: yang prioritasnya lebih tinggi menang.
     * Bila calon status lebih rendah, status saat ini dipertahankan.
     */
    public function resolve(?string $current, string $candidate): string
    {
        $current = $current ?: 'unknown';
        if ($candidate === '' || $candidate === 'unknown') {
            return $current;
        }

        return $this->priority($candidate) >= $this->priority($current) ? $candidate : $current;
    }

    /** Status turunan dari file Order.all: selesai bila Waktu Pesanan Selesai terisi. */
    public function fromOrderAll(?string $orderCompletedAt): string
    {
        return $orderCompletedAt !== null && $orderCompletedAt !== '' ? 'completed' : 'processing';
    }
}
