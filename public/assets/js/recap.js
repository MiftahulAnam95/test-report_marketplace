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
    const marketplace = filePage.dataset.marketplace || '';
    const marketLabels = (window.ucMarketplaceLabels || { bertamed: 'Bertamed', saimed: 'Saimed' });

    /* "Lihat hasil": buka detail row lewat komponen dashboard (app.js). */
    document.querySelectorAll('.js-open-result').forEach(btn => {
      btn.addEventListener('click', () => {
        const up = {
          id: btn.dataset.id,
          name: btn.dataset.name || 'file',
          status: btn.dataset.status || 'SUCCESS',
          total: Number(btn.dataset.total || 0),
          success: Number(btn.dataset.success || 0),
          failed: Number(btn.dataset.failed || 0),
          attempt: btn.dataset.attempt || null,
          marketplace: btn.dataset.marketplace || null,
        };
        const panel = $('resultPanel');
        if (panel) panel.hidden = false;
        if ($('resultFileTitle')) $('resultFileTitle').textContent = up.name;
        if (window.ucStored) {
          window.ucStored.openStored(up);
        } else {
          const status = $('resultStatus');
          if (status) status.textContent = 'Komponen hasil parsing tidak tersedia di halaman ini.';
        }
        panel?.scrollIntoView({ behavior: 'smooth', block: 'start' });
      });
    });

    /* Pencarian cepat nama file / pengunggah pada tabel periode terpilih. */
    const search = $('fileSearch');
    if (search) {
      const rows = [...document.querySelectorAll('#periodFiles tbody tr')];
      const note = $('fileListNote');
      const apply = () => {
        const q = search.value.trim().toLowerCase();
        let shown = 0;
        for (const tr of rows) {
          const hay = `${tr.dataset.fileName || ''} ${tr.dataset.uploader || ''}`;
          const match = !q || hay.includes(q);
          tr.hidden = !match;
          if (match) shown++;
        }
        if (note) {
          const total = rows.length;
          note.textContent = q
            ? `Menampilkan ${shown} dari ${total} file yang cocok dengan "${search.value.trim()}".`
            : `Menampilkan ${total} file. Klik Lihat hasil untuk membuka detail per row dari database.`;
        }
      };
      search.addEventListener('input', apply);
      if (search.value.trim()) apply();
    }

    /* Tab marketplace: tombol kiri/kanan menggeser track bulan. */
    const track = $('monthTrack');
    if (track) {
      const active = track.querySelector('.rf-month.is-active');
      if (active && typeof active.scrollIntoView === 'function') {
        active.scrollIntoView({ block: 'nearest', inline: 'center' });
      }
    }
  }

  /* ------------------------------------------------------------------ *
   * Rekap Data CS per customer (/rekap-customer/{marketplace})
   * ------------------------------------------------------------------ */
  const customerPage = $('recapCustomerPage');
  if (customerPage) {
    const marketplace = customerPage.dataset.marketplace || '';

    async function fillColumns() {
      const cats = $('csColumnList'), vals = $('csValueColumnList');
      if (!cats && !vals) return;
      try {
        const params = new URLSearchParams();
        if (marketplace) params.set('marketplace', marketplace);
        const d = await fetchJson(actionUrl('columns') + (params.toString() ? '?' + params : ''));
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
      const params = new URLSearchParams({ category });
      if (marketplace) params.set('marketplace', marketplace);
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
    for (const id of ['csColumn', 'csValueColumn', 'csYear']) $(id)?.addEventListener('keydown', e => { if (e.key === 'Enter') runCustomer(); });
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
