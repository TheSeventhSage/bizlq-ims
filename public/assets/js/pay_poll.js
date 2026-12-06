// Polls the payment state until Paystack settles it.
(function () {
  var box = document.querySelector('[data-pay-poll]');
  if (!box) return;
  var url = box.getAttribute('data-pay-poll');
  var home = box.getAttribute('data-home');
  var tries = 0, max = 10;

  function show(state) {
    box.setAttribute('data-state', state);
    box.querySelectorAll('[data-for]').forEach(function (s) {
      s.classList.toggle('hidden', s.getAttribute('data-for') !== state);
    });
  }

  function check() {
    return fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (j.state === 'success') { window.location = home; return true; }
        show(j.state === 'pending' ? 'pending' : j.state);
        return j.state !== 'pending';
      })
      .catch(function () { show('error'); return true; });
  }

  function run() {
    if (box.getAttribute('data-state') !== 'pending' || tries >= max) {
      if (tries >= max) show('error');
      return;
    }
    tries++;
    setTimeout(function () { check().then(function (done) { if (!done) run(); }); }, 3000);
  }

  box.addEventListener('click', function (e) {
    if (!e.target.closest('[data-pay-retry]')) return;
    tries = 0;
    show('pending');
    run();
  });
  run();
})();
