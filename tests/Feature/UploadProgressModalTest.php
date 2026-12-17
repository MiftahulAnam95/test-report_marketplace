<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Modal SweetAlert2 "Mengunggah..." di halaman Upload File harus memuat
 * progress bar nyata (xhr.upload.onprogress) + fase indeterminate saat
 * server memvalidasi/membuat antrean.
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

    public function test_css_menyediakan_gaya_progress_modal_dan_indeterminate(): void
    {
        $css = (string) file_get_contents(public_path('assets/css/app.css'));

        $this->assertStringContainsString('.swal2-popup .progress-mkt { height: 12px; margin-top: 6px; }', $css);
        $this->assertStringContainsString('.swal-upload-pct', $css);
        $this->assertMatchesRegularExpression('/\.progress-mkt\.is-indeterminate > span \{[^}]*animation: indet/', $css);
    }
}
