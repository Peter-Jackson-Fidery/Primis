<?php if (($title ?? '') === 'Login'): ?>
</main>
<footer class="auth-footer">PRIMIS · Shinyanga Regional Secretariat &copy; <?= date('Y') ?></footer>
<?php else: ?>
</main>
<!-- <footer class="app-footer">PRIMIS · Shinyanga Regional Secretariat <span>&copy; <?= date('Y') ?></span></footer>-->
<footer class="auth-footer">PRIMIS · Shinyanga Regional Secretariat <span>&copy; <?= date('Y') ?></span></footer>
</div>
</div>
<script>
window.PRIMIS_SESSION = <?= json_encode([
    'idleMs' => 900000,
    'warningMs' => 180000,
    'keepaliveUrl' => 'api/session-keepalive.php',
    'logoutUrl' => 'logout.php',
    'loginUrl' => 'login.php',
    'csrfToken' => csrf_token()
], JSON_UNESCAPED_SLASHES) ?>;
</script>
<div class="modal fade session-warning-modal" id="sessionWarningModal" tabindex="-1" aria-labelledby="sessionWarningTitle" aria-describedby="sessionWarningDescription" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content session-warning-shell">
      <div class="session-warning-header">
        <div class="session-warning-brand">
          <span class="session-warning-brand-mark" aria-hidden="true"><i class="fa fa-shield"></i></span>
          <span class="session-warning-brand-copy"><span class="session-warning-brand-name">PRIMIS</span><span class="session-warning-secure-label">SECURE SESSION</span></span>
        </div>
        <span class="session-warning-header-status"><i class="fa fa-circle" aria-hidden="true"></i> SESSION TIMEOUT WARNING</span>
      </div>
      <div class="session-warning-content">
        <div class="session-warning-symbol-wrap" aria-hidden="true"><div class="session-warning-symbol"><i class="fa fa-hourglass-half"></i></div></div>
        <h2 id="sessionWarningTitle">Are you still there?</h2>
        <p class="session-warning-text" id="sessionWarningDescription">You've been inactive for a while. For your security, you'll be signed out soon unless you choose to continue.</p>
        <div class="session-warning-timer-panel">
          <div class="session-warning-timer-label">TIME REMAINING</div>
          <div class="session-countdown" role="timer" aria-live="off"><strong id="sessionCountdown">03:00</strong></div>
          <div class="session-countdown-track" aria-hidden="true"><span></span></div>
        </div>
        <div class="session-warning-info"><i class="fa fa-info-circle" aria-hidden="true"></i><span>Your session will end automatically when the timer reaches zero.</span></div>
        <div class="session-warning-actions">
          <button type="button" class="btn session-logout-button" id="sessionLogoutButton"><i class="fa fa-sign-out" aria-hidden="true"></i><span>Log out now</span></button>
          <button type="button" class="btn session-stay-button" id="sessionStayButton"><i class="fa fa-refresh" aria-hidden="true"></i><span>Stay logged in</span></button>
        </div>
      </div>
      <div class="session-warning-footer"><i class="fa fa-shield" aria-hidden="true"></i><span>Protected by PRIMIS access security</span></div>
    </div>
  </div>
</div>
<div class="modal fade primis-logout-modal" id="logoutConfirmModal" tabindex="-1" aria-labelledby="logoutConfirmTitle" aria-describedby="logoutConfirmDescription" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="logout-modal-topbar">
        <div class="logout-brand-mark" aria-hidden="true"><i class="fa fa-shield"></i><span></span></div>
        <div class="logout-brand-copy"><span class="logout-eyebrow">PRIMIS SECURITY</span><span class="logout-session-label"><i class="fa fa-circle" aria-hidden="true"></i> SESSION CONTROL</span></div>
        <button type="button" class="logout-modal-close" data-bs-dismiss="modal" aria-label="Close logout confirmation"><i class="fa fa-times" aria-hidden="true"></i></button>
      </div>
      <div class="modal-body">
        <div class="logout-modal-icon-wrap" aria-hidden="true"><div class="logout-modal-icon"><i class="fa fa-sign-out"></i></div><span class="logout-icon-orbit logout-icon-orbit-one"></span><span class="logout-icon-orbit logout-icon-orbit-two"></span></div>
        <h2 id="logoutConfirmTitle">Leaving so soon?</h2>
        <p id="logoutConfirmDescription">You're about to securely sign out of your PRIMIS workspace. Any unsaved changes may be lost.</p>
        <div class="logout-session-note"><i class="fa fa-lock" aria-hidden="true"></i><span>Your session will end on this device.</span></div>
        <div class="logout-modal-actions">
          <button type="button" class="btn logout-cancel-btn" data-bs-dismiss="modal"><i class="fa fa-arrow-left" aria-hidden="true"></i> Stay signed in</button>
          <a class="btn logout-confirm-btn" id="confirmLogoutButton" href="logout.php" data-no-loading><span>Sign out</span><i class="fa fa-arrow-right" aria-hidden="true"></i></a>
        </div>
      </div>
      <div class="logout-modal-footer"><i class="fa fa-shield" aria-hidden="true"></i> Protected by PRIMIS access security</div>
    </div>
  </div>
