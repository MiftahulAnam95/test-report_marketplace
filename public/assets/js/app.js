/* Marketplace Sales Management System — skrip global */
(function () {
  'use strict';

  // Sidebar mobile
  var toggle = document.getElementById('sidebarToggle');
  var sidebar = document.getElementById('appSidebar');
  if (toggle && sidebar) {
    toggle.addEventListener('click', function () { sidebar.classList.toggle('is-open'); });
    document.addEventListener('click', function (e) {
      if (window.innerWidth <= 1024 && sidebar.classList.contains('is-open') && !sidebar.contains(e.target) && e.target !== toggle) {
        sidebar.classList.remove('is-open');
      }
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
