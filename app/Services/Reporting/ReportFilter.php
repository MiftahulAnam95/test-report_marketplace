<?php

namespace App\Services\Reporting;

use App\Models\MarketplaceAccount;
use App\Models\SalesOrder;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Filter laporan: toko, marketplace, rentang tanggal / bulan / tahun.
 * Rentang selalu dihitung sebagai [start, endExclusive) berbasis
 * sales_orders.order_created_at (Waktu Pesanan Dibuat).
 */
class ReportFilter
{
    public function __construct(
        public readonly ?int $shopId,
        public readonly ?string $shopCode,
        public readonly ?int $year,
        public readonly ?int $month,
        public readonly ?string $from,
        public readonly ?string $to,
        public readonly ?string $marketplace = null,
    ) {}

    /** @var array<int, int>|null cache id akun marketplace untuk filter ini */
    private ?array $accountIdsCache = null;

    private bool $accountIdsResolved = false;

    public static function fromRequest(Request $request, bool $withShop = true): self
    {
        $shopCode = $withShop ? self::cleanShop($request->query('shop')) : null;
        $shopId = null;
        if ($shopCode !== null) {
            $shopId = Shop::query()->where('code', $shopCode)->value('id');
        }

        $year = null;
        $yearRaw = $request->query('year');
        if (is_string($yearRaw) && preg_match('/^\d{4}$/', $yearRaw) === 1) {
            $y = (int) $yearRaw;
            if ($y >= 2000 && $y <= 2100) {
                $year = $y;
            }
        }
        $month = null;
        $monthRaw = $request->query('month');
        if (is_string($monthRaw) && preg_match('/^\d{1,2}$/', $monthRaw) === 1) {
            $m = (int) $monthRaw;
            if ($m >= 1 && $m <= 12) {
                $month = $m;
            }
        }

        $from = self::cleanDate($request->query('from'));
        $to = self::cleanDate($request->query('to'));
        $marketplace = self::cleanMarketplace($request->query('marketplace'));

        if ($from === null && $to === null && $year === null) {
            $latest = self::latestDataYear();
            // Default dashboard = bulan berjalan bila ada data tahun ini, selain itu tahun terakhir yang punya data.
            if ($latest === (int) now()->format('Y')) {
                $year = $latest;
                $month = (int) now()->format('n');
            } else {
                $year = $latest;
            }
        }
        if ($from !== null && $to === null) {
            $to = $from;
        }
        if ($to !== null && $from === null) {
            $from = $to;
        }
        if ($from !== null && $to !== null && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return new self($shopId, $shopCode, $year, $month, $from, $to, $marketplace);
    }

    public static function latestDataYear(): int
    {
        try {
            $max = SalesOrder::query()->max('order_created_at');
            if ($max) {
                return (int) substr((string) $max, 0, 4);
            }
        } catch (\Throwable) {
        }

        return (int) now()->format('Y');
    }

    private static function cleanShop(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));
        if ($value === '' || $value === 'semua' || $value === 'all') {
            return null;
        }

