<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Query rekap dari proyeksi nilai sel (`upload_row_values`).
 *
 * Dipakai halaman:
 *  - Rekap Data Per File Bertamed / Saimed    → sumByPeriod(column, year, marketplace)
 *  - Rekap Data Per Customer CS Bertamed/Saimed → byCategory(csColumn, valueColumn?, year, marketplace)
 *
 * Hanya berjalan untuk nilai yang diproyeksikan (row sukses, di bawah
 * `value_projection_row_limit`). Nilai teks/di atas batas tidak ikut dihitung.
 */
final class ReportQuery
{
    /**
     * Jumlah sebuah kolom numerik per periode laporan pada satu tahun,
     * opsional dibatasi satu marketplace.
     *
     * @return list<array{year:int,month:int,period:string,value:float,rows:int}>
     */
    public static function sumByPeriod(string $column, int $year, ?string $marketplace = null): array
    {
        $normalizedColumn = RowBuffer::normalizeName($column);
        $market = ResultStore::normalizeMarketplace($marketplace);

        try {
            $query = DB::table('upload_row_values as v')
                ->join('upload_columns as c', 'c.id', '=', 'v.column_id')
                ->join('uploads as u', 'u.upload_id', '=', 'v.upload_id')
                ->join('report_periods as p', 'p.id', '=', 'u.period_id')
                ->where('c.normalized_name', $normalizedColumn)
                ->whereColumn('v.attempt', 'u.latest_attempt')
                ->whereNotNull('v.value_num')
                ->where('p.year', $year);

            if ($market !== null) {
                $query->where('u.marketplace', $market);
            }

            $rows = $query
                ->groupBy('p.year', 'p.month', 'p.label')
                ->orderBy('p.month')
                ->selectRaw('p.year as year, p.month as month, p.label as period, SUM(v.value_num) as value, COUNT(*) as rows')
                ->get();
        } catch (QueryException $exception) {
            throw new RuntimeException('Rekap belum dapat dihitung: '.mb_substr($exception->getMessage(), 0, 200), 0, $exception);
        }

        return $rows->map(static fn ($row): array => [
            'year' => (int) $row->year,
            'month' => (int) $row->month,
            'period' => (string) $row->period,
            'value' => (float) $row->value,
            'rows' => (int) $row->rows,
        ])->all();
    }

    /**
     * Rekap per nilai kategori (mis. nama CS): satu baris per nilai unik kolom
     * kategori, dengan jumlah baris dan (opsional) jumlah kolom angka.
     *
     * @return list<array{label:string,rows:int,value:?float}>
     */
    public static function byCategory(
        string $categoryColumn,
        ?string $valueColumn = null,
        ?int $year = null,
        ?string $marketplace = null,
    ): array {
        $category = RowBuffer::normalizeName($categoryColumn);
        $value = $valueColumn === null ? null : RowBuffer::normalizeName($valueColumn);
        $market = ResultStore::normalizeMarketplace($marketplace);

        if ($category === '') {
            return [];
        }

        try {
            $base = DB::table('upload_row_values as cat')
                ->join('upload_columns as cc', 'cc.id', '=', 'cat.column_id')
                ->join('upload_rows as cr', 'cr.id', '=', 'cat.row_id')
                ->join('uploads as u', 'u.upload_id', '=', 'cat.upload_id')
                ->leftJoin('report_periods as p', 'p.id', '=', 'u.period_id')
                ->where('cc.normalized_name', $category)
                ->whereColumn('cat.attempt', 'u.latest_attempt')
                ->whereNotNull('cat.value_text')
                ->where('cat.value_text', '!=', '');

            if ($market !== null) {
                $base->where('u.marketplace', $market);
            }
            if ($year !== null) {
                $base->where('p.year', $year);
            }

            if ($value === null) {
                $rows = $base
                    ->groupBy('cat.value_text')
                    ->orderByDesc(DB::raw('COUNT(*)'))
                    ->selectRaw('cat.value_text as label, COUNT(*) as rows')
                    ->limit(200)
                    ->get();
            } else {
                // Nilai dijumlahkan dengan mencocokkan (row_id, upload) yang sama.
                $rows = $base
                    ->join('upload_row_values as val', function ($join) use ($value): void {
                        $join->on('val.row_id', '=', 'cat.row_id')
                            ->on('val.upload_id', '=', 'cat.upload_id');
                    })
                    ->join('upload_columns as vc', 'vc.id', '=', 'val.column_id')
                    ->where('vc.normalized_name', $value)
                    ->whereNotNull('val.value_num')
                    ->groupBy('cat.value_text')
                    ->orderByDesc(DB::raw('SUM(val.value_num)'))
                    ->selectRaw('cat.value_text as label, COUNT(*) as rows, SUM(val.value_num) as value')
                    ->limit(200)
                    ->get();
            }
        } catch (QueryException $exception) {
            throw new RuntimeException('Rekap per customer belum dapat dihitung: '.mb_substr($exception->getMessage(), 0, 200), 0, $exception);
        }

        return $rows->map(static fn ($row): array => [
            'label' => (string) $row->label,
            'rows' => (int) $row->rows,
            'value' => isset($row->value) ? (float) $row->value : null,
        ])->all();
    }

    /**
     * Daftar nama kolom yang tersedia pada satu marketplace (opsional tahun),
     * dipakai sebagai saran pada form rekap.
     *
     * @return list<string>
     */
    public static function columns(?string $marketplace = null, ?int $year = null): array
    {
        $market = ResultStore::normalizeMarketplace($marketplace);

        try {
            $query = DB::table('upload_columns as c')
                ->join('uploads as u', 'u.upload_id', '=', 'c.upload_id')
                ->whereColumn('c.attempt', 'u.latest_attempt')
                ->distinct()
                ->orderBy('c.normalized_name')
                ->select('c.normalized_name');

            if ($market !== null) {
                $query->where('u.marketplace', $market);
            }
            if ($year !== null) {
                $query->join('report_periods as p', 'p.id', '=', 'u.period_id')->where('p.year', $year);
            }

            return $query->pluck('normalized_name')->map(static fn ($value): string => (string) $value)->all();
        } catch (QueryException $exception) {
            throw new RuntimeException('Daftar kolom belum dapat dibaca: '.mb_substr($exception->getMessage(), 0, 200), 0, $exception);
        }
    }
}
