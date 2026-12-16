<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Query rekap lintas periode dari proyeksi nilai sel.
 *
 * Contoh: total kolom "Total Penjualan" per bulan laporan —
 *   ReportQuery::sumByPeriod('total penjualan', 2026)
 * menghasilkan [['period' => 'Januari 2026', 'value' => 1234.5, 'rows' => 7000], ...]
 *
 * Hanya berjalan untuk nilai yang diproyeksikan (row sukses, di bawah
 * `value_projection_row_limit`). Nilai teks/di atas batas tidak ikut dihitung.
 */
final class ReportQuery
{
    /**
     * Jumlah sebuah kolom numerik per periode laporan pada satu tahun.
     *
     * @return list<array{year:int,month:int,period:string,value:float,rows:int}>
     */
    public static function sumByPeriod(string $column, int $year): array
    {
        try {
            $rows = DB::table('upload_row_values as v')
                ->join('upload_columns as c', 'c.id', '=', 'v.column_id')
                ->join('uploads as u', 'u.upload_id', '=', 'v.upload_id')
                ->join('report_periods as p', 'p.id', '=', 'u.period_id')
                ->where('c.normalized_name', RowBuffer::normalizeName($column))
                ->where('v.attempt', DB::raw('u.latest_attempt'))
                ->whereNotNull('v.value_num')
                ->where('p.year', $year)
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
}
