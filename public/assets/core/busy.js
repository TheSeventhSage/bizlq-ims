// Loading states: busy buttons, no double submits, promise helper.
(function () {
  'use strict';

  function on(el) { if (el) { el.classList.add('is-busy'); el.setAttribute('aria-busy', 'true'); } }
  function off(el) { if (el) { el.classList.remove('is-busy'); el.removeAttribute('aria-busy'); } }

  function busy(el, work) {
    on(el);
    return Promise.resolve(work).then(function (v) { off(el); return v; }, function (e) { off(el); throw e; });
  }
  busy.on = on;
  busy.off = off;
  window.busy = busy;

  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!(form instanceof HTMLFormElement) || form.hasAttribute('data-no-busy') || form.target === '_blank') return;
    if (form._busy) { e.preventDefault(); return; }
    if (e.defaultPrevented) return;
    var btn = e.submitter || form.querySelector('[type="submit"]');
    form._busy = true;
    on(btn);
    form._busyBtn = btn;
    setTimeout(function () { form._busy = false; off(btn); }, 12000);
  });

  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[data-busy]');
    if (a && !e.metaKey && !e.ctrlKey && !e.shiftKey && a.target !== '_blank') on(a);
  });

  window.addEventListener('pageshow', function () {
    var forms = document.forms;
    for (var i = 0; i < forms.length; i++) { forms[i]._busy = false; off(forms[i]._busyBtn); }
    var links = document.querySelectorAll('a.is-busy');
    for (var j = 0; j < links.length; j++) off(links[j]);
  });
})();
