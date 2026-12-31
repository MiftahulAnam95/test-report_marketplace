/* Marketplace Sales Management System — skrip global */
(function () {
  'use strict';

  // Sidebar mobile: drawer (<=1024px) + backdrop; backdrop, tautan nav,
  // tombol Escape, dan klik di luar drawer menutupnya.
  var toggle = document.getElementById('sidebarToggle');
  var sidebar = document.getElementById('appSidebar');
  var backdrop = document.getElementById('sidebarBackdrop');
  if (toggle && sidebar) {
    var setSidebarOpen = function (open) {
      sidebar.classList.toggle('is-open', open);
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (backdrop) backdrop.classList.toggle('is-visible', open);
      document.body.classList.toggle('sidebar-open', open);
    };
    var sidebarIsOpen = function () { return sidebar.classList.contains('is-open'); };
    toggle.addEventListener('click', function () { setSidebarOpen(!sidebarIsOpen()); });
    if (backdrop) {
      backdrop.addEventListener('click', function () { setSidebarOpen(false); });
    }
    document.addEventListener('click', function (e) {
      if (window.innerWidth <= 1024 && sidebarIsOpen() && !sidebar.contains(e.target) && e.target !== toggle && !(backdrop && e.target === backdrop)) {
        setSidebarOpen(false);
      }
    });
    // Hanya tautan navigasi (<a>) yang menutup drawer. Tombol grup dropdown
    // (.app-nav-group-btn, juga berkelas .app-nav-link tetapi berupa <button>)
    // dikecualikan agar submenu tetap bisa dibuka di mobile.
    sidebar.querySelectorAll('a.app-nav-link, .app-nav-sub-link').forEach(function (link) {
      link.addEventListener('click', function () {
        if (window.innerWidth <= 1024) setSidebarOpen(false);
      });
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && sidebarIsOpen()) setSidebarOpen(false);
    });
  }

  // Buka/tutup submenu grup sidebar (Rekap data per file / per Customer)
  document.querySelectorAll('[data-nav-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var open = btn.getAttribute('aria-expanded') === 'true';
      btn.setAttribute('aria-expanded', open ? 'false' : 'true');
      var sub = document.getElementById(btn.getAttribute('aria-controls') || '');
      if (sub) sub.classList.toggle('is-open', !open);
    });
  });

  // Sidebar desktop dapat ditutup (toggle di sidebar-head, state di localStorage).
  // Saat tertutup: nav jadi ikon saja dan logo utama berganti ke logo-icon.png.
  var shell = document.querySelector('.app-shell');
  var SIDEBAR_KEY = 'msm-sidebar-collapsed';
  var applyCollapsed = function (collapsed, persist) {
    if (!shell) return;
    shell.classList.toggle('sidebar-collapsed', collapsed);
    document.querySelectorAll('[data-sidebar-collapse]').forEach(function (b) {
      b.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
      b.setAttribute('aria-label', collapsed ? 'Buka sidebar' : 'Tutup sidebar');
      b.setAttribute('title', collapsed ? 'Buka sidebar' : 'Tutup sidebar');
    });
    if (persist) {
      try { localStorage.setItem(SIDEBAR_KEY, collapsed ? '1' : '0'); } catch (e) { /* noop */ }
    }
  };
  if (shell && document.querySelector('[data-sidebar-collapse]')) {
    var initialCollapsed = false;
    try { initialCollapsed = localStorage.getItem(SIDEBAR_KEY) === '1'; } catch (e) { /* noop */ }
    if (initialCollapsed) applyCollapsed(true, false);
    document.querySelectorAll('[data-sidebar-collapse]').forEach(function (b) {
      b.addEventListener('click', function () {
        applyCollapsed(!shell.classList.contains('sidebar-collapsed'), true);
      });
    });
    // Klik grup saat sidebar tertutup: buka dulu sidebar supaya anaknya terlihat.
    document.querySelectorAll('.app-nav-group-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (shell.classList.contains('sidebar-collapsed')) applyCollapsed(false, true);
      });
    });
  }

  // Form filter yang langsung tersubmit saat pilihan berubah (tanpa atribut onchange inline — CSP).
  // Binding via DELEGASI di document — bukan langsung di elemen: Selectize melakukan
  // $input.replaceWith() saat init, dan jQuery.cleanData pada replaceWith menghapus
  // semua handler yang terpasang langsung di select (auto-submit ikut terhapus).
  // Handler di document tidak tersentuh, dan .trigger('change') dari Selectize
  // membuih (bubble) ke document sehingga tetap tertangkap.
  if (window.jQuery) {
    jQuery(document).on('change', '[data-auto-submit]', function () {
      if (this.form) this.form.submit();
    });
  } else {
    document.querySelectorAll('[data-auto-submit]').forEach(function (el) {
      el.addEventListener('change', function () { if (el.form) el.form.submit(); });
    });
  }

  // Konfirmasi aksi destruktif tanpa inline onclick (CSP): form[data-confirm]
  document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (ev) {
      if (form.dataset.confirmed === '1') return;
      ev.preventDefault();
      var msg = form.getAttribute('data-confirm') || 'Lanjutkan?';
      if (window.Swal) {
        Swal.fire({ icon: 'warning', title: 'Konfirmasi', text: msg, showCancelButton: true, confirmButtonText: 'Ya, lanjutkan', cancelButtonText: 'Batal', confirmButtonColor: '#d33' })
          .then(function (r) { if (r.isConfirmed) { form.dataset.confirmed = '1'; form.submit(); } });
      } else if (window.confirm(msg)) {
        form.dataset.confirmed = '1'; form.submit();
      }
    });
  });

  // Selectize pada elemen ber-atribut data-selectize — bisa search/ketik langsung
  // di dalam field; placeholder dari data-placeholder tampil selama belum dipilih
  // (opsi value="" + allowEmptyOption). Selectize memanggil .trigger('change')
  // pada select asli → auto-submit di atas ikut tertangkap.
  if (window.jQuery && jQuery.fn.selectize) {
    jQuery('[data-selectize]').each(function () {
      jQuery(this).selectize({
        placeholder: jQuery(this).data('placeholder') || '',
        allowEmptyOption: true,
        create: false,
      });
    });
  }

  // Date-range preset (Hari ini … Tahun Lalu + From/To + Reset) — filter bar
  // Rekap Customer. Default "Minggu ini" (Senin–Minggu) dihitung server dan
  // dirender ke input dari/to; di sini hanya perilaku UI. Pemilihan preset
  // mengisi input from/to lalu memicu change → auto-submit delegasi di atas
  // ikut menangkap.
  var dr = document.getElementById('dateRange');
  if (dr) {
    var drBtn = document.getElementById('dateRangeBtn');
    var drPanel = document.getElementById('dateRangePanel');
    var drLabel = document.getElementById('dateRangeLabel');
    var drFrom = document.getElementById('f-from');
    var drTo = document.getElementById('f-to');
    var drPad = function (n) { return (n < 10 ? '0' : '') + n; };
    var drIso = function (d) { return d.getFullYear() + '-' + drPad(d.getMonth() + 1) + '-' + drPad(d.getDate()); };
    var drPresets = {
      today: function () { var d = new Date(); return [drIso(d), drIso(d)]; },
      week: function () {
        var d = new Date();
        var start = new Date(d); start.setDate(d.getDate() - ((d.getDay() + 6) % 7));
        var end = new Date(start); end.setDate(start.getDate() + 6);
        return [drIso(start), drIso(end)];
      },
      month: function () { var d = new Date(); return [drIso(new Date(d.getFullYear(), d.getMonth(), 1)), drIso(new Date(d.getFullYear(), d.getMonth() + 1, 0))]; },
      lastMonth: function () { var d = new Date(); return [drIso(new Date(d.getFullYear(), d.getMonth() - 1, 1)), drIso(new Date(d.getFullYear(), d.getMonth(), 0))]; },
      year: function () { var y = new Date().getFullYear(); return [y + '-01-01', y + '-12-31']; },
      lastYear: function () { var y = new Date().getFullYear() - 1; return [y + '-01-01', y + '-12-31']; },
    };
    var drLabels = { today: 'Hari ini', week: 'Minggu ini', month: 'Bulan ini', lastMonth: 'Bulan Kemarin', year: 'Tahun ini', lastYear: 'Tahun Lalu', custom: 'Pilih Tanggal' };
    var drMatch = function (from, to) {
      if (!from || !to) return null;
      for (var key in drPresets) {
        var r = drPresets[key]();
        if (r[0] === from && r[1] === to) return key;
      }
      return 'custom';
    };
    var drSync = function () {
      var key = drMatch(drFrom.value, drTo.value);
      if (!key && !drFrom.value && !drTo.value) return; // biarkan label server (parameter lama year/month/period)
      drLabel.textContent = key ? drLabels[key] : drLabels.custom;
      var actives = drPanel.querySelectorAll('.dr-preset.is-active');
      for (var i = 0; i < actives.length; i++) actives[i].classList.remove('is-active');
      if (key) {
        var active = drPanel.querySelector('.dr-preset[data-preset="' + key + '"]');
        if (active) active.classList.add('is-active');
      }
    };
    var drClose = function () { drPanel.hidden = true; drBtn.setAttribute('aria-expanded', 'false'); };
    var drOpen = function () { drPanel.hidden = false; drBtn.setAttribute('aria-expanded', 'true'); drSync(); };
    var drApply = function (range) {
      drFrom.value = range[0];
      drTo.value = range[1];
      drSync();
      drClose();
      if (window.jQuery) { jQuery(drFrom).trigger('change'); } // → auto-submit delegasi
    };
    drBtn.addEventListener('click', function () { if (drPanel.hidden) { drOpen(); } else { drClose(); } });
    drPanel.addEventListener('click', function (e) {
      var preset = e.target && e.target.closest ? e.target.closest('.dr-preset') : null;
      if (!preset) return;
      var key = preset.getAttribute('data-preset');
      if (key === 'custom') { drClose(); drFrom.focus(); return; }
      drApply(drPresets[key]());
    });
    drPanel.querySelector('.dr-reset').addEventListener('click', function () {
      drApply([dr.getAttribute('data-week-from'), dr.getAttribute('data-week-to')]);
    });
    // Perubahan manual From/To: sinkronkan label; pengiriman tetap oleh
    // auto-submit delegasi (change membuih ke document).
    drFrom.addEventListener('change', drSync);
    drTo.addEventListener('change', drSync);
    document.addEventListener('mousedown', function (e) { if (!dr.contains(e.target)) drClose(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') drClose(); });
    drSync();
  }

  // CSRF helper untuk fetch
  window.mktFetch = function (url, options) {
    options = options || {};
    var token = document.querySelector('meta[name="csrf-token"]');
    options.headers = Object.assign({
      'X-Requested-With': 'XMLHttpRequest',
      'Accept': 'application/json'
    }, options.headers || {});
    if (token && options.method && options.method.toUpperCase() !== 'GET') {
      options.headers['X-CSRF-TOKEN'] = token.getAttribute('content');
    }
    return fetch(url, options);
  };

  // Toast SweetAlert2
  window.mktToast = function (message, icon) {
    if (window.Swal) {
      Swal.fire({ toast: true, position: 'top-end', icon: icon || 'success', title: message, showConfirmButton: false, timer: 2600, timerProgressBar: true });
    }
  };

  // Carousel "Daftar Periode Upload" (Rekap Per File): tampil 5 kartu,
  // geser per halaman dengan tombol ‹ › di kiri/kanan track.
  var mTrack = document.getElementById('monthsTrack');
  var mPrev = document.getElementById('monthsPrev');
  var mNext = document.getElementById('monthsNext');
  if (mTrack && mPrev && mNext) {
    var mUpdateBtns = function () {
      var max = mTrack.scrollWidth - mTrack.clientWidth - 1;
      mPrev.disabled = mTrack.scrollLeft <= 0;
      mNext.disabled = mTrack.scrollLeft >= max;
    };
    mPrev.addEventListener('click', function () {
      mTrack.scrollBy({ left: -mTrack.clientWidth, behavior: 'smooth' });
    });
    mNext.addEventListener('click', function () {
      mTrack.scrollBy({ left: mTrack.clientWidth, behavior: 'smooth' });
    });
    mTrack.addEventListener('scroll', mUpdateBtns, { passive: true });
    window.addEventListener('resize', mUpdateBtns);
    // Pastikan kartu bulan terpilih terlihat saat halaman dibuka.
    var mActive = mTrack.querySelector('.month-card.is-active');
    if (mActive) {
      var mRel = mActive.offsetLeft - mTrack.offsetLeft;
      if (mRel < mTrack.scrollLeft || mRel + mActive.offsetWidth > mTrack.scrollLeft + mTrack.clientWidth) {
        mTrack.scrollLeft = Math.max(0, mRel - 6);
      }
    }
    mUpdateBtns();
  }
})();
