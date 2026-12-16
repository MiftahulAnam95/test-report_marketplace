/* Polling progress nyata halaman detail import (server: processed_rows / total_rows) */
(function () {
  'use strict';
  var panel = document.getElementById('importProgressPanel');
  if (!panel) return;
  if (panel.getAttribute('data-finished') === '1') return;
  var url = panel.getAttribute('data-progress-url');
  var bar = document.getElementById('progressBar');
  var barWrap = document.getElementById('progressBarWrap');
  var detail = document.getElementById('progressDetailText');
  var pctText = document.getElementById('progressPctText');
  var statusText = document.getElementById('progressStatusText');
  var live = document.getElementById('liveBadge');
  var timer = null;
  var failures = 0;

  function fmt(n) { return Number(n || 0).toLocaleString('id-ID'); }
  function setText(id, val) { var el = document.getElementById(id); if (el) el.textContent = fmt(val); }

  function poll() {
    window.mktFetch(url).then(function (r) { return r.json(); }).then(function (d) {
      failures = 0;
      setText('statTotal', d.total_rows);
      setText('statProcessed', d.processed_rows);
      setText('statSuccess', d.success_rows);
      setText('statFailed', d.failed_rows);
      setText('statNew', d.new_rows);
      setText('statUpdated', d.updated_rows);
      setText('statUnchanged', d.unchanged_rows);
      if (statusText) statusText.textContent = d.status_label + (d.status === 'failed' && d.parse_error ? ' — ' + d.parse_error : '');
      if (d.percent === null) {
        if (barWrap) barWrap.classList.add('is-indeterminate');
        if (detail) {
          detail.textContent = d.status === 'queued' ? 'Menunggu antrean worker...' : 'Membaca dan memvalidasi file... (' + fmt(d.total_rows) + ' baris ditemukan)';
        }
        if (pctText) pctText.textContent = d.chunks_total ? '(' + d.chunks_done + '/' + d.chunks_total + ' chunk)' : '';
      } else {
        if (barWrap) barWrap.classList.remove('is-indeterminate');
        if (bar) bar.style.width = d.percent + '%';
          if (pctText) pctText.textContent = d.percent + '%';
        if (detail) {
          var etaText = '';
          if (d.eta_seconds !== null && typeof d.eta_seconds !== 'undefined' && d.eta_seconds > 0) {
            var mm = Math.floor(d.eta_seconds / 60), ss = d.eta_seconds % 60;
            etaText = ' · estimasi sisa ' + (mm > 0 ? mm + ' mnt ' : '') + ss + ' dtk';
          }
          detail.textContent = d.percent + '% — ' + fmt(d.processed_rows) + ' dari ' + fmt(d.total_rows) + ' baris diproses (' + d.chunks_done + '/' + d.chunks_total + ' chunk selesai)' + etaText;
        }
      }
      if (d.finished) {
        if (live) live.remove();
        // Muat ulang halaman agar tabel job/error terbaru tampil.
        window.location.reload();
        return;
      }
      timer = setTimeout(poll, 1500);
    }).catch(function () {
      failures++;
      timer = setTimeout(poll, failures > 5 ? 5000 : 2500);
    });
  }
  timer = setTimeout(poll, 800);
})();
