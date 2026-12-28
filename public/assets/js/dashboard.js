/* Grafik dashboard (Chart.js) — semua angka berasal dari query database via window.MKT_DASHBOARD */
(function () {
  'use strict';
  // Data dikirim lewat atribut data-* (tanpa inline script, agar lolos CSP script-src 'self').
  var host = document.getElementById('dashboardData');
  var D = window.MKT_DASHBOARD || null;
  if (!D && host) {
    try {
      D = {
        trend: JSON.parse(host.dataset.trend || '[]'),
        compare: JSON.parse(host.dataset.compare || 'null'),
        status: JSON.parse(host.dataset.status || '{}'),
        products: JSON.parse(host.dataset.products || '[]'),
        customers: JSON.parse(host.dataset.customers || '[]'),
        exceptions: JSON.parse(host.dataset.exceptions || '[]')
      };
    } catch (e) { D = null; }
  }
  if (!window.Chart || !D) return;
  var months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  var palette = { primary: '#0D83FD', secondary: '#007BFF', ok: '#12B76A', warn: '#F79009', bad: '#F04438', purple: '#7A5AF8', neutral: '#98A2B3' };

  var isMobile = window.innerWidth <= 760;
  Chart.defaults.font.family = "'Roboto', sans-serif";
  Chart.defaults.color = '#51617a';
  Chart.defaults.font.size = isMobile ? 10 : 11;

  function rp(n) { return 'Rp ' + Number(n || 0).toLocaleString('id-ID', { maximumFractionDigits: 0 }); }
  function num(n) { return Number(n || 0).toLocaleString('id-ID'); }
  function shortRp(n) {
    n = Number(n || 0);
    if (Math.abs(n) >= 1e9) return 'Rp ' + (n / 1e9).toLocaleString('id-ID', { maximumFractionDigits: 1 }) + ' M';
    if (Math.abs(n) >= 1e6) return 'Rp ' + (n / 1e6).toLocaleString('id-ID', { maximumFractionDigits: 1 }) + ' jt';
    if (Math.abs(n) >= 1e3) return 'Rp ' + (n / 1e3).toLocaleString('id-ID', { maximumFractionDigits: 0 }) + ' rb';
    return 'Rp ' + num(n);
  }

  function draw(id, cfg) {
    var el = document.getElementById(id);
    if (!el) return null;
    return new Chart(el, cfg);
  }

  // 1. Tren penjualan + jumlah transaksi (+ pembanding tahun sebelumnya, bila ada)
  if (document.getElementById('chartTrend')) {
    var t = D.trend || [];
    var datasets = [
      { type: 'bar', label: 'Omzet Completed (Rp)', data: t.map(function (r) { return r.omzet; }), backgroundColor: 'rgba(13,131,253,.75)', borderRadius: 6, yAxisID: 'y', maxBarThickness: 34 },
      { type: 'line', label: 'Jumlah Pesanan', data: t.map(function (r) { return r.orders; }), borderColor: palette.purple, backgroundColor: palette.purple, tension: .35, pointRadius: 3, yAxisID: 'y1' },
      { type: 'line', label: 'Completed', data: t.map(function (r) { return r.completed; }), borderColor: palette.ok, backgroundColor: palette.ok, tension: .35, pointRadius: 3, borderDash: [5, 4], yAxisID: 'y1' }
    ];
    // Perbandingan periode: omzet & jumlah pesanan tahun sebelumnya (garis putus-putus abu-abu).
    if (D.compare && Array.isArray(D.compare.previous)) {
      var prevYear = D.compare.previous_year || ((D.compare.year || 0) - 1);
      var prev = D.compare.previous;
      datasets.push({ type: 'line', label: 'Omzet ' + prevYear + ' (pembanding)', data: prev.map(function (r) { return r.omzet; }), borderColor: palette.neutral, backgroundColor: 'rgba(152,162,179,.12)', tension: .35, pointRadius: 2, borderDash: [3, 3], yAxisID: 'y', fill: false });
      datasets.push({ type: 'line', label: 'Pesanan ' + prevYear + ' (pembanding)', data: prev.map(function (r) { return r.orders; }), borderColor: 'rgba(152,162,179,.65)', backgroundColor: 'rgba(152,162,179,.65)', tension: .35, pointRadius: 2, borderDash: [3, 3], yAxisID: 'y1', fill: false });
    }
    draw('chartTrend', {
      data: {
        labels: months,
        datasets: datasets
      },
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: { legend: { position: 'bottom' }, tooltip: { callbacks: { label: function (c) { return c.dataset.label + ': ' + (c.dataset.yAxisID === 'y' ? rp(c.raw) : num(c.raw)); } } } },
        scales: {
          y: { beginAtZero: true, ticks: { callback: shortRp }, grid: { color: '#EEF1F6' } },
          y1: { beginAtZero: true, position: 'right', ticks: { callback: num }, grid: { drawOnChartArea: false } }
        }
      }
    });
  }

  // 2. Status transaksi (donut)
  if (document.getElementById('chartStatus') && D.status) {
    var s = D.status;
    var sLabels = ['Completed', 'Cancelled', 'Failed Delivery', 'Processing', 'Unknown'];
    var sKeys = ['completed', 'cancelled', 'failed_delivery', 'processing', 'unknown'];
    var sColors = [palette.ok, palette.warn, palette.bad, palette.primary, palette.neutral];
    var sValues = sKeys.map(function (k) { return s[k] || 0; });
    draw('chartStatus', {
      type: 'doughnut',
      data: { labels: sLabels, datasets: [{ data: sValues, backgroundColor: sColors, borderWidth: 2, borderColor: '#fff' }] },
      options: {
        responsive: true, maintainAspectRatio: false, cutout: '62%',
        plugins: { legend: { position: 'bottom', labels: { boxWidth: isMobile ? 10 : 14, padding: isMobile ? 8 : 10 } }, tooltip: { callbacks: { label: function (c) { var total = sValues.reduce(function (a, b) { return a + b; }, 0); return c.label + ': ' + num(c.raw) + ' (' + (total ? (c.raw / total * 100).toFixed(1).replace('.', ',') : '0') + '%)'; } } } }
      }
    });
  }

  // 3. Produk terlaris (bar horizontal)
  if (document.getElementById('chartProducts')) {
    var p = D.products || [];
    draw('chartProducts', {
      type: 'bar',
      data: {
        labels: p.map(function (r) { return r.product_name.length > 26 ? r.product_name.slice(0, 25) + '…' : r.product_name; }),
        datasets: [{ label: 'Subtotal (Rp)', data: p.map(function (r) { return r.subtotal; }), backgroundColor: 'rgba(13,131,253,.8)', borderRadius: 6 }]
      },
      options: {
        indexAxis: 'y', responsive: true, maintainAspectRatio: false,
        plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (c) { return rp(c.raw); } } } },
        scales: { x: { beginAtZero: true, ticks: { callback: shortRp }, grid: { color: '#EEF1F6' } }, y: { grid: { display: false } } }
      }
    });
  }

  // 4. Customer teratas
  if (document.getElementById('chartCustomers')) {
    var cst = D.customers || [];
    draw('chartCustomers', {
      type: 'bar',
      data: {
        labels: cst.map(function (r) { return r.buyer_username.length > 18 ? r.buyer_username.slice(0, 17) + '…' : r.buyer_username; }),
        datasets: [{ label: 'Subtotal (Rp)', data: cst.map(function (r) { return r.subtotal; }), backgroundColor: 'rgba(122,90,248,.8)', borderRadius: 6 }]
      },
      options: {
        indexAxis: 'y', responsive: true, maintainAspectRatio: false,
        plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (c) { return rp(c.raw); } } } },
        scales: { x: { beginAtZero: true, ticks: { callback: shortRp }, grid: { color: '#EEF1F6' } }, y: { grid: { display: false } } }
      }
    });
  }

  // 5. Tren retur / cancel / failed delivery
  if (document.getElementById('chartExceptions')) {
    var ex = D.exceptions || [];
    draw('chartExceptions', {
      type: 'line',
      data: {
        labels: months,
        datasets: [
          { label: 'Cancel', data: ex.map(function (r) { return r.cancelled; }), borderColor: palette.warn, backgroundColor: 'rgba(247,144,9,.12)', fill: true, tension: .35, pointRadius: 3 },
          { label: 'Failed Delivery', data: ex.map(function (r) { return r.failed_delivery; }), borderColor: palette.bad, backgroundColor: 'rgba(240,68,56,.12)', fill: true, tension: .35, pointRadius: 3 },
          { label: 'Return', data: ex.map(function (r) { return r.returns; }), borderColor: palette.purple, backgroundColor: 'rgba(122,90,248,.12)', fill: true, tension: .35, pointRadius: 3 }
        ]
      },
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: { legend: { position: 'bottom' } },
        scales: { y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: '#EEF1F6' } }, x: { grid: { display: false } } }
      }
    });
  }
})();
