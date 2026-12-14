/* PRIMIS theme (light / dark). Loaded in <head> so the saved theme is applied before first paint. */
(function () {
  'use strict';
  var KEY = 'primis-theme', root = document.documentElement;
  function stored() { try { var v = localStorage.getItem(KEY); return v === 'dark' || v === 'light' ? v : null; } catch (e) { return null; } }
  function preferred() { return stored() || (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'); }
  function apply(t) {
    root.setAttribute('data-bs-theme', t); root.style.colorScheme = t;
    document.querySelectorAll('[data-theme-toggle]').forEach(function (b) {
      var dark = t === 'dark', i = b.querySelector('i');
      if (i) i.className = 'fa ' + (dark ? 'fa-sun-o' : 'fa-moon-o');
      b.setAttribute('aria-label', dark ? 'Switch to light theme' : 'Switch to dark theme');
      b.setAttribute('title', dark ? 'Switch to light theme' : 'Switch to dark theme');
      b.setAttribute('aria-pressed', dark ? 'true' : 'false');
    });
  }
  apply(preferred());
  document.addEventListener('DOMContentLoaded', function () { apply(root.getAttribute('data-bs-theme') || preferred()); });
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-theme-toggle]') : null; if (!b) return;
    e.preventDefault();
    var next = root.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
    try { localStorage.setItem(KEY, next); } catch (err) {}
    apply(next);
    window.dispatchEvent(new CustomEvent('primis:theme', { detail: next }));
  });
  window.addEventListener('storage', function (e) { if (e.key === KEY && (e.newValue === 'dark' || e.newValue === 'light')) apply(e.newValue); });
})();
