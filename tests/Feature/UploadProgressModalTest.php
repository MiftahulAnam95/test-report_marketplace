<?php

namespace Tests\Feature;

use App\Models\ImportFile;
use App\Models\User;
use Tests\TestCase;

/**
 * Modal SweetAlert2 "Mengunggah..." di halaman Upload File harus memuat
 * progress bar nyata (xhr.upload.onprogress) + progres pemrosesan nyata
 * (stream NDJSON X-Upload-Progress pada queue sync, polling /progress pada
 * antrean database) sehingga pengguna selalu melihat angka, bukan gantung.
 */
class UploadProgressModalTest extends TestCase
{
    public function test_halaman_upload_memuat_form_dan_script_progress(): void
    {
        $this->seedBertamed();
        $html = $this->get('/upload')->assertOk()->getContent();

        $this->assertStringContainsString('id="uploadForm"', $html);
        $this->assertStringContainsString('id="uploadSubmit"', $html);
        $this->assertStringContainsString('assets/js/import.js', $html);
        $this->assertStringContainsString('sweetalert2.all.min.js', $html);
        // Progress bar hanya di modal SweetAlert2 — tidak ada box progress di halaman + tanpa inline script/onclick.
        $this->assertStringNotContainsString('id="uploadProgress"', $html);
        $this->assertStringNotContainsString('onclick=', $html);
    }

    public function test_script_upload_menampilkan_progress_bar_di_sweetalert2(): void
    {
        $js = (string) file_get_contents(public_path('assets/js/import.js'));

        // Modal SweetAlert2 berisi elemen progress bar + persentase + teks status.
        $this->assertStringContainsString("title: 'Mengunggah...'", $js);
        $this->assertStringContainsString('html: MODAL_HTML', $js);
        $this->assertStringContainsString('id="swalUploadText"', $js);
        $this->assertStringContainsString('id="swalUploadWrap"', $js);
        $this->assertStringContainsString('class="progress-mkt"', $js);
        $this->assertStringContainsString('id="swalUploadBar"', $js);
        $this->assertStringContainsString('id="swalUploadPct"', $js);

        // Progress nyata dari event upload XHR + fase server (indeterminate).
        $this->assertStringContainsString('xhr.upload.onprogress', $js);
        $this->assertStringContainsString('ev.loaded / ev.total * 100', $js);
        $this->assertStringContainsString('xhr.upload.onload', $js);
        $this->assertStringContainsString('memvalidasi & membuat antrean', $js);
        $this->assertStringContainsString("setProgress(100, 'File terkirim", $js);
        $this->assertStringContainsString('classList.toggle(\'is-indeterminate\'', $js);

        // Fungsi setProgress memperbarui elemen modal saja (tidak ada referensi ke progress bar halaman).
        $this->assertStringContainsString("getElementById('swalUploadBar')", $js);
        $this->assertStringNotContainsString("getElementById('uploadProgress", $js);
        $this->assertStringContainsString("swPct.textContent = indeterminate ? 'Memproses...' : pct + '%'", $js);

        // Tidak ada template/perpindahan role yang memblokir; tombol tidak terkunci saat sukses.
        $this->assertStringContainsString('allowOutsideClick: false', $js);
        $this->assertStringContainsString('showConfirmButton: false', $js);
    }

    public function test_script_meminta_stream_dan_polling_progres_nyata(): void
    {
        $js = (string) file_get_contents(public_path('assets/js/import.js'));

        // Header permintaan stream + parser baris NDJSON (start/progress/done).
        $this->assertStringContainsString("setRequestHeader('X-Upload-Progress', '1')", $js);
        $this->assertStringContainsString('xhr.onprogress', $js);
        $this->assertStringContainsString("p.type === 'start'", $js);
        $this->assertStringContainsString("p.type === 'progress'", $js);
        $this->assertStringContainsString("p.type === 'done'", $js);

        // Angka nyata: baris diproses + ETA, dan polling fallback antrean database.
        $this->assertStringContainsString('eta_seconds', $js);
        $this->assertStringContainsString("toLocaleString('id-ID')", $js);
        $this->assertStringContainsString('startPolling', $js);
        $this->assertStringContainsString('/progress', $js);
        $this->assertStringContainsString('applyProgress', $js);
    }

    public function test_upload_header_stream_menghasilkan_ndjson_progres_nyata(): void
    {
        $this->seedBertamed();
        $admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin@example.test');
        $upload = $this->makeXlsx($this->orderAllHeaders(), [$this->orderRow('S1')], 'Order.all.stream.xlsx');

        $response = $this->actingAs($admin)->post('/upload', [
            'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all',
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
            'file' => $upload,
        ], ['Accept' => 'application/json', 'X-Upload-Progress' => '1']);

        $response->assertOk();
        $lines = array_values(array_filter(array_map('trim', explode("\n", $response->streamedContent())), 'strlen'));
        $this->assertGreaterThanOrEqual(2, count($lines), 'minimal baris start + done');

        $first = json_decode($lines[0], true);
        $this->assertSame('start', $first['type'] ?? null);
        $this->assertArrayHasKey('redirect', $first);
        $this->assertArrayHasKey('progress', $first);

        $last = json_decode($lines[count($lines) - 1], true);
        $this->assertSame('done', $last['type'] ?? null);
        $this->assertTrue($last['finished'] ?? false);
        $this->assertSame(100, $last['percent']);

        $progress = [];
        foreach ($lines as $line) {
            $p = json_decode($line, true);
            if (($p['type'] ?? '') === 'progress') {
                $progress[] = $p;
            }
        }
        $this->assertNotEmpty($progress, 'harus ada baris progres nyata selama parsing');
        foreach (['percent', 'total_rows', 'processed_rows', 'eta_seconds', 'status_label'] as $key) {
            $this->assertArrayHasKey($key, $progress[0], 'kunci progres '.$key);
        }
        $this->assertSame(ImportFile::STATUS_COMPLETED, ImportFile::findOrFail($first['id'])->status);
    }

    public function test_css_menyediakan_gaya_progress_modal_dan_indeterminate(): void
    {
        $css = (string) file_get_contents(public_path('assets/css/app.css'));

        $this->assertStringContainsString('.swal2-popup .progress-mkt { height: 12px; margin-top: 6px; }', $css);
        $this->assertStringContainsString('.swal-upload-pct', $css);
        $this->assertMatchesRegularExpression('/\.progress-mkt\.is-indeterminate > span \{[^}]*animation: indet/', $css);
    }
}
