<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Buffer detail row per attempt.
 *
 * Row dikumpulkan sampai BATCH_SIZE lalu ditulis dengan satu INSERT multi-row.
 * Ini menjaga parsing file besar tetap cepat tanpa memuat seluruh detail ke
 * memory.
 *
 * Selain arsip JSON di `upload_rows` (headers + values apa adanya), row
 * `kind = success` juga diproyeksikan ke:
 *   - `upload_columns`     : katalog kolom per (upload, attempt, sheet)
 *   - `upload_row_values`  : nilai tiap sel (text / angka / tanggal)
 * sehingga data bisa di-SUM / GROUP BY per kolom dan per periode laporan.
 *
 * Proyeksi dibatasi `value_projection_row_limit` (default 50.000 row per
 * upload). Di atas itu hanya arsip JSON yang ditulis, agar file raksasa tidak
 * menghasilkan jutaan baris nilai.
 */
final class RowBuffer
{
    /** Jumlah baris nilai per INSERT batch. */
    private const VALUES_BATCH = 1000;

    /** Batas digit integer yang aman untuk DECIMAL(24,6). */
    private const MAX_INTEGER_DIGITS = 17;

    /**
     * Perkiraan ukuran maksimum satu INSERT batch (byte). Baris yang sangat
     * lebar (mis. workbook dengan cell panjang) dipecah agar tidak melewati
     * `max_allowed_packet` MySQL/MariaDB.
     */
    private const MAX_STATEMENT_BYTES = 4 * 1024 * 1024;

    /** @var list<array<string,mixed>> */
    private array $rows = [];

    /** @var list<array{row_index:int,sheet:string,row_number:int,cells:list<array{text:?string,num:?string,date:?string}>}> */
    private array $pending = [];

    /** @var array<string,array{signature:string,ids:list<int>}> kolom per sheet */
    private array $columns = [];

    private int $lastRowId = 0;

    private int $pushed = 0;

    public function __construct(
        private readonly int $uploadPk,
        private readonly string $uploadId,
        private readonly string $attempt,
        private readonly string $kind,
    ) {}

    public function push(array $row): void
    {
        $headers = array_values((array) ($row['headers'] ?? []));
        $values = array_values((array) ($row['values'] ?? []));
        $sheet = mb_substr((string) ($row['sheet'] ?? ''), 0, 255);
        $rowNumber = (int) ($row['row'] ?? 0);
        $reason = (string) ($row['reason'] ?? '');

        $this->rows[] = [
            'upload_pk' => $this->uploadPk,
            'upload_id' => $this->uploadId,
            'attempt' => $this->attempt,
            'kind' => $this->kind,
            'row_number' => $rowNumber,
            'sheet' => $sheet,
            'reason_code' => $this->kind === 'failed' ? $this->reasonCode($reason) : '',
            'reason' => mb_substr($reason, 0, 512),
            'headers' => $this->encode($headers),
            'values' => $this->encode($values),
        ];

        $this->project(count($this->rows) - 1, $sheet, $rowNumber, $headers, $values);

        if (count($this->rows) >= ResultStore::BATCH_SIZE) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->rows === []) {
            return;
        }

        $rows = $this->rows;
        $pending = $this->pending;
        $this->rows = [];
        $this->pending = [];

