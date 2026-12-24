/* Form Upload File: preview nama standar, validasi klien ringan, unggah dengan
 * progress nyata (XHR) + progres pemrosesan nyata di popup: stream NDJSON pada
 * antrean sync (X-Upload-Progress) atau polling /progress pada antrean database.
 * Pengguna selalu melihat angka (persentase, baris, ETA) — bukan layar gantung. */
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
   * Perbarui progress di modal SweetAlert2.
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
  }

  // --- Progres pemrosesan: angka nyata (bukan layar gantung) -----------------
  var gotStart = false, gotDone = false, redirectUrl = null, streamBuf = '';

  function fmtRows(n) { return Number(n || 0).toLocaleString('id-ID'); }
  function fmtEta(sec) {
    if (sec === null || sec === undefined || sec <= 0) return '';
    if (sec < 60) return '± ' + Math.ceil(sec) + ' detik';
    return '± ' + Math.ceil(sec / 60) + ' menit';
  }

  /** Terapkan payload progres nyata (baris stream maupun hasil polling). */
  function applyProgress(p) {
    if (!p) return;
    var hasPct = !(p.percent === null || p.percent === undefined);
    var pct = hasPct ? p.percent : 0;
    var text;
    if (!hasPct) {
      text = 'Membaca isi file...';
    } else {
      text = 'Memproses ' + fmtRows(p.processed_rows) + ' / ' + fmtRows(p.total_rows) + ' baris';
      var eta = fmtEta(p.eta_seconds);
      if (eta) text += ' · sisa ' + eta;
    }
    setProgress(pct, text, !hasPct);
  }

  /** Proses satu baris NDJSON dari respons stream (start/progress/done). */
  function handleStreamLine(line) {
    line = (line || '').trim();
    if (!line) return;
    var p;
    try { p = JSON.parse(line); } catch (e) { return; }
    if (p.type === 'start') {
      gotStart = true;
      if (p.redirect) redirectUrl = p.redirect;
      setProgress(0, 'File diterima server, memproses...', true);
    } else if (p.type === 'progress') {
      applyProgress(p);
      if (p.finished) gotDone = true;
    } else if (p.type === 'done') {
      gotDone = true;
      if (p.redirect) redirectUrl = p.redirect;
      setProgress(100, 'Selesai — membuka halaman hasil...', false);
    }
  }

  /** Mode antrean database: POST cepat, lalu polling /progress nyata per detik. */
  function startPolling(payload) {
    var target = payload.redirect;
    var url = payload.progress || ('/hasil-parsing/' + payload.id + '/progress');
    var misses = 0;
    var timer = setInterval(function () {
      fetch(url, {
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin'
      })
        .then(function (r) { if (!r.ok) throw new Error('http ' + r.status); return r.json(); })
        .then(function (p) {
          misses = 0;
          applyProgress(p);
          if (p.finished) {
            clearInterval(timer);
            setProgress(100, 'Selesai — membuka halaman hasil...', false);
            setTimeout(function () { window.location.href = target; }, 400);
          }
        })
        .catch(function () {
          // Gagal beberapa kali berturut-turut → serahkan ke halaman detail.
          if (++misses >= 5) { clearInterval(timer); window.location.href = target; }
        });
    }, 1000);
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    lastState = { pct: 0, text: 'Menyiapkan file...', ind: false };
    gotStart = false; gotDone = false; redirectUrl = null; streamBuf = '';
    var btn = document.getElementById('uploadSubmit');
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
    if (btn) btn.disabled = true;

    var xhr = new XMLHttpRequest();
    xhr.open('POST', form.action, true);
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    // Minta server mengirim progres pemrosesan sebagai stream NDJSON (queue sync).
    xhr.setRequestHeader('X-Upload-Progress', '1');
    xhr.upload.onprogress = function (ev) {
      if (!ev.lengthComputable) return;
      var p = ev.total > 0 ? ev.loaded / ev.total * 100 : 0;
      if (p >= 100) return; // tahap berikutnya diatur xhr.upload.onload
      setProgress(p, 'Mengunggah file... ' + fileSize(ev.loaded) + ' / ' + fileSize(ev.total), false);
    };
    xhr.upload.onload = function () {
      // File sudah terkirim; server memvalidasi header & membuat record.
      // Indeterminate singkat sampai baris progres pertama tiba.
      setProgress(100, 'File terkirim, memvalidasi & membuat antrean...', true);
    };
    // Respons (setelah byte terkirim): baris NDJSON progres nyata per tahap.
    xhr.onprogress = function () {
      var resp = xhr.responseText || '';
      var idx;
      while ((idx = resp.indexOf('\n')) !== -1) {
        handleStreamLine(resp.slice(0, idx));
        resp = resp.slice(idx + 1);
      }
      streamBuf = resp;
    };
    xhr.onload = function () {
      if (streamBuf) { handleStreamLine(streamBuf); streamBuf = ''; }
      var res = null;
      try { res = JSON.parse(xhr.responseText); } catch (err) {}
      if (xhr.status === 200 || xhr.status === 201 || xhr.status === 302) {
        if (gotDone) {
          if (window.Swal) Swal.close();
          window.location.href = redirectUrl || (res && res.redirect) || '/hasil-parsing';
          return;
        }
        if (res && res.id && res.redirect) {
          // Antrean database: POST cepat → polling progres nyata di popup.
          startPolling(res);
          return;
        }
        if (gotStart && redirectUrl) {
          // Stream terputus di tengah jalan → buka halaman detail (status tampil di sana).
          if (window.Swal) Swal.close();
          window.location.href = redirectUrl;
          return;
        }
        if (window.Swal) Swal.close();
        if (res && res.redirect) { window.location.href = res.redirect; return; }
        form.submit();
        return;
      }
      if (window.Swal) Swal.close();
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
      if (window.Swal) Swal.fire({ icon: 'error', title: 'Koneksi gagal', text: 'Tidak bisa menghubungi server.' });
    };
    xhr.send(new FormData(form));
  });

  updatePreview();
})();
