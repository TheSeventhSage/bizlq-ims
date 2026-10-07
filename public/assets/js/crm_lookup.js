/*
 * Sale screen: type a customer phone, get the name and "Returning customer, 7 purchases" (plan Sec. 5).
 *
 *   <input data-crm-lookup="/customer_lookup.php" data-crm-name="id of the name field" data-crm-label="id of the label">
 *
 * Local first: the first request answers from this business's own sales in milliseconds. The CRM's view is a SECOND,
 * background request; if it is slow, down or refuses, nothing changes on screen and there is no error to show. The
 * page waits 400 ms after typing stops, only looks up complete numbers, caches every answer for the life of the page,
 * and never overwrites a name the user has typed.
 */
(function () {
  'use strict';

  var input = document.querySelector('[data-crm-lookup]');
  if (!input) return;
  var url     = input.getAttribute('data-crm-lookup');
  var nameEl  = document.getElementById(input.getAttribute('data-crm-name'));
  var labelEl = document.getElementById(input.getAttribute('data-crm-label'));
  if (!url || !nameEl || !labelEl) return;

  var cache = {};          // digits -> {local, crm}
  var timer = null;
  var latest = 0;          // guards against an older answer arriving after a newer number was typed
  var filled = '';         // the last name this script put in the field

  function userTypedName() { return nameEl.value !== '' && nameEl.value !== filled; }

  function digitsOf(v) { return (v || '').replace(/\D/g, ''); }

  // A complete Nigerian mobile number: 0803 123 4567, 803 123 4567 or +234 803 123 4567.
  function complete(d) {
    return (d.length === 11 && d.charAt(0) === '0') || (d.length === 13 && d.indexOf('234') === 0) || (d.length === 10 && /^[789]/.test(d));
  }

  function show(local, crm) {
    var text = local.label || '';
    if (crm && crm.checked && crm.found) {
      text += ' (in Customers' + (crm.tags && crm.tags.length ? ': ' + crm.tags.join(', ') : '') + ')';
    }
    labelEl.textContent = text;
    var name = (crm && crm.checked && crm.found && crm.name) ? crm.name : local.name;
    if (name && !userTypedName()) { nameEl.value = name; filled = name; }
  }

  function get(digits, enrich) {
    var q = url + '?phone=' + encodeURIComponent(digits) + (enrich ? '&enrich=1' : '');
    return fetch(q, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; });
  }

  function lookup() {
    var digits = digitsOf(input.value);
    var mine = ++latest;
    if (!complete(digits)) { labelEl.textContent = ''; return; }
    if (cache[digits]) { show(cache[digits].local, cache[digits].crm); return; }

    get(digits, false).then(function (local) {
      if (mine !== latest || !local || !local.valid) { if (mine === latest) labelEl.textContent = ''; return; }
      cache[digits] = { local: local, crm: null };
      show(local, null);
      if (!local.enrich) return;
      get(digits, true).then(function (full) {   // background: failure changes nothing
        if (!full || !full.crm || !full.crm.checked) return;
        cache[digits].crm = full.crm;
        if (mine === latest) show(local, full.crm);
      });
    });
  }

  input.addEventListener('input', function () {
    clearTimeout(timer);
    timer = setTimeout(lookup, 400);
  });
})();