        try {
            foreach ($this->chunkRows($rows) as [$start, $end]) {
                $chunk = array_slice($rows, $start, $end - $start + 1);

                // Kolom `row_index` pada pending mengacu ke indeks baris di $rows;
                // setelah di-slice, indeks chunk dimulai dari 0.
                $chunkPending = array_values(array_filter(
                    $pending,
                    static fn (array $item): bool => $item['row_index'] >= $start && $item['row_index'] <= $end,
                ));

                DB::table('upload_rows')->insert($chunk);

                if ($chunkPending !== []) {
                    $this->writeValues($chunkPending, count($chunk));
                }
            }
        } catch (QueryException $exception) {
            throw new RuntimeException('Gagal menyimpan detail row ke database: '.$exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Pecah baris menjadi rentang [start, end] yang muat dalam satu statement.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return list<array{0:int,1:int}>
     */
    private function chunkRows(array $rows): array
    {
        $chunks = [];
        $start = 0;
        $bytes = 0;

        foreach ($rows as $index => $row) {
            $size = strlen((string) $row['headers']) + strlen((string) $row['values']) + 256;

            if ($index > $start && $bytes + $size > self::MAX_STATEMENT_BYTES) {
                $chunks[] = [$start, $index - 1];
                $start = $index;
                $bytes = 0;
            }

            $bytes += $size;
        }

        $chunks[] = [$start, count($rows) - 1];

        return $chunks;
    }

    public function count(): int
    {
        return count($this->rows);
    }

    /**
     * Siapkan nilai sel untuk diproyeksikan (hanya row sukses & di bawah batas).
     *
     * @param  list<mixed>  $headers
     * @param  list<mixed>  $values
     */
    private function project(int $rowIndex, string $sheet, int $rowNumber, array $headers, array $values): void
    {
        $this->pushed++;

        if ($this->kind !== 'success' || $headers === []) {
            return;
        }

        if ($this->pushed > (int) uc_config('value_projection_row_limit', 50000)) {
            return;
        }

        // Katalog kolom dibuat dari header baris pertama sheet ini.
        $this->ensureColumns($sheet, $headers, $values);

        $cells = [];
        $width = max(count($headers), count($values));
        for ($position = 0; $position < $width; $position++) {
            $cells[] = self::normalize($values[$position] ?? null);
        }

        $this->pending[] = [
            'row_index' => $rowIndex,
            'sheet' => $sheet,
            'row_number' => $rowNumber,
            'cells' => $cells,
        ];
    }

    /**
     * Tulis `upload_row_values` untuk baris yang baru masuk.
     *
     * Baris `upload_rows` yang baru di-insert dibaca balik dengan filter
     * `id > $lastRowId` agar tidak bergantung pada asumsi auto-increment
     * berurutan. Nomor row unik per sheet dalam satu attempt, sehingga peta
     * (sheet, row_number) → id tidak ambigu.
     *
     * @param  list<array{row_index:int,sheet:string,row_number:int,cells:list<array{text:?string,num:?string,date:?string}>}>  $pending
     */
    private function writeValues(array $pending, int $rowCount): void
    {
        $inserted = DB::table('upload_rows')
            ->where('upload_pk', $this->uploadPk)
            ->where('upload_id', $this->uploadId)
            ->where('attempt', $this->attempt)
            ->where('kind', $this->kind)
            ->where('id', '>', $this->lastRowId)
            ->orderBy('id')
            ->limit($rowCount)
            ->get(['id', 'row_number', 'sheet']);

        if ($inserted->isEmpty()) {
            return;
        }

        $this->lastRowId = max($this->lastRowId, (int) $inserted->max('id'));

        $ids = [];
        foreach ($inserted as $row) {
            $ids[$row->sheet."\0".$row->row_number] = (int) $row->id;
        }

        $tuples = [];
        foreach ($pending as $item) {
            $rowId = $ids[$item['sheet']."\0".$item['row_number']] ?? null;
            if ($rowId === null) {
                continue;
            }

            $columnIds = $this->columns[$item['sheet']]['ids'] ?? [];

            foreach ($item['cells'] as $position => $cell) {
                if ($cell === null || ! isset($columnIds[$position])) {
                    continue;
                }

                $tuples[] = [
                    'row_id' => $rowId,
                    'column_id' => $columnIds[$position],
                    'upload_id' => $this->uploadId,
                    'attempt' => $this->attempt,
                    'value_text' => $cell['text'],
                    'value_num' => $cell['num'],
                    'value_date' => $cell['date'],
                ];
            }
        }

        foreach (array_chunk($tuples, self::VALUES_BATCH) as $chunk) {
            DB::table('upload_row_values')->insert($chunk);
        }
    }

    /**
     * Pastikan kolom untuk sheet ini sudah ada di `upload_columns`.
     *
     * @param  list<mixed>  $headers
     * @param  list<mixed>  $values
     */
    private function ensureColumns(string $sheet, array $headers, array $values): void
    {
        $signature = implode("\0", array_map(static fn ($header): string => (string) $header, $headers));

        if (isset($this->columns[$sheet]) && $this->columns[$sheet]['signature'] === $signature) {
            return;
        }

        $now = now();
        $payload = [];
        foreach ($headers as $position => $header) {
            $name = trim((string) $header);
            $payload[] = [
                'upload_id' => $this->uploadId,
                'attempt' => $this->attempt,
                'sheet' => $sheet,
                'position' => $position,
                'name' => mb_substr($name === '' ? 'Kolom '.($position + 1) : $name, 0, 255),
                'normalized_name' => self::normalizeName($name),
                'inferred_type' => self::inferType($values[$position] ?? null),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('upload_columns')->insertOrIgnore($payload);

        $ids = DB::table('upload_columns')
            ->where('upload_id', $this->uploadId)
            ->where('attempt', $this->attempt)
            ->where('sheet', $sheet)
            ->orderBy('position')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $this->columns[$sheet] = ['signature' => $signature, 'ids' => $ids];
    }

    /**
     * Normalisasi satu sel menjadi bentuk yang bisa di-query.
     *
     * @return array{text:?string,num:?string,date:?string}|null null bila sel kosong
     */
    public static function normalize(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return ['text' => $value ? 'true' : 'false', 'num' => null, 'date' => null];
        }

        if (is_int($value)) {
            $text = (string) $value;

            return ['text' => $text, 'num' => self::validNumber($text), 'date' => null];
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                return ['text' => (string) $value, 'num' => null, 'date' => null];
            }

            $text = (string) $value;

            return [
                'text' => $text,
                'num' => abs($value) < 1e17 ? self::decimal6($value) : null,
                'date' => null,
            ];
        }

        if (is_string($value)) {
            $text = trim($value);
            if ($text === '') {
                return null;
            }

            return [
                'text' => $text,
                'num' => self::numericFromString($text),
                'date' => self::dateFromString($text),
            ];
        }

        // Array/objek (mis. RichText): simpan sebagai teks JSON.
        $encoded = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);

        return ['text' => mb_substr((string) $encoded, 0, 65535), 'num' => null, 'date' => null];
    }

    /**
     * Angka dari string, mengikuti locale `upload_center.number_locale`
     * (default `id`: titik = pemisah ribuan, koma = desimal).
     */
    public static function numericFromString(string $text): ?string
    {
        $s = str_replace(["\u{00A0}", ' '], '', $text);

        // Bentuk polos: -12345 atau -12345.67 (bisa dipakai semua locale).
        if (preg_match('/^-?\d{1,17}(\.\d+)?$/', $s) === 1 && substr_count($s, '.') <= 1) {
            // "1.234" pada locale id adalah seribu dua ratus tiga puluh empat.
            if (uc_config('number_locale', 'id') === 'id' && preg_match('/^-?\d{1,3}(\.\d{3})+$/', $s) === 1) {
                return self::validNumber(str_replace('.', '', $s));
            }

            return self::validNumber($s);
        }

        // 1.234.567 → ribuan Indonesia.
        if (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $s) === 1) {
            return self::validNumber(str_replace('.', '', $s));
        }

        // 1.234,56 → ribuan titik + desimal koma.
        if (preg_match('/^-?\d{1,3}(\.\d{3})+,\d+$/', $s) === 1) {
            return self::validNumber(str_replace(',', '.', str_replace('.', '', $s)));
        }

        // 12,5 → desimal koma tanpa ribuan.
        if (preg_match('/^-?\d+,\d+$/', $s) === 1) {
            return self::validNumber(str_replace(',', '.', $s));
        }

        return null;
    }

