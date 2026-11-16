/*
 * Delegated UI behaviour. Replaces inline on* handlers so the Content-Security-Policy can forbid
 * inline event handlers. Markup opts in with data attributes:
 *
 *   data-confirm="Message"     a form (on submit) or a button/link (on click) asks first, in an in-app dialog
 *                              (optional data-confirm-ok, data-confirm-tone="danger"); window.imsNotice(msg) replaces alert()
 *   data-autosubmit            a <select>/<input> submits its form when changed
 *   data-print                 click prints the page
 *   data-href="url"            a clickable row (clicks on links, buttons and fields inside are left alone)
 *   data-dismiss="elementId"   click removes that element
 *   data-toggle-target="id" data-toggle-value="v"   on a <select>: show #id (display:flex) only when its value is v
 */
(function () {
  'use strict';

  // One dialog for confirmations and notices.
  var dlgOpen = false;
  function imsDialog(o, onOk) {
    if (dlgOpen) return;
    var opener = document.activeElement;
    var back = document.createElement('div'); back.className = 'ims-dlg-back';
    var box = document.createElement('div'); box.className = 'ims-dlg';
    box.setAttribute('role', 'alertdialog'); box.setAttribute('aria-modal', 'true');
    var title = document.createElement('h2'); title.className = 'ims-dlg-title'; title.id = 'ims-dlg-t'; title.textContent = o.title || (o.cancel === false ? 'Notice' : 'Please confirm');
    var msg = document.createElement('p'); msg.className = 'ims-dlg-msg'; msg.id = 'ims-dlg-m'; msg.textContent = o.message || '';
    box.setAttribute('aria-labelledby', 'ims-dlg-t'); box.setAttribute('aria-describedby', 'ims-dlg-m');
    var row = document.createElement('div'); row.className = 'ims-dlg-actions';
    var cancel = null;
    if (o.cancel !== false) { cancel = document.createElement('button'); cancel.type = 'button'; cancel.className = 'ims-dlg-btn'; cancel.textContent = o.cancel || 'Cancel'; row.appendChild(cancel); }
    var ok = document.createElement('button'); ok.type = 'button'; ok.className = 'ims-dlg-btn ' + (o.tone === 'danger' ? 'is-danger' : 'is-primary'); ok.textContent = o.ok || (cancel ? 'Confirm' : 'OK'); row.appendChild(ok);
    box.appendChild(title); box.appendChild(msg); box.appendChild(row); back.appendChild(box); document.body.appendChild(back);
    document.body.style.overflow = 'hidden';
    function close(accepted) {
      document.removeEventListener('keydown', onKey, true); back.remove(); document.body.style.overflow = ''; dlgOpen = false;
      if (opener && opener.focus) opener.focus();
      if (accepted && onOk) onOk();
    }
    function onKey(e) {
      if (e.key === 'Escape') { e.preventDefault(); close(false); }
      else if (e.key === 'Tab') {
        var f = [cancel, ok].filter(Boolean), i = f.indexOf(document.activeElement);
        e.preventDefault(); f[(i + (e.shiftKey ? f.length - 1 : 1)) % f.length].focus();
      }
    }
    ok.addEventListener('click', function () { close(true); });
    if (cancel) cancel.addEventListener('click', function () { close(false); });
    back.addEventListener('mousedown', function (e) { if (e.target === back) close(false); });
    document.addEventListener('keydown', onKey, true);
    dlgOpen = true;
    (cancel || ok).focus();
  }
  window.imsDialog = imsDialog;
  window.imsNotice = function (message, title) { imsDialog({ message: message, title: title, cancel: false }); };

  // A risky wording in the message turns the confirm button red.
  function askFor(el, go, hint) {
    var msg = el.getAttribute('data-confirm');
    var label = el.getAttribute('data-confirm-ok') || hint || (el.tagName !== 'FORM' && el.tagName !== 'A' ? (el.textContent || '').trim() : '');
    var tone = el.getAttribute('data-confirm-tone') || (/\b(delete|void|remove|cancel|discard|reset|disable|revoke)\b/i.test(msg) ? 'danger' : '');
    imsDialog({ message: msg, ok: label && label.length <= 28 ? label : 'Confirm', tone: tone }, go);
  }
  var passed = new WeakSet();

  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!f || !f.matches || !f.matches('form[data-confirm]') || passed.has(f)) return;
    e.preventDefault();
    var sub = e.submitter;
    askFor(f, function () { passed.add(f); if (f.requestSubmit) f.requestSubmit(sub || undefined); else f.submit(); setTimeout(function () { passed.delete(f); }, 0); }, sub && (sub.textContent || sub.value || '').trim());
  }, true);

  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) return;

    var c = t.closest('[data-confirm]');
    if (c && c.tagName !== 'FORM' && !passed.has(c)) {
      e.preventDefault();
      e.stopPropagation();
      askFor(c, function () {
        if (c.tagName === 'A' && c.href) { window.location.href = c.href; return; }
        passed.add(c); c.click(); setTimeout(function () { passed.delete(c); }, 0);
      });
      return;
    }
    if (t.closest('[data-print]')) { window.print(); return; }

    var h = t.closest('[data-href]');
    if (h && !t.closest('a, button, input, select, textarea, label')) {
      window.location.href = h.getAttribute('data-href');
      return;
    }
    var d = t.closest('[data-dismiss]');
    if (d) {
      var target = document.getElementById(d.getAttribute('data-dismiss'));
      if (target) target.remove();
    }
  }, true);

  document.addEventListener('change', function (e) {
    var t = e.target;
    if (!t || !t.closest) return;
    var s = t.closest('[data-autosubmit]');
    if (s && s.form) s.form.submit();
    var g = t.closest('[data-toggle-target]');
    if (g) {
      var el = document.getElementById(g.getAttribute('data-toggle-target'));
      if (el) el.style.display = g.value === g.getAttribute('data-toggle-value') ? 'flex' : 'none';
    }
  });
})();

