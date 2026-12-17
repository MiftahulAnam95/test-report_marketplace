/* Form Upload File: preview nama standar, validasi klien ringan, unggah dengan progress nyata (XHR) */
(function () {
  'use strict';
  var form = document.getElementById('uploadForm');
  if (!form) return;
  var cfg = window.MKT_IMPORT_FORM || {
    prefixes: JSON.parse(form.dataset.prefixes || '{}'),
    maxBytes: Number(form.dataset.maxBytes || 0),
    allowed: JSON.parse(form.dataset.allowed || '[]')
  };
  var typeSel = document.getElementById('file_type');
  var startEl = document.getElementById('period_start');
  var endEl = document.getElementById('period_end');
  var fileEl = document.getElementById('file');
  var preview = document.getElementById('stdNamePreview');

  function pad(n) { return String(n).padStart(2, '0'); }
  function compact(d) { return d ? d.replace(/-/g, '') : 'YYYYMMDD'; }
  function updatePreview() {
    if (!preview) return;
    var prefix = (cfg.prefixes && typeSel && cfg.prefixes[typeSel.value]) || 'nama_file';
    var ext = (fileEl && fileEl.files && fileEl.files[0]) ? (fileEl.files[0].name.split('.').pop().toLowerCase()) : 'xlsx';
    preview.textContent = prefix + '_' + compact(startEl && startEl.value) + '_' + compact(endEl && endEl.value) + '.' + ext;
  }
  [typeSel, startEl, endEl, fileEl].forEach(function (el) { if (el) el.addEventListener('change', updatePreview); });

  fileEl && fileEl.addEventListener('change', function () {
    var f = fileEl.files && fileEl.files[0];
    if (!f) return;
    var ext = f.name.split('.').pop().toLowerCase();
    if (cfg.allowed && cfg.allowed.indexOf(ext) === -1) {
      if (window.Swal) Swal.fire({ icon: 'error', title: 'Ekstensi tidak didukung', text: 'Gunakan file: ' + cfg.allowed.join(', ').toUpperCase() });
      fileEl.value = '';
      return;
    }
    if (cfg.maxBytes && f.size > cfg.maxBytes) {
      if (window.Swal) Swal.fire({ icon: 'error', title: 'File terlalu besar', text: 'Maksimal ' + (cfg.maxBytes / 1048576).toFixed(0) + ' MB.' });
      fileEl.value = '';
      return;
    }
  });

  function fileSize(bytes) {
    if (bytes >= 1048576) return (bytes / 1048576).toFixed(2).replace('.', ',') + ' MB';
    return Math.max(1, Math.round(bytes / 1024)) + ' KB';
  }

  // Isi modal SweetAlert2 "Mengunggah...": teks status + progress bar + persentase.
  var MODAL_HTML =
    '<div class="text-start">' +
      '<div class="small-mkt text-muted-mkt mb-1" id="swalUploadText" style="min-height:1.2em">Menyiapkan file...</div>' +
      '<div class="progress-mkt" id="swalUploadWrap"><span id="swalUploadBar" style="width:0%"></span></div>' +
      '<div class="swal-upload-pct" id="swalUploadPct">0%</div>' +
    '</div>';

  // Status terakhir agar didOpen tidak menimpa progress yang sudah berjalan.
  var lastState = { pct: 0, text: 'Menyiapkan file...', ind: false };

  /**
   * Perbarui progress di modal SweetAlert2 dan kotak progress halaman sekaligus.
   * pct 0-100; indeterminate = fase menunggu server (validasi header / antrean).
   */
  function setProgress(pct, text, indeterminate) {
    pct = Math.max(0, Math.min(100, Math.round(pct || 0)));
    lastState = { pct: pct, text: text || lastState.text, ind: !!indeterminate };
    var swWrap = document.getElementById('swalUploadWrap');
    var swBar = document.getElementById('swalUploadBar');
    var swTxt = document.getElementById('swalUploadText');
    var swPct = document.getElementById('swalUploadPct');
    if (swWrap) swWrap.classList.toggle('is-indeterminate', !!indeterminate);
    if (swBar) swBar.style.width = pct + '%';
    if (swTxt && text) swTxt.textContent = text;
    if (swPct) swPct.textContent = indeterminate ? 'Memproses...' : pct + '%';

    var bar = document.getElementById('uploadProgressBar');
    var txt = document.getElementById('uploadProgressText');
    var pctEl = document.getElementById('uploadProgressPct');
    if (bar) {
      bar.style.width = pct + '%';
      if (bar.parentElement) bar.parentElement.classList.toggle('is-indeterminate', !!indeterminate);
    }
    if (txt && text) txt.textContent = text;
    if (pctEl) pctEl.textContent = indeterminate ? '' : pct + '%';
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    lastState = { pct: 0, text: 'Menyiapkan file...', ind: false };
    var btn = document.getElementById('uploadSubmit');
    var box = document.getElementById('uploadProgress');
    if (window.Swal && Swal.fire) {
      Swal.fire({
        title: 'Mengunggah...',
        html: MODAL_HTML,
        allowOutsideClick: false,
        allowEscapeKey: false,
        showConfirmButton: false,
        didOpen: function () { setProgress(lastState.pct, lastState.text, lastState.ind); }
      });
    }
    if (box) box.classList.remove('d-none');
    if (btn) btn.disabled = true;

    var xhr = new XMLHttpRequest();
    xhr.open('POST', form.action, true);
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.upload.onprogress = function (ev) {
      if (!ev.lengthComputable) return;
      var p = ev.total > 0 ? ev.loaded / ev.total * 100 : 0;
      if (p >= 100) return; // tahap berikutnya diatur xhr.upload.onload
      setProgress(p, 'Mengunggah file... ' + fileSize(ev.loaded) + ' / ' + fileSize(ev.total), false);
    };
    xhr.upload.onload = function () {
      // File sudah terkirim; server memvalidasi header & membuat antrean.
      // Indeterminate karena durasinya tergantung isi file / mode antrean.
      setProgress(100, 'File terkirim, memvalidasi & membuat antrean...', true);
    };
    xhr.onload = function () {
      var res = null;
      try { res = JSON.parse(xhr.responseText); } catch (err) {}
      if (window.Swal) Swal.close();
      if (xhr.status === 200 || xhr.status === 201 || xhr.status === 302) {
        if (res && res.redirect) { window.location.href = res.redirect; return; }
        form.submit(); return;
      }
      if (btn) btn.disabled = false;
      if (box) box.classList.add('d-none');
      var msg = 'Upload gagal.';
      if (res && res.message) msg = res.message;
      if (res && res.errors) {
        var flat = [];
        Object.keys(res.errors).forEach(function (k) {
          var v = res.errors[k];
          if (Array.isArray(v)) flat = flat.concat(v);
          else if (typeof v === 'string') flat.push(v);
        });
        if (flat.length) msg = flat.join('\n');
      }
      if (xhr.status === 413) msg = 'Ukuran file melebihi batas server (upload_max_filesize / post_max_size). Naikkan di php.ini lalu restart web server.';
      else if (xhr.status === 419) msg = 'Sesi formulir kedaluwarsa. Muat ulang halaman lalu unggah lagi.';
      if (window.Swal) Swal.fire({ icon: 'error', title: 'Upload gagal', text: msg });
      else alert(msg);
    };
    xhr.onerror = function () {
      if (window.Swal) Swal.close();
      if (btn) btn.disabled = false;
      if (box) box.classList.add('d-none');
      if (window.Swal) Swal.fire({ icon: 'error', title: 'Koneksi gagal', text: 'Tidak bisa menghubungi server.' });
    };
    xhr.send(new FormData(form));
  });

  updatePreview();
})();
