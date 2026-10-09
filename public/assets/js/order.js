/* Public order page: + and - buttons and a running total. The form works without this (the server totals the order). */
(function () {
  'use strict';
  var form = document.getElementById('order-form');
  if (!form) return;
  var totalEl = document.getElementById('order-total');

  function naira(kobo) {
    var n = Math.round(kobo) / 100;
    return '₦' + n.toLocaleString('en-NG', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 });
  }
  function recount() {
    var kobo = 0;
    form.querySelectorAll('[data-line]').forEach(function (li) {
      var q = parseFloat(li.querySelector('input[type=number]').value);
      if (q > 0) kobo += Math.round(parseInt(li.getAttribute('data-price'), 10) * q);
    });
    if (totalEl) totalEl.textContent = naira(kobo);
  }
  form.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-step]');
    if (!b) return;
    var input = b.parentNode.querySelector('input[type=number]');
    var max = parseFloat(input.max) || 9999;
    var v = (parseFloat(input.value) || 0) + parseInt(b.getAttribute('data-step'), 10);
    input.value = Math.max(0, Math.min(max, v)) || '';
    recount();
  });
  form.addEventListener('input', recount);
  recount();
})();