    private static function validNumber(string $number): ?string
    {
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $number, $match) !== 1) {
            return null;
        }

        $negative = $match[1] === '-';
        $integer = ltrim($match[2], '0');
        $integer = $integer === '' ? '0' : $integer;

        if (strlen($integer) > self::MAX_INTEGER_DIGITS) {
            return null;
        }

        $fraction = rtrim($match[3] ?? '', '0');
        if (strlen($fraction) > 6) {
            // Lebih dari 6 desimal: bulatkan agar muat DECIMAL(24,6).
            $rounded = self::decimal6((float) $number);
            $negative = str_starts_with($rounded, '-');
            [$integer, $fraction] = array_pad(explode('.', ltrim($rounded, '-'), 2), 2, '');
            $fraction = rtrim($fraction, '0');
        }

        $result = $integer.($fraction === '' ? '' : '.'.$fraction);

        return $negative && $result !== '0' ? '-'.$result : $result;
    }

    /** Format angka menjadi desimal maksimal 6 angka di belakang koma. */
    private static function decimal6(float $value): string
    {
        $formatted = number_format($value, 6, '.', '');
        $formatted = rtrim(rtrim($formatted, '0'), '.');

        return $formatted === '-0' || $formatted === '' ? '0' : $formatted;
    }

    /**
     * Tanggal dari string: ISO (YYYY-MM-DD), dd/mm/yyyy, dd-mm-yyyy.
     */
    public static function dateFromString(string $text): ?string
    {
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T].*)?$/', $text, $m) === 1) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $text, $m) === 1) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        if ($year < 1900 || $year > 2200 || ! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    public static function normalizeName(string $name): string
    {
        $name = trim($name);
        $name = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);

        return (string) preg_replace('/\s+/u', ' ', $name);
    }

    /** Tebakan tipe kolom dari nilai sel pertama yang tidak kosong. */
    private static function inferType(mixed $value): ?string
    {
        $cell = self::normalize($value);
        if ($cell === null) {
            return null;
        }

        if ($cell['date'] !== null) {
            return 'date';
        }
        if ($cell['num'] !== null) {
            return str_contains($cell['num'], '.') ? 'decimal' : 'integer';
        }
        if (in_array(strtolower((string) $cell['text']), ['true', 'false'], true)) {
            return 'boolean';
        }

        return 'text';
    }

    /** Kode alasan gagal: "EMPTY_ROW: baris kosong" → "EMPTY_ROW". */
    private function reasonCode(string $reason): string
    {
        if (preg_match('/^([A-Z][A-Z0-9_]{1,31})/', $reason, $match) === 1) {
            return $match[1];
        }

        return $reason === '' ? '' : 'INVALID';
    }

    private function encode(mixed $value): string
    {
        return (string) json_encode(
            $value,
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }
}
