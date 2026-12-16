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

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var btn = document.getElementById('uploadSubmit');
    var box = document.getElementById('uploadProgress');
    var bar = document.getElementById('uploadProgressBar');
    var txt = document.getElementById('uploadProgressText');
    var pctEl = document.getElementById('uploadProgressPct');
    if (window.Swal && Swal.fire) Swal.fire({ title: 'Mengunggah...', allowOutsideClick: false, didOpen: function () { Swal.showLoading(); } });
    if (box) box.classList.remove('d-none');
    if (btn) btn.disabled = true;

    var xhr = new XMLHttpRequest();
    xhr.open('POST', form.action, true);
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.upload.onprogress = function (ev) {
      if (ev.lengthComputable) {
        var p = Math.round(ev.loaded / ev.total * 100);
        if (bar) bar.style.width = p + '%';
        if (pctEl) pctEl.textContent = p + '%';
        if (txt) txt.textContent = p < 100 ? 'Mengunggah file...' : 'File terkirim, memvalidasi & membuat antrean...';
      }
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
          if (Array.isArray(v)) { if (v.length && v[0] && typeof v[0] === 'object') { flat = flat.concat(v); } else { flat = flat.concat(v); } }
          else if (typeof v === 'string') flat.push(v);
        });
        if (flat.length) msg = flat.join('\n');
      }
      if (window.Swal) Swal.fire({ icon: 'error', title: 'Upload gagal', text: msg });
      else alert(msg);
    };
    xhr.onerror = function () {
      if (window.Swal) Swal.close();
      if (btn) btn.disabled = false;
      if (window.Swal) Swal.fire({ icon: 'error', title: 'Koneksi gagal', text: 'Tidak bisa menghubungi server.' });
    };
    xhr.send(new FormData(form));
  });

  updatePreview();
})();
