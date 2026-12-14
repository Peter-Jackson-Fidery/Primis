/* PRIMIS password UI: uniform eye toggle + real-time strength meter. Delegated, so it also works in AJAX-loaded modals. */
(function () {
  'use strict';
  var RULES = {
    len: function (p) { return p.length >= 12; },
    upper: function (p) { return /[A-Z]/.test(p); },
    lower: function (p) { return /[a-z]/.test(p); },
    num: function (p) { return /[0-9]/.test(p); },
    special: function (p) { return /[^A-Za-z0-9]/.test(p); }
  };
  var LEVELS = [['', '', 0], ['Weak', 'weak', 1], ['Weak', 'weak', 2], ['Fair', 'fair', 3], ['Good', 'good', 4], ['Strong', 'strong', 5]];

  function evaluate(form) {
    var nw = form.querySelector('[data-pw-new]'); if (!nw) return;
    var p = nw.value, met = 0, meter = form.querySelector('[data-pw-meter]');
    Object.keys(RULES).forEach(function (k) {
      var ok = RULES[k](p); if (ok) met++;
      var li = meter && meter.querySelector('[data-rule="' + k + '"]');
      if (li) { li.classList.toggle('ok', ok); var i = li.querySelector('i'); i.className = 'fa ' + (ok ? 'fa-check-circle-o' : 'fa-times-circle-o'); }
    });
    var lv = p ? LEVELS[met] : LEVELS[0];
    if (meter) {
      meter.hidden = p === '';   /* meter only appears once the user starts typing */
      meter.dataset.level = lv[1];
      var lab = meter.querySelector('[data-pw-level]'); if (lab.textContent !== lv[0]) lab.textContent = lv[0];   /* write only on change: DOM writes here must never retrigger the observer */
      var bar = meter.querySelector('[data-pw-bar]'); bar.style.width = (p ? Math.max(8, met * 20) : 0) + '%';
      meter.querySelector('.pw-bar').setAttribute('aria-valuenow', String(met));
    }
    var cf = form.querySelector('[data-pw-confirm]'), match = true;
    if (cf) {
      match = cf.value !== '' && cf.value === p;
      var grp = cf.closest('.pw-group'), msg = grp && grp.querySelector('.pw-match');
      if (!msg && grp) { msg = document.createElement('div'); msg.className = 'pw-match'; grp.appendChild(msg); }
      if (msg) {
        var txt = cf.value === '' ? '' : (match ? 'Passwords match' : 'Passwords do not match'), cls = 'pw-match' + (cf.value === '' ? '' : (match ? ' ok' : ' bad'));
        if (msg.textContent !== txt) msg.textContent = txt;
        if (msg.className !== cls) msg.className = cls;
      }
    }
    var btn = form.querySelector('[data-pw-submit]');
    if (btn) btn.disabled = !(met === 5 && match);
  }

  document.addEventListener('input', function (e) {
    var t = e.target;
    if (t && t.matches && t.matches('[data-pw-new],[data-pw-confirm]')) { var f = t.closest('form'); if (f) evaluate(f); }
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-password-toggle]') : null; if (!b) return;
    e.preventDefault();
    var inp = document.querySelector(b.getAttribute('data-password-toggle')); if (!inp) return;
    var reveal = inp.type === 'password'; inp.type = reveal ? 'text' : 'password';
    b.setAttribute('aria-label', reveal ? 'Hide password' : 'Show password'); b.title = reveal ? 'Hide password' : 'Show password';
    var i = b.querySelector('i'); if (i) i.className = 'fa ' + (reveal ? 'fa-eye-slash' : 'fa-eye');
  });
  /* initial state for forms present on load or injected into modals */
  function init(root) {
    var forms = [];
    if (root && root.matches && root.matches('form')) forms.push(root);
    (root || document).querySelectorAll('form').forEach(function (f) { forms.push(f); });
    forms.forEach(function (f) { if (f.querySelector('[data-pw-new]')) evaluate(f); });
  }
  document.addEventListener('DOMContentLoaded', function () { init(); });
  document.addEventListener('shown.bs.modal', function (e) { init(e.target); });
  /* Only react to newly injected forms (AJAX modals); ignore nodes added by this script itself (meter / match text). */
  new MutationObserver(function (ms) { ms.forEach(function (m) { m.addedNodes.forEach(function (n) {
    if (n.nodeType !== 1 || n.closest('[data-pw-meter]') || n.classList.contains('pw-match')) return;
    if ((n.matches && n.matches('form,.modal-content,.modal-body')) || (n.querySelector && n.querySelector('[data-pw-new]'))) init(n);
  }); }); }).observe(document.documentElement, { childList: true, subtree: true });
  window.PrimisPassword = { evaluate: evaluate };
})();
