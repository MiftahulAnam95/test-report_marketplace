/**
 * Inisialisasi DataTables untuk semua tabel data (table-mkt).
 *
 * - Deteksi tipe khusus agar sorting benar: tanggal "15 Oct 2026 14:30"/ISO,
 *   uang "Rp 15.000", dan angka berformat "1.234".
 * - Paging otomatis hanya bila baris > 10; info & pencarian selalu tampil.
 * - Urutan awal mengikuti urutan server (order: []), klik header utk sorting.
 * - Dipanggil ulang oleh transaksi.js untuk tabel di dalam panel detail.
 */
(function () {
  'use strict';

  var MONTHS = {
    jan: 1, feb: 2, mar: 3, apr: 4, mei: 5, may: 5, jun: 6, jul: 7,
    agu: 8, aug: 8, sep: 9, okt: 10, oct: 10, nov: 11, des: 12, dec: 12
  };

  var RE_IDR = /^Rp\s?[\d.,]+$/i;
  var RE_DOTTED_INT = /^\d{1,3}(?:\.\d{3})+$/;
  var RE_PLAIN_INT = /^\d+$/;
  var RE_DMY = /^(\d{1,2})\s+([A-Za-z]{3,})\s+(\d{4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?)?$/;
  var RE_ISO = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/;

  function parseDmy(s) {
    var m = RE_DMY.exec(s);
    if (!m) return null;
    var mo = MONTHS[m[2].toLowerCase().slice(0, 3)];
    if (!mo) return null;
    return Date.UTC(+m[3], mo - 1, +m[1], +(m[4] || 0), +(m[5] || 0), +(m[6] || 0));
  }

  function parseIso(s) {
    var m = RE_ISO.exec(s);
    if (!m) return null;
    return Date.UTC(+m[1], +m[2] - 1, +m[3], +(m[4] || 0), +(m[5] || 0), +(m[6] || 0));
  }

  function registerTypes(DataTable) {
    if (window.__mktDtTypes) return;
    window.__mktDtTypes = true;

    DataTable.type('mkt-date', {
      detect: function (d) {
        if (typeof d !== 'string') return false;
        var s = d.trim();
        return (RE_DMY.test(s) || RE_ISO.test(s)) ? 'mkt-date' : false;
      },
      order: {
        pre: function (d) {
          if (typeof d !== 'string') return null;
          var s = d.trim();
          var v = parseDmy(s);
          return v !== null ? v : parseIso(s);
        }
      }
    });

    // Uang "Rp 15.000" → angka.
    DataTable.type('mkt-idr', {
      detect: function (d) {
        return (typeof d === 'string' && RE_IDR.test(d.trim())) ? 'mkt-idr' : false;
      },
      order: {
        pre: function (d) {
          if (typeof d !== 'string') return null;
          var n = parseFloat(d.replace(/[^\d.,-]/g, '').replace(/\.(?=\d{3}(\D|$))/g, '').replace(',', '.'));
          return isNaN(n) ? null : n;
        }
      }
    });

    // Angka berformat Indonesia: "1.234" (pemisah ribuan titik) & "15".
    // Dipasang sebelum deteksi numerik bawaan supaya "1.500" tidak dibaca 1.5.
    DataTable.type('mkt-int', {
      detect: function (d) {
        if (typeof d !== 'string') return false;
        var s = d.trim();
        return (RE_DOTTED_INT.test(s) || RE_PLAIN_INT.test(s)) ? 'mkt-int' : false;
      },
      order: {
        pre: function (d) {
          if (typeof d !== 'string') return null;
          var n = parseFloat(d.replace(/\./g, '').replace(',', '.'));
          return isNaN(n) ? null : n;
        }
      }
    });
  }

  var LANGUAGE = {
    search: 'Cari:',
    lengthMenu: 'Tampilkan _MENU_ data',
    info: 'Menampilkan _START_–_END_ dari _TOTAL_ data',
    infoEmpty: 'Menampilkan 0 data',
    infoFiltered: '(disaring dari _MAX_ data)',
    zeroRecords: 'Tidak ada data yang cocok',
    emptyTable: 'Tidak ada data',
    paginate: { first: '«', last: '»', next: '›', previous: '‹' }
  };

  function initTables(scope) {
    if (!window.DataTable) return;
    var root = scope && scope.querySelectorAll ? scope : document;
    var tables = root.querySelectorAll('table.table-mkt');
    Array.prototype.forEach.call(tables, function (t) {
      try {
        if (window.DataTable.isDataTable(t)) return;

        var noSort = [];
        Array.prototype.forEach.call(t.querySelectorAll('thead th'), function (th, i) {
          if (!th.textContent.trim()) noSort.push(i); // kolom aksi tanpa judul
        });
        var bodyRows = t.querySelectorAll('tbody tr');
        var rowCount = bodyRows.length;

        // Baris empty-state (satu baris berisi satu sel colspan penuh, mis.
        // "Belum ada data ...") bukan data. Lewati init agar DataTables tidak
        // membacanya sebagai baris data — jika tidak, muncul alert
        // "Requested unknown parameter" (datatables.net/tn/4) dan info
        // "Menampilkan 1 data" yang keliru. Baris empty-state tampil statis.
        if (rowCount === 1
            && bodyRows[0].children.length === 1
            && bodyRows[0].children[0].tagName === 'TD'
            && bodyRows[0].children[0].hasAttribute('colspan')) {
          return;
        }

        var scrollX = t.hasAttribute('data-dt-scroll-x');
        var pageLen = parseInt(t.getAttribute('data-dt-page-length'), 10);
        if (!pageLen || pageLen < 1) pageLen = 10;
        var menu = [10, 25, 50, 100];
        if (menu.indexOf(pageLen) === -1) menu.unshift(pageLen);

        // Select "Baris" eksternal di filter bar (data-dt-length="#id-tabel"):
        // jadi kendali jumlah baris — menu length bawaan DataTables disembunyikan.
        var extLen = t.id ? root.querySelector('select[data-dt-length="#' + t.id + '"]') : null;

        var cfg = {
          pageLength: pageLen,
          lengthMenu: menu,
          paging: rowCount > 10,
          scrollX: scrollX,
          info: true,
          searching: true,
          ordering: true,
          order: [], // pertahankan urutan server saat halaman dibuka
          autoWidth: false,
          columnDefs: [{ orderable: false, targets: noSort }],
          language: Object.assign({}, LANGUAGE)
        };

        // Override teks per tabel (opsional): info footer & label menu length.
        var infoText = t.getAttribute('data-dt-info-text');
        if (infoText) cfg.language.info = infoText;
        var lengthMenuText = t.getAttribute('data-dt-length-menu');
        if (lengthMenuText) cfg.language.lengthMenu = lengthMenuText;

        // Pencarian eksternal (data-dt-search-input="#id-input"): kotak "Cari:"
        // bawaan DataTables disembunyikan — hanya satu search bar di halaman —
        // dan input eksternal itu mengendalikan filter DataTables (info footer
        // & paginasi ikut menyesuaikan).
        var searchInputSel = t.getAttribute('data-dt-search-input');

        // Layout khusus: data-dt-footer = info + menu length di bawah, search
        // bawaan disembunyikan (pencarian lewat input filter halaman).
        var layout = {};
        if (extLen) {
          layout = { topStart: null, topEnd: 'search', bottomStart: 'info', bottomEnd: 'paging' };
        }
        if (t.hasAttribute('data-dt-footer')) {
          layout = { topStart: null, topEnd: null, bottomStart: ['info', 'pageLength'], bottomEnd: 'paging' };
        }
        if (searchInputSel) {
          layout = Object.assign({ topStart: 'pageLength', topEnd: null, bottomStart: 'info', bottomEnd: 'paging' }, layout);
        }
        if (Object.keys(layout).length > 0) cfg.layout = layout;

        var dt = new window.DataTable(t, cfg);

        if (searchInputSel) {
          var searchInput = document.querySelector(searchInputSel);
          if (searchInput) {
            searchInput.addEventListener('input', function () {
              dt.search(searchInput.value).draw();
            });
          }
        }

        if (extLen) {
          extLen.value = String(dt.page.len());
          extLen.addEventListener('change', function () {
            var n = parseInt(extLen.value, 10);
            if (n > 0) dt.page.len(n).draw('page');
          });
          dt.on('length.dt', function (ev, settings, len) {
            extLen.value = String(len);
          });
        }
      } catch (e) {
        // Satu tabel gagal tidak boleh merusak halaman lain.
        if (window.console && console.warn) console.warn('DataTables init gagal:', e);
      }
    });
  }

  window.mktInitDataTables = initTables;

  function boot() {
    if (!window.DataTable) return;
    registerTypes(window.DataTable);
    initTables(document);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
