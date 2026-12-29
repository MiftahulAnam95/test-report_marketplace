<?php

namespace App\Services\Import;

use Illuminate\Support\Facades\DB;

/**
 * Penghapusan massal per batch: memilih id baris yang cocok dengan scope
 * (maksimal $chunkSize), menghapusnya dengan satu `DELETE ... WHERE id IN
 * (...)`, lalu mengulang sampai scope kosong.
 *
 * Berbeda dengan satu DELETE raksasa, cara ini menghindari statement
 * raksasa (terutama pada tabel staging puluhan ribu baris) sekaligus tetap
 * berjalan di dalam transaksi pemanggil — hasil akhir dan atomisitasnya
 * sama, hanya dipecah menjadi beberapa statement yang lebih bersahabat
 * bagi database (terutama MySQL).
 */
trait ChunkedDeletes
{
    /**
     * @param  callable(\Illuminate\Database\Query\Builder): \Illuminate\Database\Query\Builder  $scope
     * @return int total baris terhapus
     */
    protected function deleteChunked(string $table, callable $scope, int $chunkSize = 5000): int
    {
        $deleted = 0;

        while (true) {
            $ids = $scope(DB::table($table))
                ->orderBy('id')
                ->limit($chunkSize)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted += DB::table($table)->whereIn('id', $ids)->delete();

            if (count($ids) < $chunkSize) {
                break;
            }
        }

        return $deleted;
    }
}