(function () {
  'use strict';
  var box = document.querySelector('[data-cat-quick]');
  var modal = box && box.querySelector('[data-cat-modal]');
  if (!modal) return;
  var select = box.querySelector('select');
  var opener = box.querySelector('[data-cat-open]');
  var input = modal.querySelector('input');
  var add = modal.querySelector('[data-cat-add]');
  var err = modal.querySelector('[data-cat-error]');

  function show(on) {
    modal.hidden = !on;
    document.body.style.overflow = on ? 'hidden' : '';
    if (on) { err.hidden = true; input.value = ''; input.focus(); } else opener.focus();
  }
  function fail(msg) { err.textContent = msg; err.hidden = false; input.focus(); }

  function save() {
    if (add.disabled) return;
    var name = input.value.trim();
    if (!name) { fail('Type a name for the category.'); return; }
    add.disabled = true; if (window.busy) window.busy.on(add);
    var body = new FormData();
    body.append('name', name);
    body.append('csrf_token', box.getAttribute('data-csrf'));
    fetch(box.getAttribute('data-cat-quick'), { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) {
        return r.json().catch(function () {
          return { ok: false, error: r.status === 503 ? 'The system is being updated. Try again in a minute.' : 'Your session may have ended. Reload the page and sign in.' };
        });
      })
      .then(function (d) {
        if (!d.ok) { fail(d.error || 'The category could not be added. Try again.'); return; }
        var opt = document.createElement('option');
        opt.value = String(d.id); opt.textContent = d.name;
        select.appendChild(opt);
        select.value = opt.value;
        select.dispatchEvent(new Event('change', { bubbles: true }));
        show(false);
        if (window.bizz) window.bizz.success('Category "' + d.name + '" added.');
      })
      .catch(function () { fail('No connection. Try again.'); })
      .then(function () { add.disabled = false; if (window.busy) window.busy.off(add); });
  }

  opener.addEventListener('click', function () { show(true); });
  modal.querySelector('[data-cat-cancel]').addEventListener('click', function () { show(false); });
  modal.addEventListener('mousedown', function (e) { if (e.target === modal) show(false); });
  add.addEventListener('click', save);
  input.addEventListener('keydown', function (e) {
    if (e.key === 'Enter') { e.preventDefault(); save(); }
  });
  modal.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.preventDefault(); show(false); } });
})();

(function () {
  'use strict';
  var nodes = document.querySelectorAll('[data-clear-storage]');
  for (var i = 0; i < nodes.length; i++) {
    try { sessionStorage.removeItem(nodes[i].getAttribute('data-clear-storage')); } catch (e) {}
  }
})();

(function () {
  'use strict';
  var tables = document.querySelectorAll('main table');
  for (var i = 0; i < tables.length; i++) {
    var t = tables[i];
    if (t.hasAttribute('data-no-stack') || !t.tHead) continue;
    var heads = [].map.call(t.tHead.rows[0].cells, function (c) { return c.textContent.trim(); });
    t.classList.add('rt');
    [].forEach.call(t.querySelectorAll('tbody tr, tfoot tr'), function (r) {
      var col = 0;
      [].forEach.call(r.cells, function (c) {
        if (!c.hasAttribute('data-label')) c.setAttribute('data-label', heads[col] || '');
        col += c.colSpan || 1;
      });
    });
  }
})();
