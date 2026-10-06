/*
 * Delegated UI behaviour. Replaces inline on* handlers so the Content-Security-Policy can forbid
 * inline event handlers. Markup opts in with data attributes:
 *
 *   data-confirm="Message"     a form (on submit) or a button/link (on click) asks first
 *   data-autosubmit            a <select>/<input> submits its form when changed
 *   data-print                 click prints the page
 *   data-href="url"            a clickable row (clicks on links, buttons and fields inside are left alone)
 *   data-dismiss="elementId"   click removes that element
 *   data-toggle-target="id" data-toggle-value="v"   on a <select>: show #id (display:flex) only when its value is v
 */
(function () {
  'use strict';

  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (f && f.matches && f.matches('form[data-confirm]') && !window.confirm(f.getAttribute('data-confirm'))) {
      e.preventDefault();
    }
  }, true);

  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) return;

    var c = t.closest('[data-confirm]');
    if (c && c.tagName !== 'FORM' && !window.confirm(c.getAttribute('data-confirm'))) {
      e.preventDefault();
      e.stopPropagation();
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
