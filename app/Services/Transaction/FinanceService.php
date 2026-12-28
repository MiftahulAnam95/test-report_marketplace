<?php

namespace App\Services\Transaction;

use App\Models\SalesOrder;
use App\Models\TaxConfiguration;
use App\Models\TransactionFinancial;
use Illuminate\Support\Facades\DB;

/**
 * Menyusun komponen nilai keuangan per transaksi (fondasi laporan pajak).
 *
 * Yang DIKETAHUI dari 15 kolom Order.all + file pendukung:
 *   sales_amount        = Σ subtotal item pesanan (nilai penjualan setelah diskon per item)
 *   cancelled_amount    = subtotal bila status cancelled, selain itu 0
 *   refund_amount       = Σ Total Pengembalian Dana dari sales_returns pesanan ini
 *   compensation_amount = Jumlah Kompensasi dari file Failed Delivery
 *   net_amount          = sales_amount − cancelled_amount − refund_amount
 *
 * Yang BELUM tersedia (dibiarkan null sampai sumber data resmi ada):
 *   discount_amount (harga di file sudah setelah diskon), marketplace_fee,
 *   admin_fee (butuh laporan settlement Shopee).
 *
 * tax_base mengikuti komponen net_amount (bisa diubah lewat TaxConfiguration),
 * tax_payable hanya dihitung bila ada konfigurasi pajak aktif dengan tarif.
 */
class FinanceService
{
    /** Cache konfigurasi pajak aktif selama satu batch/chunk import. */
    private ?TaxConfiguration $taxCache = null;

    private bool $taxCached = false;

    private bool $batchActive = false;

    /** Mulai batch: konfigurasi pajak aktif dibaca sekali untuk seluruh chunk. */
    public function beginBatch(): void
    {
        $this->batchActive = true;
        $this->taxCached = false;
        $this->taxCache = null;
    }

    /** Akhiri batch: cache dibuang agar perubahan konfigurasi langsung berlaku. */
    public function endBatch(): void
    {
        $this->batchActive = false;
        $this->taxCached = false;
        $this->taxCache = null;
    }

    /**
     * @param  float|null  $salesAmount  Σ subtotal item yang sudah dihitung pemanggil
     *                                   (menghindari query ulang); null = hitung dari database.
     */
    public function sync(SalesOrder $order, ?float $salesAmount = null): TransactionFinancial
    {
        // Selalu baca dari database (bukan relasi ter-cache) agar nilai tidak basi
        // saat beberapa baris pesanan yang sama diproses berurutan dalam satu chunk.
        $sales = $salesAmount !== null
            ? $salesAmount
            : (float) DB::table('sales_order_items')->where('sales_order_id', $order->id)->sum('subtotal');
        $refund = (float) DB::table('sales_returns')->where('sales_order_id', $order->id)->sum('refund_total');
        $cancelled = $order->status === 'cancelled' ? $sales : 0.0;
        $compensation = (float) $order->compensation_amount;
        $net = $sales - $cancelled - $refund;

        $taxConfig = $this->activeTaxConfiguration();
        $taxBase = $taxConfig ? $this->taxBase($taxConfig, [
            'sales_amount' => $sales, 'cancelled_amount' => $cancelled,
            'refund_amount' => $refund, 'compensation_amount' => $compensation, 'net_amount' => $net,
        ]) : $net;
        $rate = $taxConfig?->rate !== null ? (float) $taxConfig->rate : null;
        $taxPayable = ($taxConfig !== null && $rate !== null) ? round($taxBase * $rate / 100, 2) : null;

        return TransactionFinancial::updateOrCreate(
            ['sales_order_id' => $order->id],
            [
                'sales_amount' => number_format($sales, 2, '.', ''),
                'discount_amount' => null,
                'cancelled_amount' => number_format($cancelled, 2, '.', ''),
                'refund_amount' => number_format($refund, 2, '.', ''),
                'marketplace_fee' => null,
                'admin_fee' => null,
                'compensation_amount' => number_format($compensation, 2, '.', ''),
                'net_amount' => number_format($net, 2, '.', ''),
                'tax_base' => number_format($taxBase, 2, '.', ''),
                'tax_payable' => $taxPayable !== null ? number_format($taxPayable, 2, '.', '') : null,
                'tax_configuration_id' => $taxConfig?->id,
                'source' => 'calculated',
                'partition_year' => $order->partition_year ?? $order->order_created_at?->year,
                'partition_month' => $order->partition_month ?? $order->order_created_at?->month,
            ],
        );
    }

    public function activeTaxConfiguration(): ?TaxConfiguration
    {
        if ($this->batchActive && $this->taxCached) {
            return $this->taxCache;
        }
        $today = now()->toDateString();

        $config = TaxConfiguration::query()
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
            ->orderByDesc('effective_from')
            ->first();
        if ($this->batchActive) {
            $this->taxCache = $config;
            $this->taxCached = true;
        }

        return $config;
    }

    /** @param array<string, float> $components */
    private function taxBase(TaxConfiguration $config, array $components): float
    {
        return match ($config->base_component) {
            'sales_amount', 'gross' => $components['sales_amount'],
            'compensation_amount' => $components['compensation_amount'],
            default => $components['net_amount'],
        };
    }
}
