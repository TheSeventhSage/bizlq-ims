// Sale form: the name follows the typed customer phone.
(function () {
  'use strict';

  var input = document.querySelector('[data-crm-lookup]');
  if (!input) return;
  var url     = input.getAttribute('data-crm-lookup');
  var nameEl  = document.getElementById(input.getAttribute('data-crm-name'));
  var labelEl = document.getElementById(input.getAttribute('data-crm-label'));
  if (!url || !nameEl || !labelEl) return;

  var cache = {};
  var timer = null;
  var latest = 0;
  var filled = '';
  var filledFor = '';

  function userTypedName() { return nameEl.value !== '' && nameEl.value !== filled; }

  function digitsOf(v) { return (v || '').replace(/\D/g, ''); }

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
    if (name) { nameEl.value = name; filled = name; filledFor = digitsOf(input.value); } else clearFilled();
  }

  function clearFilled() {
    if (!userTypedName() || (filledFor && filledFor !== digitsOf(input.value))) nameEl.value = '';
    filled = ''; filledFor = '';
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
    if (!complete(digits)) { labelEl.textContent = ''; clearFilled(); return; }
    if (cache[digits]) { show(cache[digits].local, cache[digits].crm); return; }

    get(digits, false).then(function (local) {
      if (mine !== latest || !local || !local.valid) { if (mine === latest) { labelEl.textContent = ''; clearFilled(); } return; }
      cache[digits] = { local: local, crm: null };
      show(local, null);
      if (!local.enrich) return;
      get(digits, true).then(function (full) { 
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
