// Bizz: circle icon toast that slides open, then folds away.
(function () {
  'use strict';
  var ICONS = {
    success: '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
    error: '<path d="M7 7l10 10M17 7L7 17"/>',
    warning: '<path d="M12 7.5v6M12 17h.01"/>',
    info: '<path d="M12 11v6M12 7.5h.01"/>'
  };
  var stack;

  function host() {
    if (stack && document.body.contains(stack)) return stack;
    stack = document.createElement('div');
    stack.className = 'bizz-stack';
    document.body.appendChild(stack);
    return stack;
  }

  function leave(el) {
    if (el._gone) return;
    el._gone = true;
    clearTimeout(el._t);
    el.classList.add('is-leaving');
    var done = function () { if (el.parentNode) el.parentNode.removeChild(el); };
    el.addEventListener('animationend', done);
    setTimeout(done, 700);
  }

  function bizz(message, type) {
    type = ICONS[type] ? type : 'info';
    var el = document.createElement('div');
    el.className = 'bizz bizz-' + type;
    el.setAttribute('role', type === 'error' ? 'alert' : 'status');
    el.setAttribute('aria-live', type === 'error' ? 'assertive' : 'polite');
    el.innerHTML = '<span class="bizz-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">' + ICONS[type] + '</svg></span><span class="bizz-text"></span>';
    el.querySelector('.bizz-text').textContent = String(message);
    el.title = 'Tap to close';
    host().appendChild(el);
    requestAnimationFrame(function () { requestAnimationFrame(function () { el.classList.add('is-open'); }); });
    var wait = type === 'error' ? 7000 : 4200;
    var arm = function () { el._t = setTimeout(function () { leave(el); }, wait); };
    el.addEventListener('mouseenter', function () { clearTimeout(el._t); });
    el.addEventListener('mouseleave', arm);
    el.addEventListener('click', function () { leave(el); });
    arm();
    return el;
  }

  ['success', 'error', 'warning', 'info'].forEach(function (t) { bizz[t] = function (m) { return bizz(m, t); }; });
  window.bizz = bizz;

  function fromPage() {
    var nodes = document.querySelectorAll('[data-bizz]');
    for (var i = 0; i < nodes.length; i++) {
      bizz(nodes[i].textContent.trim(), nodes[i].getAttribute('data-bizz'));
      nodes[i].parentNode.removeChild(nodes[i]);
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fromPage); else fromPage();
})();
