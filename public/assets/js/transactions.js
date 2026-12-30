/* Modal detail transaksi (Ambil JSON /transaksi/{id} dengan header Accept: application/json) */
(function () {
  'use strict';
  var modalEl = document.getElementById('orderDetailModal');
  if (!modalEl || !window.bootstrap) return;
  var modal = new bootstrap.Modal(modalEl);
  var body = document.getElementById('orderDetailBody');
  var title = document.getElementById('odOrderNo');

  function esc(s) { var d = document.createElement('div'); d.textContent = s === null || s === undefined ? '' : String(s); return d.innerHTML; }
  function rp(n) { return 'Rp ' + Number(n || 0).toLocaleString('id-ID', { maximumFractionDigits: 0 }); }
  function num(n) { return Number(n || 0).toLocaleString('id-ID'); }
  var badge = { completed: 'ok', cancelled: 'warn', failed_delivery: 'bad', processing: 'info', unknown: 'neutral' };

  document.querySelectorAll('.js-order-detail').forEach(function (btn) {
    btn.addEventListener('click', function () {
      title.textContent = btn.getAttribute('data-order') || '';
      body.innerHTML = '<div class="skeleton mb-2" style="height:18px;width:60%"></div><div class="skeleton mb-2" style="height:14px;width:85%"></div><div class="skeleton" style="height:120px"></div>';
      modal.show();
      window.mktFetch(btn.getAttribute('data-url')).then(function (r) { return r.json(); }).then(function (d) {
        var o = d.order;
        var html = '';
        html += '<div class="d-flex flex-wrap gap-2 mb-3">';
        html += '<span class="badge-mkt ' + (badge[o.status] || 'neutral') + '">' + esc(o.status_label) + '</span>';
        html += '<span class="badge-mkt info">' + esc(o.shop || '-') + '</span>';
        html += '<span class="badge-mkt neutral">' + esc(o.buyer || 'Tanpa pembeli') + '</span>';
        html += '</div>';
        html += '<div class="row g-3 mb-3"><div class="col-md-6"><dl class="kv mb-0">';
        html += '<dt>Waktu Dibuat</dt><dd>' + esc(o.created_at || '-') + '</dd>';
        html += '<dt>No. Resi</dt><dd>' + esc(o.tracking_no || '-') + '</dd>';
        html += '<dt>Opsi Kirim</dt><dd>' + esc(o.shipping_option || '-') + '</dd>';
        html += '<dt>Pembayaran</dt><dd>' + esc(o.payment_method || '-') + '</dd></dl></div>';
        html += '<div class="col-md-6"><dl class="kv mb-0">';
        html += '<dt>Kota / Provinsi</dt><dd>' + esc((o.city || '-') + ' / ' + (o.province || '-')) + '</dd>';
        html += '<dt>Waktu Selesai</dt><dd>' + esc(o.completed_at || '-') + '</dd>';
        html += '<dt>Subtotal</dt><dd>' + rp(o.subtotal) + '</dd>';
        html += '<dt>Alasan Batal</dt><dd>' + esc(o.cancel_reason || '-') + '</dd></dl></div></div>';

        html += '<h6 class="fw-800">Item Produk</h6><div class="mb-3 table-scroll-mobile"><table class="table-mkt"><thead><tr><th>Produk</th><th>SKU</th><th>Variasi</th><th class="num">Qty</th><th class="num">Harga</th><th class="num">Subtotal</th></tr></thead><tbody>';
        (d.items || []).forEach(function (it) {
          html += '<tr><td>' + esc(it.product_name) + '</td><td class="mono small">' + esc(it.sku || '-') + '</td><td>' + esc(it.variation || '-') + '</td><td class="num">' + num(it.quantity) + '</td><td class="num">' + rp(it.price) + '</td><td class="num">' + rp(it.subtotal) + '</td></tr>';
        });
        html += '</tbody></table></div>';

        if (d.returns && d.returns.length) {
          html += '<h6 class="fw-800">Pengembalian</h6><div class="mb-3 table-scroll-mobile"><table class="table-mkt"><thead><tr><th>No. Pengembalian</th><th>Tipe</th><th>Status</th><th>Alasan</th><th class="num">Refund</th></tr></thead><tbody>';
          d.returns.forEach(function (r) {
            html += '<tr><td class="mono small">' + esc(r.return_no) + '</td><td>' + esc(r.type || '-') + '</td><td>' + esc(r.status || '-') + '</td><td>' + esc(r.reason || '-') + '</td><td class="num">' + rp(r.refund_total) + '</td></tr>';
          });
          html += '</tbody></table></div>';
        }

        if (d.financial) {
          html += '<h6 class="fw-800">Komponen Nilai</h6><dl class="kv mb-3">';
          html += '<dt>Nilai penjualan</dt><dd>' + rp(d.financial.sales_amount) + '</dd>';
          html += '<dt>Pembatalan</dt><dd>' + rp(d.financial.cancelled_amount) + '</dd>';
          html += '<dt>Refund</dt><dd>' + rp(d.financial.refund_amount) + '</dd>';
          html += '<dt>Kompensasi</dt><dd>' + rp(d.financial.compensation_amount) + '</dd>';
          html += '<dt>Nilai bersih</dt><dd><strong>' + rp(d.financial.net_amount) + '</strong></dd>';
          html += '</dl>';
        }

        html += '<h6 class="fw-800">Riwayat Status</h6><div class="table-scroll-mobile"><table class="table-mkt"><thead><tr><th>Waktu</th><th>Kejadian</th><th>Sumber</th><th>Status</th><th>Catatan</th></tr></thead><tbody>';
        (d.events || []).forEach(function (ev) {
          html += '<tr><td>' + esc(ev.at || '-') + '</td><td><span class="badge-mkt info">' + esc(ev.type) + '</span></td><td>' + esc(ev.source) + '</td><td>' + esc((ev.old || '-') + ' → ' + (ev.new || '-')) + '</td><td class="small">' + esc(ev.notes || '') + '</td></tr>';
        });
        if (!d.events || !d.events.length) html += '<tr class="empty-row"><td colspan="5">Belum ada riwayat.</td></tr>';
        html += '</tbody></table></div>';

        body.innerHTML = html;
        if (window.mktInitDataTables) window.mktInitDataTables(body);
      }).catch(function () {
        body.innerHTML = '<div class="alert-mkt bad mb-0">Gagal memuat detail transaksi.</div>';
      });
    });
  });
})();
