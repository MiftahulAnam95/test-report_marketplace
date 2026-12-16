'use strict';
/*
 * Skrip halaman sidebar: Rekap Data Per File, Rekap Data CS (per customer),
 * dan Log Aktivitas. Memakai endpoint JSON yang sama dengan dashboard
 * (?action=..., dipetakan ke /api/<action> oleh routes/web.php).
 */
(() => {
  const $ = id => document.getElementById(id);
  const el = sel => document.querySelector(sel);
  const actionRoot = el('[data-action-endpoint]');
  const actionUrl = action => `${(actionRoot?.dataset.actionEndpoint || '').replace(/\/$/, '')}/api/${action}`;
  const jsonHeaders = { Accept: 'application/json' };
  const text = (tag, value, cls = '') => { const n = document.createElement(tag); n.textContent = value ?? ''; if (cls) n.className = cls; return n; };
  const num = n => Number(n || 0).toLocaleString('id-ID', { maximumFractionDigits: 6 });
  const labels = { SUCCESS: 'Berhasil', PARTIAL: 'Sebagian', FAILED: 'Gagal', EMPTY: 'Kosong', SKIPPED: 'Dilewati', STORED: 'Tersimpan', RUNNING: 'Berjalan' };

  const fetchJson = async url => {
    const r = await fetch(url, { cache: 'no-store', headers: jsonHeaders });
    const d = await r.json().catch(() => ({ ok: false, message: 'HTTP ' + r.status }));
    if (!r.ok || !d.ok) throw Error(d.message || 'HTTP ' + r.status);
    return d;
  };

  /* ------------------------------------------------------------------ *
   * Rekap Data Per File (/rekap-file/{marketplace})
   * ------------------------------------------------------------------ */
  const filePage = $('recapFilePage');
  if (filePage) {
    const marketplace = filePage.dataset.marketplace;
    const uploadsUrl = filePage.dataset.uploadsEndpoint || '/api/uploads';
    let files = [];

    async function fillColumns() {
      const list = $('recapColumnList'); if (!list) return;
      try {
        const d = await fetchJson(actionUrl('columns') + '?' + new URLSearchParams({ marketplace }));
        list.replaceChildren(...(d.columns || []).map(c => { const o = document.createElement('option'); o.value = c; return o; }));
      } catch { /* saran kolom opsional */ }
    }

    async function runRecap() {
      const body = $('recapRows'); if (!body) return;
      const column = ($('recapColumn')?.value || '').trim();
      const year = $('recapYear')?.value || '';
      if (!column) { body.innerHTML = '<tr><td colspan="3" class="text-center text-secondary py-3">Isi nama kolom dulu.</td></tr>'; return; }
      body.innerHTML = '<tr><td colspan="3" class="text-center text-secondary py-3">Menghitung…</td></tr>';
      try {
        const d = await fetchJson(actionUrl('summary') + '?' + new URLSearchParams({ column, year, marketplace }));
        body.replaceChildren();
        if (!d.periods.length) {
          body.innerHTML = `<tr><td colspan="3" class="text-center text-secondary py-3">Tidak ada nilai angka untuk kolom itu pada ${marketplace} tahun ${year}.</td></tr>`; return;
        }
        let total = 0;
        for (const p of d.periods) {
          total += p.value;
          const tr = document.createElement('tr');
          tr.append(text('td', p.period, 'small fw-semibold'), text('td', num(p.value), 'text-end'), text('td', num(p.rows), 'text-end small text-secondary'));
          body.append(tr);
        }
        const tr = document.createElement('tr'); tr.className = 'table-light';
        tr.append(text('td', 'Total setahun', 'small fw-bold'), text('td', num(total), 'text-end fw-bold'), text('td', '', 'text-end'));
        body.append(tr);
      } catch (e) {
        body.innerHTML = `<tr><td colspan="3" class="text-center text-danger py-3">Rekap gagal: ${String(e.message || e)}</td></tr>`;
      }
    }

    async function loadFiles() {
      const body = $('fileRows'); if (!body) return;
      try {
        const period = $('filePeriod')?.value || '';
        const params = new URLSearchParams({ marketplace, limit: '100' });
        if (period) params.set('period', period);
        const d = await fetchJson(uploadsUrl + '?' + params);
        files = d.uploads || [];
        body.replaceChildren();
        if (!files.length) { body.innerHTML = '<tr><td colspan="7" class="text-center text-secondary py-4">Belum ada file tersimpan untuk marketplace ini.</td></tr>'; return; }
        for (const up of files) {
          const tr = document.createElement('tr');
          tr.append(text('td', up.created_at ? new Date(up.created_at.replace(' ', 'T')).toLocaleString('id-ID') : '—', 'small'));
          tr.append(text('td', up.period ? up.period.label : '—', 'small'));
          tr.append(text('td', up.name, 'fw-semibold'));
          tr.append(text('td', up.uploader || '—', 'small'));
          const st = text('td', '');
          const cls = up.status === 'SUCCESS' ? 'success' : up.status === 'PARTIAL' ? 'warning' : ['FAILED', 'EMPTY'].includes(up.status) ? 'danger' : 'secondary';
          st.append(text('span', labels[up.status] || up.status, 'badge text-bg-' + cls));
          tr.append(st);
          tr.append(text('td', `${num(up.success)} / ${num(up.total)}`, 'text-end small'));
          const act = text('td', '');
          if (up.attempt && (up.total || 0) > 0) {
            const btn = document.createElement('button'); btn.type = 'button'; btn.className = 'btn btn-sm btn-outline-primary'; btn.textContent = 'Lihat hasil';
            btn.onclick = () => showResult(up, btn);
            act.append(btn);
          }
          tr.append(act); body.append(tr);
        }
      } catch (e) {
        body.innerHTML = `<tr><td colspan="7" class="text-center text-danger py-4">File tidak dapat dimuat: ${String(e.message || e)}</td></tr>`;
      }
    }

    /* Detail hasil memakai komponen dashboard (app.js) bila tersedia. */
    function showResult(up) {
      if (!window.ucStored) return;
      window.ucStored.openStored(up);
      $('resultPanel')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    $('recapRun')?.addEventListener('click', runRecap);
    $('recapColumn')?.addEventListener('keydown', e => { if (e.key === 'Enter') runRecap(); });
    $('reloadFiles')?.addEventListener('click', loadFiles);
    $('filePeriod')?.addEventListener('change', loadFiles);
    fillColumns(); loadFiles();
  }

  /* ------------------------------------------------------------------ *
   * Rekap Data CS per customer (/rekap-customer/{marketplace})
   * ------------------------------------------------------------------ */
  const customerPage = $('recapCustomerPage');
  if (customerPage) {
    const marketplace = customerPage.dataset.marketplace;

    async function fillColumns() {
      const cats = $('csColumnList'), vals = $('csValueColumnList');
      if (!cats && !vals) return;
      try {
        const d = await fetchJson(actionUrl('columns') + '?' + new URLSearchParams({ marketplace }));
        const opts = (d.columns || []).map(c => { const o = document.createElement('option'); o.value = c; return o; });
        if (cats) cats.replaceChildren(...opts.map(o => o.cloneNode(true)));
        if (vals) vals.replaceChildren(...opts.map(o => o.cloneNode(true)));
      } catch { /* saran kolom opsional */ }
    }

    async function runCustomer() {
      const body = $('csRows'); if (!body) return;
      const category = ($('csColumn')?.value || '').trim();
      const value = ($('csValueColumn')?.value || '').trim();
      const year = ($('csYear')?.value || '').trim();
      if (!category) { body.innerHTML = '<tr><td colspan="3" class="text-center text-secondary py-3">Isi nama kolom CS dulu.</td></tr>'; return; }
      body.innerHTML = '<tr><td colspan="3" class="text-center text-secondary py-3">Menghitung…</td></tr>';
      const params = new URLSearchParams({ category, marketplace });
      if (value) params.set('value', value);
      if (year) params.set('year', year);
      try {
        const d = await fetchJson(actionUrl('customer') + '?' + params);
        body.replaceChildren();
        if (!d.rows.length) {
          body.innerHTML = `<tr><td colspan="3" class="text-center text-secondary py-3">Tidak ada data pada kolom <code>${category.replace(/[<>&]/g, '')}</code>${value ? ' dengan kolom nominal ' + value.replace(/[<>&]/g, '') : ''}.</td></tr>`; return;
        }
        let totalRows = 0, totalValue = 0, hasValue = false;
        for (const row of d.rows) {
          totalRows += row.rows;
          const tr = document.createElement('tr');
          tr.append(text('td', row.label, 'small fw-semibold'), text('td', num(row.rows), 'text-end'));
          if (row.value !== null && row.value !== undefined) { hasValue = true; totalValue += row.value; tr.append(text('td', num(row.value), 'text-end')); }
          else tr.append(text('td', '—', 'text-end text-secondary'));
          body.append(tr);
        }
        const tr = document.createElement('tr'); tr.className = 'table-light';
        tr.append(text('td', 'Total', 'small fw-bold'), text('td', num(totalRows), 'text-end fw-bold'));
        tr.append(text('td', hasValue ? num(totalValue) : '—', 'text-end fw-bold'));
        body.append(tr);
      } catch (e) {
        body.innerHTML = `<tr><td colspan="3" class="text-center text-danger py-3">Rekap gagal: ${String(e.message || e)}</td></tr>`;
      }
    }

    $('csRun')?.addEventListener('click', runCustomer);
    for (const id of ['csColumn', 'csValueColumn', 'csYear']) $('cs' + id.slice(2))?.addEventListener('keydown', e => { if (e.key === 'Enter') runCustomer(); });
    fillColumns();
  }

  /* ------------------------------------------------------------------ *
   * Log Aktivitas (/log-aktivitas)
   * ------------------------------------------------------------------ */
  const activityPage = $('activityPage');
  if (activityPage) {
    let busy = false;
    async function refreshLog() {
      if (busy) return; busy = true;
      try {
        const d = await fetchJson(actionUrl('logs'));
        $('log').textContent = d.log || 'Belum ada aktivitas upload.';
        $('log').scrollTop = $('log').scrollHeight;
        $('logStatus').textContent = 'Terakhir diperbarui: ' + new Date().toLocaleTimeString('id-ID');
      } catch (e) {
        $('logStatus').textContent = 'Log tidak dapat dimuat: ' + e.message;
      } finally { busy = false; }
    }
    async function loadEvents() {
      const body = $('eventRows'); if (!body) return;
      try {
        const d = await fetchJson(actionUrl('events'));
        body.replaceChildren();
        if (!(d.events || []).length) { body.innerHTML = '<tr><td colspan="5" class="text-center text-secondary py-4">Belum ada kejadian tercatat.</td></tr>'; return; }
        for (const ev of d.events) {
          const tr = document.createElement('tr');
          tr.append(text('td', ev.created_at ? new Date(ev.created_at.replace(' ', 'T')).toLocaleString('id-ID') : '—', 'small'));
          const lvl = text('td', ''); lvl.append(text('span', ev.level, 'badge text-bg-' + (ev.level === 'ERROR' ? 'danger' : ev.level === 'WARN' ? 'warning' : 'secondary')));
          tr.append(lvl);
          tr.append(text('td', ev.event, 'small fw-semibold'));
          tr.append(text('td', ev.upload_id ? ev.upload_id.slice(0, 8) + '…' : '—', 'small text-secondary'));
          tr.append(text('td', ev.message, 'small'));
          body.append(tr);
        }
      } catch (e) {
        body.innerHTML = `<tr><td colspan="5" class="text-center text-danger py-4">Jejak audit tidak dapat dimuat: ${String(e.message || e)}</td></tr>`;
      }
    }
    $('refresh')?.addEventListener('click', refreshLog);
    $('reloadEvents')?.addEventListener('click', loadEvents);
    refreshLog(); setInterval(refreshLog, 5000); loadEvents();
  }
})();