</div>
<div class="modal fade" id="globalModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content" id="globalModalContent"></div>
  </div>
</div>
<?php endif; ?>
<?php if (($title ?? '') !== 'Login'): ?>
<script>
(function () {
  'use strict';
  var cfg = window.PRIMIS_SESSION || {};
  var endpoint = cfg.keepaliveUrl || 'api/session-keepalive.php';
  var loginUrl = cfg.loginUrl || 'login.php';
  var redirecting = false;
  async function validateSession() {
    if (redirecting || document.visibilityState === 'prerender') return;
    try {
      var response = await fetch(endpoint, {
        method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
        body: new URLSearchParams({action: 'check'})
      });
      if (response.status === 401 || response.status === 403 || response.redirected) {
        redirecting = true;
        window.location.replace(loginUrl + '?reason=session_invalid');
        return;
      }
      var type = response.headers.get('content-type') || '';
      if (!response.ok || !type.includes('application/json')) {
        if (response.status >= 400) {
          redirecting = true;
          window.location.replace(loginUrl + '?reason=session_invalid');
        }
        return;
      }
      var data = await response.json();
      if (data.expired || data.ok === false) {
        redirecting = true;
        window.location.replace(loginUrl + '?reason=session_invalid');
      }
    } catch (_) {
      // Temporary network errors are retried; the server remains authoritative.
    }
  }
  validateSession();
  window.setInterval(validateSession, 10000);
  window.addEventListener('pageshow', validateSession);
})();
</script>
<?php endif; ?>
<script src="assets/vendor/bootstrap.bundle.min.js"></script>
<script>
(function () {
  'use strict';
  var trigger = document.getElementById('openLogoutModal');
  var modalElement = document.getElementById('logoutConfirmModal');
  if (!trigger || !modalElement || !window.bootstrap || !window.bootstrap.Modal) return;
  trigger.addEventListener('click', function (event) {
    event.preventDefault();
    var profileDropdown = trigger.closest('.dropdown-menu');
    var toggle = profileDropdown && profileDropdown.parentElement.querySelector('[data-bs-toggle="dropdown"]');
    if (toggle && window.bootstrap.Dropdown) {
      var dropdown = window.bootstrap.Dropdown.getInstance(toggle);
      if (dropdown) dropdown.hide();
    }
    window.bootstrap.Modal.getOrCreateInstance(modalElement).show();
  });
})();
</script>

