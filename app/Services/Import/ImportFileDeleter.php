<?php

namespace App\Services\Import;

use App\Models\ImportFile;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Menghapus satu record import beserta staging, error, job, dan berkas fisiknya.
 *
 * Data transaksi yang sudah masuk dari file tersebut TIDAK ikut terhapus —
 * perilaku ini sama di halaman Hasil Parsing maupun Rekap Data Per File,
 * dan selalu dinyatakan eksplisit pada pesan konfirmasi/pasca-hapus.
 */
class ImportFileDeleter
{
    public function delete(ImportFile $file): void
    {
        $diskName = $file->storageDiskName();
        $storedPath = $file->stored_path;
        $id = $file->id;
        $name = $file->original_name;

        DB::transaction(function () use ($file): void {
            $file->errors()->delete();
            $file->stagingRows()->delete();
            $file->jobs()->delete();
            $file->delete();
        });

        if ($storedPath) {
            $disk = Storage::disk($diskName);
            if ($disk->exists($storedPath)) {
                $disk->delete($storedPath);
            }
        }

        ActivityLogger::log('data_change', 'Menghapus record import #'.$id.' ('.$name.'). Data transaksi tidak dihapus.', ImportFile::class, $id);
    }
}
