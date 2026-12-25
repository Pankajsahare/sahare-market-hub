/* Sahare Financial Services — GIFT City Funds Progressive Enhancement JS
   Hosted at: https://pankajsahare.github.io/sahare-market-hub/assets/gift-city/gift-city.js */
(function () {
  'use strict';

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
    });
  }

  /* Match SW | Global market routes S5 sticky-header offset helper (#swh) */
  function initHeaderOffset() {
    var gap = document.querySelector('.sfs-gmoffset');
    if (!gap || !gap.nextElementSibling) return;
    var offset = 0;
    function fit() {
      if (window.scrollY > 1) return;
      var header = document.querySelector('#swh');
      if (!header) return;
      var delta = header.getBoundingClientRect().bottom + 16 - gap.nextElementSibling.getBoundingClientRect().top;
      if (Math.abs(delta) < 0.6) return;
      offset = Math.min(480, Math.max(-160, Math.round(offset + delta)));
      gap.style.height = Math.max(offset, 0) + 'px';
      gap.style.marginBottom = Math.min(offset, 0) + 'px';
    }
    fit();
    ['load', 'resize', 'pageshow'].forEach(function (ev) { window.addEventListener(ev, fit); });
    document.addEventListener('transitionend', fit);
  }

  /* Hub page progressive enhancement (works on SSR cards with zero fetch required) */
  function initHub() {
    var grid = document.getElementById('sfs-g-grid');
    if (!grid) return;

    var searchEl = document.getElementById('sfs-g-search');
    var sortEl = document.getElementById('sfs-g-sort');
    var chips = Array.prototype.slice.call(document.querySelectorAll('.sfs-chip'));
    var cmpBox = document.getElementById('sfs-cmp-box');
    var cmpCount = document.getElementById('sfs-cmp-count');
    var cmpWrap = document.getElementById('sfs-cmp-table-wrap');
    var cmpClear = document.getElementById('sfs-cmp-clear');
    var cards = Array.prototype.slice.call(grid.querySelectorAll('.sfs-card[data-slug]'));
    var emptyEl = document.getElementById('sfs-g-empty');
    var activeFilter = 'all';
    var selectedSlugs = [];

    function applyFilterSort() {
      var q = ((searchEl && searchEl.value) || '').trim().toLowerCase();
      var sort = (sortEl && sortEl.value) || 'fee-asc';

      var sorted = cards.slice().sort(function (a, b) {
        if (sort === 'fee-asc') return Number(a.dataset.fee) - Number(b.dataset.fee);
        if (sort === 'fee-desc') return Number(b.dataset.fee) - Number(a.dataset.fee);
        if (sort === 'min-asc') return Number(a.dataset.min) - Number(b.dataset.min);
        return String(a.dataset.name || '').localeCompare(String(b.dataset.name || ''));
      });

      var shown = 0;
      sorted.forEach(function (card) {
        grid.appendChild(card);
        var cat = card.dataset.cat || '';
        var fee = Number(card.dataset.fee);
        var hay = (card.dataset.search || '').toLowerCase();
        var ok = true;
        if (activeFilter === 'us' && cat !== 'us') ok = false;
        if (activeFilter === 'global' && cat !== 'global') ok = false;
        if (activeFilter === 'em' && cat !== 'em') ok = false;
        if (activeFilter === 'lowfee' && fee > 0.50) ok = false;
        if (q && hay.indexOf(q) === -1) ok = false;
        card.hidden = !ok;
        if (ok) shown++;
      });

      if (emptyEl) emptyEl.hidden = shown > 0;
    }

    function renderCompare() {
      if (!cmpBox || !cmpCount || !cmpWrap) return;
      cmpCount.textContent = selectedSlugs.length;
      if (!selectedSlugs.length) {
        cmpBox.classList.remove('open');
        cmpWrap.innerHTML = '';
        return;
      }
      var picked = selectedSlugs.map(function (slug) {
        return cards.find(function (c) { return c.dataset.slug === slug; });
      }).filter(Boolean);

      cmpBox.classList.add('open');
      var head = '<tr><th>Metric</th>' + picked.map(function (c) {
        return '<th>' + esc(c.dataset.name) + '</th>';
      }).join('') + '</tr>';

      function row(label, attr) {
        return '<tr><td><strong>' + esc(label) + '</strong></td>' + picked.map(function (c) {
          return '<td>' + esc(c.dataset[attr] || '—') + '</td>';
        }).join('') + '</tr>';
      }

      cmpWrap.innerHTML = '<table class="sfs-cmp-table"><thead>' + head + '</thead><tbody>' +
        row('Benchmark', 'benchmark') +
        row('Expense Ratio', 'feeText') +
        row('Min Investment', 'minText') +
        row('Risk Level', 'risk') +
        '</tbody></table>';
    }

    if (searchEl) searchEl.addEventListener('input', applyFilterSort);
    if (sortEl) sortEl.addEventListener('change', applyFilterSort);
    chips.forEach(function (btn) {
      btn.addEventListener('click', function () {
        chips.forEach(function (c) { c.classList.remove('active'); });
        btn.classList.add('active');
        activeFilter = btn.dataset.filter || 'all';
        applyFilterSort();
      });
    });

    grid.addEventListener('change', function (e) {
      if (!e.target.matches('input[data-cmp]')) return;
      var slug = e.target.dataset.cmp;
      if (e.target.checked) {
        if (selectedSlugs.length >= 3) {
          e.target.checked = false;
          window.alert('You can compare up to 3 funds at a time.');
          return;
        }
        if (selectedSlugs.indexOf(slug) === -1) selectedSlugs.push(slug);
      } else {
        selectedSlugs = selectedSlugs.filter(function (s) { return s !== slug; });
      }
      renderCompare();
    });

    if (cmpClear) {
      cmpClear.addEventListener('click', function () {
        selectedSlugs = [];
        cards.forEach(function (c) {
          var cb = c.querySelector('input[data-cmp]');
          if (cb) cb.checked = false;
        });
        renderCompare();
      });
    }

    applyFilterSort();
  }

  /* Micro-page interactive USD fee estimator */
  function initFeeEstimator() {
    var amtEl = document.getElementById('sfs-usd-amt');
    var yrsEl = document.getElementById('sfs-usd-yrs');
    if (!amtEl || !yrsEl) return;
    var feePct = parseFloat(amtEl.dataset.feePct || '0') || 0;
    var amtLbl = document.getElementById('sfs-usd-amt-lbl');
    var yrsLbl = document.getElementById('sfs-usd-yrs-lbl');
    var yrOut = document.getElementById('sfs-fee-yr');
    var totOut = document.getElementById('sfs-fee-tot');

    function update() {
      var amt = Number(amtEl.value);
      var yrs = Number(yrsEl.value);
      if (amtLbl) amtLbl.textContent = '$' + amt.toLocaleString('en-US');
      if (yrsLbl) yrsLbl.textContent = yrs + (yrs === 1 ? ' yr' : ' yrs');
      var perYr = amt * (feePct / 100);
      if (yrOut) yrOut.textContent = '$' + perYr.toFixed(2) + ' / yr';
      if (totOut) totOut.textContent = '$' + (perYr * yrs).toFixed(2);
    }
    amtEl.addEventListener('input', update);
    yrsEl.addEventListener('input', update);
    update();
  }

  function boot() {
    initHeaderOffset();
    initHub();
    initFeeEstimator();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
