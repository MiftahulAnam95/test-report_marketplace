/* Modal mapping produk: isi form dari data-* tombol */
(function () {
  'use strict';
  var modal = document.getElementById('mappingModal');
  if (!modal) return;
  modal.addEventListener('show.bs.modal', function (ev) {
    var btn = ev.relatedTarget;
    if (!btn || !btn.hasAttribute('data-mapping-modal')) return;
    var form = document.getElementById('mappingForm');
    form.setAttribute('action', btn.getAttribute('data-action'));
    document.getElementById('mmName').textContent = btn.getAttribute('data-name') || '';
    document.getElementById('mmSku').textContent = btn.getAttribute('data-sku') || '-';
    document.getElementById('mmVariation').textContent = btn.getAttribute('data-variation') || '-';
    document.getElementById('mmStatus').value = btn.getAttribute('data-status') || 'pending';
    document.getElementById('mmProductId').value = btn.getAttribute('data-product-id') || '';
    document.getElementById('mmLabel').value = btn.getAttribute('data-product-label') || '';
    document.getElementById('mmNotes').value = btn.getAttribute('data-notes') || '';
    toggleWebsiteBox();
  });
  function toggleWebsiteBox() {
    var status = document.getElementById('mmStatus');
    var box = document.getElementById('mmWebsiteBox');
    if (!status || !box) return;
    var show = status.value === 'matched';
    box.style.display = show ? '' : 'none';
    document.getElementById('mmProductId').required = show;
  }
  var statusEl = document.getElementById('mmStatus');
  if (statusEl) statusEl.addEventListener('change', toggleWebsiteBox);

  // Pencarian master produk website via adapter (route mapping.search).
  // Bila adapter belum aktif, endpoint mengembalikan available=false + pesan.
  var searchBtn = document.getElementById('mmSearchBtn');
  var results = document.getElementById('mmSearchResults');
  if (searchBtn && results && modal.getAttribute('data-search-url')) {
    searchBtn.addEventListener('click', function () {
      var input = document.getElementById('mmProductId');
      var q = (input && input.value) ? input.value.trim() : '';
      var nameEl = document.getElementById('mmName');
      if (q === '' && nameEl) q = nameEl.textContent.trim().split(' ').slice(0, 2).join(' ');
      results.innerHTML = '<div class="text-muted-mkt p-2">Mencari...</div>';
      var url = modal.getAttribute('data-search-url') + '?q=' + encodeURIComponent(q);
      window.mktFetch(url, { method: 'GET' }).then(function (r) { return r.json(); }).then(function (data) {
        results.innerHTML = '';
        if (!data.available) {
          results.innerHTML = '<div class="alert-mkt info small-mkt mb-0">' + (data.message || 'Master produk website belum terhubung.') + '</div>';
          return;
        }
        if (!data.results || data.results.length === 0) {
          results.innerHTML = '<div class="text-muted-mkt p-2">Produk tidak ditemukan.</div>';
          return;
        }
        data.results.forEach(function (item) {
          var btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'list-group-item list-group-item-action py-1';
          btn.textContent = (item.label || item.id) + ' · ' + item.id;
          btn.addEventListener('click', function () {
            var idInput = document.getElementById('mmProductId');
            var labelInput = document.getElementById('mmLabel');
            if (idInput) idInput.value = item.id;
            if (labelInput) labelInput.value = item.label || '';
            results.innerHTML = '';
          });
          results.appendChild(btn);
        });
      }).catch(function () {
        results.innerHTML = '<div class="alert-mkt bad small-mkt mb-0">Pencarian gagal. Coba lagi.</div>';
      });
    });
  }
})();