<?php if (function_exists('auth_user') && auth_user()): ?>
<script>
/* PRIMIS Central Notification Bell: live counts, grouped panel, polling and deep-link search. */
(function () {
  'use strict';
  var bell = document.getElementById('notifBell');
  if (!bell) return;
  var badge = document.getElementById('notifBadge'), body = document.getElementById('notifBody'),
      summary = document.getElementById('notifSummary'), refreshBtn = document.getElementById('notifRefresh'),
      wrap = document.getElementById('notifWrap');
  var POLL_MS = 30000, timer = null, loading = false, data = null, open = {}, activeModule = 'all';

  function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; }
  function icon(name) { var i = document.createElement('i'); i.className = 'fa ' + name; i.setAttribute('aria-hidden', 'true'); return i; }

  function setBadge(total) {
    if (total > 0) { badge.hidden = false; badge.textContent = total > 99 ? '99+' : String(total); bell.classList.add('has-notif'); }
    else { badge.hidden = true; bell.classList.remove('has-notif'); }
    bell.setAttribute('aria-label', total > 0 ? 'Notifications: ' + total + ' pending' : 'Notifications: none pending');
  }

  function itemNode(it) {
    var box = el('div', 'notif-item tone-' + it.tone);
    var head = el('a', 'notif-item-head'); head.href = it.href;
    var ic = el('span', 'notif-item-icon'); ic.appendChild(icon(it.icon || 'fa-bell-o')); head.appendChild(ic);
    var txt = el('span', 'notif-item-text'); txt.appendChild(el('strong', null, it.label)); txt.appendChild(el('small', null, it.hint || '')); head.appendChild(txt);
    head.appendChild(el('span', 'notif-count', String(it.count)));
    box.appendChild(head);
    if (it.rows && it.rows.length) {
      var ul = el('ul', 'notif-rows');
      it.rows.forEach(function (r) {
        var li = document.createElement('li'), a = el('a'); a.href = r.href || it.href;
        a.appendChild(el('span', 'notif-row-main', r.text || ''));
        if (r.sub) a.appendChild(el('span', 'notif-row-sub', r.sub));
        if (r.dept) a.appendChild(el('span', 'notif-row-tag', r.dept));
        li.appendChild(a); ul.appendChild(li);
      });
      box.appendChild(ul);
      if (it.count > it.rows.length) {
        var more = el('a', 'notif-more', 'View all ' + it.count); more.href = it.href; box.appendChild(more);
      }
    }
    return box;
  }

  function render() {
    body.textContent = '';
    if (!data) return;
    var total = data.total || 0;
    summary.textContent = total > 0 ? total + ' pending action' + (total === 1 ? '' : 's') : 'You are all caught up';
    var tabs = el('div', 'notif-tabs');
    [{ key: 'all', name: 'All', count: total }].concat(data.modules.map(function (m) { return { key: m.key, name: m.name, count: m.count }; })).forEach(function (t) {
      var b = el('button', 'notif-tab' + (activeModule === t.key ? ' active' : '')); b.type = 'button';
      b.appendChild(document.createTextNode(t.name));
      if (t.count > 0) b.appendChild(el('span', 'notif-tab-count', String(t.count)));
      b.addEventListener('click', function (e) { e.stopPropagation(); activeModule = t.key; render(); });
      tabs.appendChild(b);
    });
    body.appendChild(tabs);
    var list = el('div', 'notif-list'), shown = 0;
    data.modules.forEach(function (m) {
      if (activeModule !== 'all' && activeModule !== m.key) return;
      var sec = el('section', 'notif-module');
      var h = el('div', 'notif-module-head'); h.appendChild(icon(m.icon)); h.appendChild(el('span', null, m.name));
      h.appendChild(el('span', 'notif-module-count' + (m.count ? '' : ' zero'), String(m.count)));
      sec.appendChild(h);
      if (!m.items.length) sec.appendChild(el('div', 'notif-none', m.key === 'events' ? 'No notifications for this module yet.' : 'Nothing pending.'));
      m.items.forEach(function (it) { sec.appendChild(itemNode(it)); shown++; });
      list.appendChild(sec);
    });
    body.appendChild(list);
  }

  function load(manual) {
    if (loading) return;
    loading = true;
    if (manual) refreshBtn.classList.add('spin');
    fetch('api/notifications.php', { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } })
      .then(function (r) { if (r.status === 401) { window.location.href = 'login.php'; return null; } return r.ok ? r.json() : null; })
      .then(function (j) { if (j && typeof j.total === 'number') { data = j; setBadge(j.total); render(); } })
      .catch(function () { /* keep last known state */ })
      .then(function () { loading = false; refreshBtn.classList.remove('spin'); });
  }
  function schedule() { clearInterval(timer); timer = setInterval(function () { if (!document.hidden) load(false); }, POLL_MS); }

  refreshBtn.addEventListener('click', function (e) { e.stopPropagation(); load(true); });
  wrap.addEventListener('show.bs.dropdown', function () { load(false); });
  document.addEventListener('visibilitychange', function () { if (!document.hidden) load(false); });
  window.addEventListener('pageshow', function () { load(false); });
  window.addEventListener('primis:records-changed', function () { load(false); }); // pages may fire this after saving
  load(false); schedule();

  /* Deep link: ?q=<code|department|ticket> pre-fills the page's search box so the notified record is in view. */
  var q = new URLSearchParams(window.location.search).get('q');
  if (q) {
    var tries = 0, t = setInterval(function () {
      var inp = document.getElementById('taskSearch') || document.getElementById('implSearch') ||
                document.querySelector('.dataTables_filter input, .dt-search input, input[type="search"]');
      if (inp || ++tries > 20) {
        clearInterval(t);
        if (inp) { inp.value = q; inp.dispatchEvent(new Event('input', { bubbles: true })); inp.dispatchEvent(new Event('keyup', { bubbles: true })); }
      }
    }, 150);
  }
})();
</script>
<?php endif; ?>

<script src="assets/js/password.js?v=20261024-argon2id"></script>
<script src="assets/js/dropdown-fix.js?v=20261024-dd"></script>
<script src="assets/js/app.js?v=20261115-session-ring4"></script>
</body>
</html>