        return preg_match('/^[a-z0-9_-]{1,50}$/', $value) === 1 ? $value : null;
    }

    private static function cleanDate(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($dt === false || $dt->format('Y-m-d') !== $value) {
            return null;
        }
        $y = (int) $dt->format('Y');

        return ($y >= 2000 && $y <= 2100) ? $value : null;
    }

    /**
     * Marketplace hanya diterima bila berupa kode aman dan dikenal (ada di
     * marketplace_accounts atau marketplace aktif di config).
     */
    public static function cleanMarketplace(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));
        if ($value === '' || $value === 'semua' || $value === 'all') {
            return null;
        }
        if (preg_match('/^[a-z0-9_-]{1,32}$/', $value) !== 1) {
            return null;
        }
        if ($value === (string) config('marketplace.marketplace.key', 'shopee')) {
            return $value;
        }
        try {
            if (MarketplaceAccount::query()->where('marketplace', $value)->exists()) {
                return $value;
            }
        } catch (\Throwable) {
        }

        return null;
    }

    /** @return array<int, int>|null null = semua marketplace; [] = marketplace tanpa akun */
    public function marketplaceAccountIds(): ?array
    {
        if ($this->marketplace === null) {
            return null;
        }
        if (! $this->accountIdsResolved) {
            $this->accountIdsCache = MarketplaceAccount::query()
                ->where('marketplace', $this->marketplace)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $this->accountIdsResolved = true;
        }

        return $this->accountIdsCache;
    }

    /** Terapkan filter marketplace ke query yang punya kolom akun marketplace. */
    public function applyMarketplace($query, string $column = 'marketplace_account_id')
    {
        $ids = $this->marketplaceAccountIds();
        if ($ids !== null) {
            $query->whereIn($column, $ids);
        }

        return $query;
    }

    public function marketplaceLabel(): string
    {
        if ($this->marketplace === null) {
            return 'Semua Marketplace';
        }
        if ($this->marketplace === (string) config('marketplace.marketplace.key', 'shopee')) {
            return (string) config('marketplace.marketplace.label', ucfirst($this->marketplace));
        }

        return ucfirst($this->marketplace);
    }

    /**
     * @return array{0: string, 1: string} [start, endExclusive] 'Y-m-d H:i:s'
     */
    public function range(): array
    {
        if ($this->from !== null && $this->to !== null) {
            $start = CarbonImmutable::createFromFormat('!Y-m-d', $this->from)->startOfDay();
            $end = CarbonImmutable::createFromFormat('!Y-m-d', $this->to)->addDay()->startOfDay();

            return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
        }
        $year = $this->year ?? (int) now()->format('Y');
        if ($this->month !== null) {
            $start = CarbonImmutable::create($year, $this->month, 1, 0, 0, 0);
            $end = $start->addMonthNoOverflow();

            return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
        }
        $start = CarbonImmutable::create($year, 1, 1, 0, 0, 0);
        $end = $start->addYear();

        return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    }

    /** Rentang periode sebelumnya dengan panjang sama (untuk perbandingan). */
    public function previousRange(): array
    {
        [$start, $end] = $this->range();
        $s = CarbonImmutable::parse($start);
        $e = CarbonImmutable::parse($end);
        $seconds = $e->getTimestamp() - $s->getTimestamp();

        return [$s->subSeconds($seconds)->format('Y-m-d H:i:s'), $start];
    }

    public function yearFor(): int
    {
        if ($this->year !== null) {
            return $this->year;
        }

        return (int) substr($this->range()[0], 0, 4);
    }

    public function label(): string
    {
        [$start, $end] = $this->range();
        $s = CarbonImmutable::parse($start);
        $e = CarbonImmutable::parse($end)->subSecond();
        if ($this->month !== null && $this->from === null) {
            $base = period_label_id((int) $s->format('Y'), (int) $s->format('n'));
        } elseif ($this->from !== null && $this->to !== null && $this->from === $this->to) {
            $base = $s->format('d M Y');
        } elseif ($this->from !== null) {
            $base = $s->format('d M Y').' – '.$e->format('d M Y');
        } else {
            $base = 'Tahun '.$s->format('Y');
        }

        return $this->marketplace !== null ? $base.' · '.$this->marketplaceLabel() : $base;
    }

    public function rangeLabel(): string
    {
        [$start, $end] = $this->range();
        $s = CarbonImmutable::parse($start);
        $e = CarbonImmutable::parse($end)->subSecond();

        return $s->format('d M Y').' – '.$e->format('d M Y');
    }

    /** Terapkan filter toko + rentang ke query SalesOrder. */
    public function applyOrders($query, string $column = 'order_created_at')
    {
        [$start, $end] = $this->range();
        $query->where($column, '>=', $start)->where($column, '<', $end);
        if ($this->shopId !== null) {
            $query->where('shop_id', $this->shopId);
        }
        $this->applyMarketplace($query);

        return $query;
    }

    /** Terapkan filter toko + marketplace + rentang ke query sales_returns (kolom order_created_at). */
    public function applyReturns($query, string $column = 'order_created_at')
    {
        [$start, $end] = $this->range();
        $query->where($column, '>=', $start)->where($column, '<', $end);
        if ($this->shopId !== null) {
            $query->where('shop_id', $this->shopId);
        }
        $this->applyMarketplace($query);

        return $query;
    }

    /** Ekspresi SQL bulan/tahun portabel (sqlite untuk tes, MySQL/MariaDB produksi). */
    public static function monthSql(string $column): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => "CAST(strftime('%m', {$column}) AS INTEGER)",
            'pgsql' => "CAST(EXTRACT(MONTH FROM {$column}) AS INTEGER)",
            'mysql', 'mariadb' => "MONTH({$column})",
            default => self::portableMonth($column),
        };
    }

    public static function yearSql(string $column): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => "CAST(strftime('%Y', {$column}) AS INTEGER)",
            'pgsql' => "CAST(EXTRACT(YEAR FROM {$column}) AS INTEGER)",
            'mysql', 'mariadb' => "YEAR({$column})",
            default => self::portableYear($column),
        };
    }

    /** Fallback driver lain: ekstrak bulan dari SUBSTR tanggal 'YYYY-MM-DD...' (tanpa fungsi khusus vendor). */
    private static function portableMonth(string $column): string
    {
        return "CAST(SUBSTR({$column}, 6, 2) AS INTEGER)";
    }

    private static function portableYear(string $column): string
    {
        return "CAST(SUBSTR({$column}, 1, 4) AS INTEGER)";
    }
}
