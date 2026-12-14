/* Staff Permissions > Sicksheet: table paging/search, view modal (timeline + history), action modals, excuse duty calculator, exports. */
(function () {
  'use strict';
  const $ = id => document.getElementById(id);
  const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const json = el => { try { return JSON.parse(el.dataset.json || '{}'); } catch (_) { return {}; } };
  const size = n => n > 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB';

  /* ---------- table: search, status filter, paging, serial numbers ---------- */
  function table(id) {
    const t = $(id); if (!t) return;
    let page = 1;
    const rows = () => [...t.tBodies[0].querySelectorAll('tr.ss-row')];
    const empty = t.querySelector('tr.ss-no-data');
    const render = () => {
      const q = ($('ssSearch')?.value || '').toLowerCase().trim(), st = $('ssStatus')?.value || '', sz = Number($('ssSize')?.value) || 25;
      const all = rows(), f = all.filter(r => (!st || r.dataset.status === st || r.dataset.also === st) && (!q || r.dataset.search.includes(q)));
      const pages = Math.max(1, Math.ceil(f.length / sz)); page = Math.min(page, pages);
      all.forEach(r => { r.hidden = true; });
      f.slice((page - 1) * sz, page * sz).forEach((r, i) => { r.hidden = false; const s = r.querySelector('.ss-serial'); if (s) s.textContent = String((page - 1) * sz + i + 1); });
      if (empty) empty.hidden = f.length > 0;
      const info = $('ssInfo'); if (info) info.textContent = f.length ? `Showing ${(page - 1) * sz + 1}–${Math.min(page * sz, f.length)} of ${f.length}` : 'No sick sheets to show';
      const nav = $('ssPages'); if (!nav) return; nav.replaceChildren();
      const add = (label, dis, act, fn) => { const b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-sm ' + (act ? 'btn-primary' : 'btn-outline-secondary'); b.textContent = label; b.disabled = dis; b.onclick = fn; nav.appendChild(b); };
      add('Previous', page === 1, false, () => { page--; render(); });
      const st0 = Math.max(1, Math.min(page - 3, pages - 6)); for (let n = st0; n <= Math.min(pages, st0 + 6); n++) add(String(n), false, n === page, () => { page = n; render(); });
      add('Next', page === pages, false, () => { page++; render(); });
    };
    ['ssSearch'].forEach(i => $(i)?.addEventListener('input', () => { page = 1; render(); }));
    ['ssStatus', 'ssSize'].forEach(i => $(i)?.addEventListener('change', () => { page = 1; render(); }));
    t.addEventListener('primis:table-sorted', () => { page = 1; render(); });   // header/footer click-to-sort (app.js)
    render();
  }

  /* ---------- view modal ---------- */
  const STEPS = [['Requested', 'requested'], ['Authorized', 'authorized'], ['Form returned', 'returned'], ['Outcome recorded', 'ed_at']];
  function steps(d) {
    const reached = { 1: 1, 2: 2, 3: 3, 4: 4, 5: 1, 6: 1, 7: 2 }[d.sid] || 1, stopped = d.sid === 5 || d.sid === 6 || d.sid === 7 || d.status === 'Expired';
    return STEPS.map(([label, key], i) => {
      const n = i + 1; let cls = n <= reached ? 'is-done' : '';
      if (n === reached + 1 && !stopped && d.sid !== 4) cls = 'is-current';
      if (stopped && n === reached + 1) cls = 'is-stopped';
      const sub = n <= reached ? (d[key] || '') : (cls === 'is-stopped' ? (d.status === 'Expired' ? 'Expired' : d.status) : '');
      return `<div class="ss-step ${cls}"><strong>${esc(label)}</strong><small>${esc(sub)}</small></div>`;
    }).join('');
  }
  function edText(d) {
    if (!d.ed_type) return '';
    if (d.ed_type === 'none') return '<strong>Fit to resume</strong> — no excuse duty granted.';
    const kind = d.ed_type === 'light' ? 'light duty' : 'excuse duty';
    return `<strong>${esc(d.ed_days)} day${d.ed_days === 1 ? '' : 's'} ${kind}</strong>, from ${esc(d.ed_start)} to ${esc(d.ed_end)}. Resumes duty on <strong>${esc(d.ed_resume)}</strong>.`;
  }
  function fillView(d) {
    const set = (id, html) => { const el = $(id); if (el) el.innerHTML = html; };
    set('ssViewNo', esc(d.no)); const p = $('ssViewPill'); if (p) { p.className = 'ss-pill ' + d.pill; p.textContent = d.status; }
    set('ssViewSteps', steps(d));
    const facts = [['Employee', `${esc(d.patient_title)} ${esc(d.name)}`], ['Check number', esc(d.check_no)], ['Designation', esc(d.designation || '-')], ['Section/Unit', esc(d.department || '-')],
      ['Health facility', `${esc(d.facility)} <span class="ss-sub">${esc(d.facility_type)}</span>`], ['Requested', esc(d.requested)]];
    if (d.authorized) facts.push(['Authorized', `${esc(d.authorized)}<span class="ss-sub d-block">${esc(d.authorized_by)}</span>`], ['Valid until', esc(d.valid_until) + (d.sid === 2 && d.days_left !== null ? `<span class="ss-sub d-block">${d.days_left >= 0 ? d.days_left + ' day(s) left' : 'expired'}</span>` : '')]);
    if (d.returned) facts.push(['Form returned', esc(d.returned)]);
    if (d.replaces_no) facts.push(['Change of facility', `Replaces ${esc(d.replaces_no)}<span class="ss-sub d-block">${esc(d.replaces_facility)}</span>`]);
    if (d.replaced_by_no && d.sid === 7) facts.push(['Replaced by', esc(d.replaced_by_no)]);
    if (d.change_pending_no) facts.push(['Change requested', `${esc(d.change_pending_no)}<span class="ss-sub d-block">waiting for the HRO</span>`]);
    set('ssViewFacts', facts.map(([k, v]) => `<div class="ss-fact"><span>${k}</span><strong>${v}</strong></div>`).join(''));
    set('ssViewNote', d.note ? `<div class="ss-section-title">Note from the employee</div><div class="small">${esc(d.note)}</div>` : '');
    set('ssViewEd', d.ed_type ? `<div class="ss-section-title">Excuse duty</div><div class="ss-ed-box">${edText(d)}${d.ed_restriction ? `<div class="mt-1"><strong>Restriction:</strong> ${esc(d.ed_restriction)}</div>` : ''}<div class="ss-sub mt-1">Recorded by ${esc(d.ed_by)} on ${esc(d.ed_at)}</div>${d.ed_type !== 'none' ? `<div class="ss-sub">${d.head_ack ? 'Confirmed by the head of section: ' + esc(d.head_ack) : 'Not yet confirmed by the head of section'}</div>` : ''}</div>` : '');
    const el = $('ssViewEd');
    if (el && (d.followups || []).length) el.innerHTML += `<div class="ss-section-title">Follow-up visits</div>` + d.followups.map(v => `<div class="small mb-1">Planned <strong>${esc(v.day)}</strong>${v.attended ? `, attended <strong>${esc(v.attended)}</strong>` : ''}: ${esc(v.status)}${v.outcome ? ` <span class="d-block">Granted: ${esc(v.outcome)}${v.restriction ? ' · Restriction: ' + esc(v.restriction) : ''}</span>` : ''}${v.file ? ` <a href="sicksheet-attachment.php?fu=${v.id}&inline=1" target="_blank" rel="noopener"><i class="fa fa-eye"></i> proof</a>` : ''}${v.note ? `<span class="ss-sub d-block">${esc(v.note)}</span>` : ''}</div>`).join('');
    const a = d.attachment;
    set('ssViewFile', a ? `<div class="ss-section-title">Completed form</div><div class="ss-file"><i class="fa ${a.mime === 'application/pdf' ? 'fa-file-pdf-o' : 'fa-file-image-o'}"></i><div class="flex-grow-1"><div class="fw-semibold">${esc(a.name)}</div><div class="ss-sub">${size(a.size)} · uploaded ${esc(a.at)}</div></div><a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="sicksheet-attachment.php?id=${a.id}&inline=1"><i class="fa fa-eye me-1"></i>Open</a><a class="btn btn-sm btn-outline-secondary" href="sicksheet-attachment.php?id=${a.id}" data-no-loading><i class="fa fa-download me-1"></i>Download</a></div>` : '');
    set('ssViewHistory', (d.history || []).length ? '<ul class="ss-history">' + d.history.map(h => `<li><div class="ss-h-action">${esc(h.action)}</div><div class="ss-h-meta">${esc(h.by)} · ${esc(h.at)}</div>${h.comment ? `<div class="ss-h-comment">${esc(h.comment)}</div>` : ''}</li>`).join('') + '</ul>' : '<div class="text-muted small">No history yet.</div>');
    const pr = $('ssViewPrint'); if (pr) { pr.hidden = ![2, 3, 4].includes(d.sid); pr.href = 'sicksheet-print.php?id=' + d.id; }
  }

  /* ---------- emergency treatment: view modal ---------- */
  function fillEmView(d) {
    const set = (id, html) => { const el = $(id); if (el) el.innerHTML = html; };
    const p = $('emViewPill'); if (p) { p.className = 'ss-pill ' + d.pill; p.textContent = d.status; }
    const facts = [['Employee', esc(d.name)], ['Check number', esc(d.check_no)], ['Section/Unit', esc(d.department || '-')], ['Health facility', `${esc(d.facility)} <span class="ss-sub">${esc(d.facility_type)}</span>`],
      ['Days away (reported)', esc(d.days)], ['Reported', `${esc(d.reported)}<span class="ss-sub d-block">${d.by_hro ? 'by ' + esc(d.reported_by) + ' (HRO)' : 'by the employee'}</span>`],
      ['Employer informed', esc(d.notice) + (d.late ? `<span class="ss-sub d-block text-danger">Late notice (due by ${esc(d.notice_deadline)})</span>` : '')], ['Document type', esc(d.doc_type)]];
    if (d.late_reason) facts.push(['Late notice accepted', esc(d.late_reason)]);
    if (['Waiting for document', 'Overdue', 'Document submitted'].includes(d.status)) facts.push(['Document due by', esc(d.due)]);
    if (d.submitted) facts.push(['Document submitted', esc(d.submitted)]);
    if (d.accepted_days) facts.push(['Accepted as Sick leave', `${esc(d.accepted_days)}<span class="ss-sub d-block">${esc(d.decided_by)} · ${esc(d.decided)}</span>`]);
    set('emViewFacts', facts.map(([k, v]) => `<div class="ss-fact"><span>${k}</span><strong>${v}</strong></div>`).join(''));
    const a = d.attachment;
    set('emViewFile', a ? `<div class="ss-section-title">Hospital document</div><div class="ss-file"><i class="fa ${a.mime === 'application/pdf' ? 'fa-file-pdf-o' : 'fa-file-image-o'}"></i><div class="flex-grow-1"><div class="fw-semibold">${esc(a.name)}</div><div class="ss-sub">${size(a.size)} · uploaded ${esc(a.at)}</div></div><a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="${a.url}&inline=1"><i class="fa fa-eye me-1"></i>Open</a><a class="btn btn-sm btn-outline-secondary" href="${a.url}" data-no-loading><i class="fa fa-download me-1"></i>Download</a></div>` : '');
    set('emViewHistory', (d.history || []).length ? '<ul class="ss-history">' + d.history.map(h => `<li><div class="ss-h-action">${esc(h.action)}</div><div class="ss-h-meta">${esc(h.by)} · ${esc(h.at)}</div>${h.comment ? `<div class="ss-h-comment">${esc(h.comment)}</div>` : ''}</li>`).join('') + '</ul>' : '<div class="text-muted small">No history yet.</div>');
  }

  /* ---------- action modals: fill hidden ids and [data-ss-field] spans from the clicked row ---------- */
  document.addEventListener('show.bs.modal', ev => {
    const btn = ev.relatedTarget; if (!btn || !btn.dataset.json) return;
    const d = json(btn), m = ev.target;
    if (m.id === 'ssViewModal') { fillView(d); return; }
    m.querySelectorAll('input[name="sicksheet_id"], input[name="emergency_id"]').forEach(i => { i.value = d.id; });
    m.querySelectorAll('input[name="followup_id"]').forEach(i => { i.value = d.fid; });
    const fuDate = m.querySelector('#ssFuDate');
    if (fuDate) {
      fuDate.value = d.attended_iso || ''; fuDate.min = d.attended_min || '';
      $('ssFuExcuse').checked = true; $('ssFuStart').value = ''; delete $('ssFuStart').dataset.touched; $('ssFuDays').value = ''; $('ssFuNext').value = ''; $('ssFuLeave').checked = true;
      fuCalc();
    }
    const attended = m.querySelector('#ssFuAttended'); if (attended) { attended.value = d.attended_default || ''; attended.min = d.attended_min || ''; }   // starts on the planned day, once that day has come
    m.querySelectorAll('[data-ss-field]').forEach(el => { const k = el.dataset.ssField; el.textContent = k === 'who' ? (d.patient_title ? `${d.patient_title} ${d.name}` : d.name) : k === 'facility_full' ? `${d.facility} ${d.facility_type}` : (d[k] ?? ''); });
    if (m.id === 'emViewModal') fillEmView(d);
    const accFrom = m.querySelector('#emAccFrom');   // accept an emergency: start from the reported days (not beyond today)
    if (accFrom) {
      const today = new Date().toISOString().slice(0, 10); accFrom.value = d.from_iso; $('emAccTo').value = d.to_iso > today ? today : d.to_iso;
      m.querySelectorAll('input[name="checks[]"]').forEach(c => { c.checked = false; });
      $('emLateWrap').hidden = !d.late; $('emLateReason').required = !!d.late;   // a late notice needs the reason it is accepted
    }
    const mode = m.querySelector('#emModeResend'); if (mode) mode.checked = true;
    m.querySelectorAll('[data-ss-show]').forEach(el => { el.hidden = !d[el.dataset.ssShow]; });   // e.g. the change-of-facility notes
    m.querySelectorAll('textarea, input[type="file"]').forEach(i => { i.value = ''; i.classList.remove('is-invalid'); });
    const ok = m.querySelector('#ssAuthTick'); if (ok) ok.checked = false;
    const fileBox = m.querySelector('#ssEdFile, .ss-form-file'); if (fileBox) { const a = d.attachment; fileBox.innerHTML = a ? `<div class="ss-file"><i class="fa ${a.mime === 'application/pdf' ? 'fa-file-pdf-o' : 'fa-file-image-o'}"></i><div class="flex-grow-1"><div class="fw-semibold">${esc(a.name)}</div><div class="ss-sub">${size(a.size)} · uploaded ${esc(a.at)}</div></div><a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="${a.url || 'sicksheet-attachment.php?id=' + a.id}&inline=1"><i class="fa fa-eye me-1"></i>Open the ${a.url ? 'document' : 'form'}</a></div>` : '<div class="alert alert-warning small mb-0">Nothing uploaded.</div>'; }
    m.querySelectorAll('.ss-followup').forEach(i => { i.value = ''; });
    const own = m.querySelector('#ssSeenDate');   // employee's upload: empty the first time, their date when replacing the form
    if (own) { own.value = d.seen ? d.seen_iso : ''; own.min = d.requested_iso; claimFor = d; claimDays(); }   // never before the request (the HRO may sign late)
    const seen = m.querySelector('#ssEdSeen');   // date seen at the facility: the day of treatment unless the form says otherwise
    if (seen) { seen.value = d.seen_iso; seen.min = d.requested_iso; seen.max = d.returned_iso || new Date().toISOString().slice(0, 10); edWait = d; edTicked.clear(); waitDays(); datesFromSeen(true); }
  });

  /* ---------- change of facility: only before any visit; seen there means return that form first ---------- */
  function changeSeen() {
    const m = $('ssChangeModal'); if (!m) return;
    const yes = m.querySelector('#ssSeenYes')?.checked;
    $('ssSeenStop').hidden = !yes; $('ssChangeFields').hidden = !!yes; $('ssChangeSend').disabled = !!yes;
    $('ssChangeFields').querySelectorAll('input, select, textarea').forEach(i => { i.disabled = !!yes; });
  }
  document.addEventListener('change', ev => { if (ev.target.name === 'already_seen') changeSeen(); });
  document.addEventListener('show.bs.modal', ev => {
    if (ev.target.id !== 'ssChangeModal') return;
    ev.target.querySelectorAll('input[name="already_seen"], #ssChangeDeclare').forEach(i => { i.checked = false; }); changeSeen();
  });


  /* ---------- upload the form: the employee ticks the days away before the visit (the same 3 working days the HRO may excuse) ---------- */
  let claimFor = null;
  function claimDays() {
    const list = $('ssClaimList'), seen = $('ssSeenDate')?.value; if (!list || !claimFor) return;
    const days = seen ? (claimFor.wait_days || []).filter(x => x.d < seen).slice(-3) : [];
    $('ssClaimWrap').hidden = !seen || !days.length;
    list.innerHTML = days.map((x, i) => x.punched
      ? `<div class="small text-muted mb-1 ms-1"><i class="fa fa-sign-in me-1"></i><strong>${esc(x.label)}</strong>: punched in, you were at work</div>`
      : `<label class="ss-sign ss-sign-sm" for="ssClaim${i}"><input class="form-check-input ss-claim-day" type="checkbox" name="claim_days[]" id="ssClaim${i}" value="${esc(x.d)}"><span><strong>${esc(x.label)}</strong>: I did not come to work this day</span></label>`).join('');
    claimReason();
  }
  function claimReason() {
    const any = !!document.querySelector('.ss-claim-day:checked'), r = $('ssWaitExplain');
    $('ssClaimReason').hidden = !any; if (r) { r.required = any; if (!any) r.value = ''; }
  }
  document.addEventListener('change', ev => { if (ev.target.id === 'ssSeenDate') claimDays(); if (ev.target.classList?.contains('ss-claim-day')) claimReason(); });

  /* ---------- Record medical outcome: excused sick days are the 3 working days just before the visit; they stay absent unless the
     HRO ticks them (ss_excusable_days on the server decides). The start date and follow-ups follow the day seen ---------- */
  let edWait = null;
  const edTicked = new Set();   // the HRO's ticks survive the list being redrawn when the date seen or the outcome type changes
  const claimDate = c => new Date(c + 'T00:00:00').toLocaleDateString('en-GB', { weekday: 'short', day: '2-digit', month: 'short', year: 'numeric' });
  function waitDays() {
    const box = $('ssEdWaitBox'), d = edWait; if (!box || !d) return;
    const fitToResume = document.querySelector('input[name="ed_type"]:checked')?.value === 'none';
    const seen = $('ssEdSeen').value, days = fitToResume ? [] : (d.wait_days || []).filter(x => x.d < seen).slice(-3);   // fit to resume: only the hospital day
    const canTick = days.some(x => !x.punched);
    box.hidden = !canTick && !d.wait_explanation;   // the employee's explanation always reaches the HRO, even with nothing to tick
    $('ssEdWaitHelp').hidden = !canTick;
    const claimed = d.wait_claimed || [], claimBox = $('ssEdClaimed');
    claimBox.hidden = !claimed.length; $('ssEdWhyLabel').textContent = claimed.length ? 'Reason:' : "Employee's explanation:";
    claimBox.querySelector('span').textContent = claimed.map(claimDate).join('; ');
    $('ssEdWaitWhy').hidden = !d.wait_explanation;
    const none = !canTick ? `<div class="small text-muted mb-1"><i class="fa fa-info-circle me-1"></i>${fitToResume ? 'With Fit to resume, no Excused sick day can be recorded.' : 'No day can be excused: the employee punched in on the working days just before the visit.'}</div>` : '';
    $('ssEdWaitList').innerHTML = none + days.map((x, i) => x.punched
      ? `<div class="small mb-1"><i class="fa fa-sign-in text-muted me-1"></i><strong>${esc(x.label)}</strong>: punched in, counted from the punches</div>`
      : `<label class="ss-sign ss-sign-sm" for="ssAcc${i}"><input class="form-check-input ss-accept-day" type="checkbox" name="accept_days[]" id="ssAcc${i}" value="${esc(x.d)}"${edTicked.has(x.d) ? ' checked' : ''}><span><strong>${esc(x.label)}</strong>: Absent. Tick to record as Excused sick day.${(d.wait_claimed || []).includes(x.d) ? ' <span class="ss-pill ss-pill-returned ms-1">Employee says did not come to work</span>' : ''}</span></label>`).join('');
    acceptReason();
  }
  function acceptReason() {
    const any = !!document.querySelector('.ss-accept-day:checked'); $('ssEdAcceptWrap').hidden = !any; $('ssEdAcceptReason').required = any;
    // the days the employee named and the HRO has not ticked: stays on screen beside the save button
    const left = (edWait?.wait_claimed || []).filter(c => !document.querySelector(`.ss-accept-day[value="${c}"]:checked`)), warn = $('ssEdNotTicked');
    warn.hidden = !left.length; warn.querySelector('span').textContent = left.map(claimDate).join('; ');
  }
  function datesFromSeen(reset) {   // the doctor grants the days at the visit: nothing starts before the day seen
    const seen = $('ssEdSeen')?.value, start = $('ssEdStart'); if (!seen || !start) return;
    start.min = seen; if (reset || !start.value || start.value < seen || !start.dataset.touched) start.value = seen;
    if (reset) delete start.dataset.touched;
    const next = new Date(seen + 'T00:00:00'); next.setDate(next.getDate() + 1);
    document.querySelectorAll('#ssEdModal .ss-followup').forEach(i => { i.min = `${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, '0')}-${String(next.getDate()).padStart(2, '0')}`; });
    calc();
  }
  document.addEventListener('input', ev => { if (ev.target.id === 'ssEdStart') ev.target.dataset.touched = '1'; });
  document.addEventListener('change', ev => {
    if (ev.target.id === 'ssEdSeen' || ev.target.name === 'ed_type') waitDays();
    if (ev.target.id === 'ssEdSeen') datesFromSeen(false);
    if (ev.target.classList?.contains('ss-accept-day')) { edTicked[ev.target.checked ? 'add' : 'delete'](ev.target.value); acceptReason(); }
  });

  /* ---------- Record follow-up outcome: same fields as Record medical outcome, for one visit ---------- */
  function fuCalc() {
    const date = $('ssFuDate'), start = $('ssFuStart'), days = $('ssFuDays'); if (!date || !start) return;
    const type = document.querySelector('input[name="fu_type"]:checked')?.value || 'none', none = type === 'none';
    const fmt = dt => dt.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
    start.min = date.value; if (date.value && (!start.dataset.touched || start.value < date.value)) start.value = date.value;
    $('ssFuDaysRow').hidden = none; $('ssFuCalc').hidden = none; days.required = !none; start.required = !none; days.disabled = none; start.disabled = none;
    $('ssFuLeaveWrap').hidden = type !== 'excuse'; $('ssFuRestrictWrap').hidden = type !== 'light'; $('ssFuRestrict').required = type === 'light';
    const fit = $('ssFuFitLine'); fit.hidden = !none;
    if (none) fit.innerHTML = `<i class="fa fa-calendar-check-o me-1 text-primary"></i><strong>Attendance:</strong> only the day attended${date.value ? ', <strong>' + fmt(new Date(date.value + 'T00:00:00')) + '</strong>,' : ''} becomes Sick leave. The employee resumes duty on the next working day.`;
    const s = start.value ? new Date(start.value + 'T00:00:00') : null, n = Number(days.value) || 0;
    let end = '—', resume = '—';
    if (s && n > 0) { const e = new Date(s); e.setDate(e.getDate() + n - 1); const r = new Date(e); r.setDate(r.getDate() + 1); end = fmt(e); resume = fmt(r); }
    $('ssFuEnd').textContent = end; $('ssFuResume').textContent = resume;
    if (date.value) { const nx = new Date(date.value + 'T00:00:00'); nx.setDate(nx.getDate() + 1); $('ssFuNext').min = `${nx.getFullYear()}-${String(nx.getMonth() + 1).padStart(2, '0')}-${String(nx.getDate()).padStart(2, '0')}`; }
  }
  document.addEventListener('input', ev => { if (ev.target.id === 'ssFuStart') ev.target.dataset.touched = '1'; if (ev.target.closest('#ssFuModal')) fuCalc(); });
  document.addEventListener('change', ev => { if (ev.target.closest('#ssFuModal')) fuCalc(); });

  /* ---------- excuse duty calculator: end = start + days - 1, resumes the day after ---------- */
  function calc() {
    const type = document.querySelector('input[name="ed_type"]:checked')?.value || 'excuse', days = $('ssEdDays'), start = $('ssEdStart');
    if (!days || !start) return;
    const none = type === 'none'; days.disabled = none; days.required = !none; start.disabled = none; start.required = !none;
    // fit to resume: no days and no dates; follow-up visits stay possible, they need their own proof
    ['ssEdDaysWrap', 'ssEdStartWrap', 'ssEdCalc'].forEach(i => { const el = $(i); if (el) el.hidden = none; });
    const leaveRow = $('ssEdLeaveWrap'); if (leaveRow) leaveRow.hidden = type !== 'excuse';
    const fit = $('ssEdFitLine'), seenDay = $('ssEdSeen')?.value;
    if (fit) { fit.hidden = !none; if (none) fit.innerHTML = `<i class="fa fa-calendar-check-o me-1 text-primary"></i><strong>Attendance:</strong> only the hospital day${seenDay ? ', <strong>' + new Date(seenDay + 'T00:00:00').toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) + '</strong>,' : ''} becomes Sick leave. The employee resumes duty on the next working day. A follow-up visit becomes Sick leave only after its proof is accepted.`; }
    const restrict = $('ssEdRestrictWrap'); if (restrict) { restrict.hidden = type !== 'light'; $('ssEdRestrict').required = type === 'light'; }   // light duty: the doctor's restriction
    const fmt = dt => dt.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
    const s = start.value ? new Date(start.value + 'T00:00:00') : null, n = Number(days.value) || 0;
    let end = '—', resume = '—';
    if (s && none) { resume = fmt(s); end = 'No excuse duty'; }
    else if (s && n > 0) { const e = new Date(s); e.setDate(e.getDate() + n - 1); const r = new Date(e); r.setDate(r.getDate() + 1); end = fmt(e); resume = fmt(r); }
    if ($('ssEdEnd')) $('ssEdEnd').textContent = end; if ($('ssEdResume')) $('ssEdResume').textContent = resume;
  }
  document.addEventListener('input', ev => { if (ev.target.closest('#ssEdModal')) calc(); });
  document.addEventListener('change', ev => {   // emergency report: notice and last day cannot be before the first day away
    if (ev.target.id !== 'emFrom') return;
    ['emNotice', 'emTo'].forEach(i => { const el = $(i); if (el) { el.min = ev.target.value; if (el.value && el.value < ev.target.value) el.value = ev.target.value; } });
  });
  document.addEventListener('change', ev => { if (ev.target.closest('#ssEdModal')) calc(); });

  /* ---------- exports of the register (visible filter, all pages) ---------- */
  window.ssExport = function (kind, tableId, title) {
    const t = $(tableId); if (!t) return;
    const head = [...t.tHead.rows[0].cells].map(c => c.textContent.replace(/[⇅▲▼]/g, '').trim());
    const last = head.length - 1;   // Action column is not exported
    const q = ($('ssSearch')?.value || '').toLowerCase().trim(), st = $('ssStatus')?.value || '';
    const rows = [...t.tBodies[0].querySelectorAll('tr.ss-row')].filter(r => (!st || r.dataset.status === st || r.dataset.also === st) && (!q || r.dataset.search.includes(q)));
    const data = [head.slice(0, last)].concat(rows.map((r, i) => [...r.cells].slice(0, last).map((c, k) => k === 0 ? String(i + 1) : c.innerText.replace(/\s+/g, ' ').trim())));
    if (kind === 'copy') { navigator.clipboard?.writeText(data.map(r => r.join('\t')).join('\n')); return; }
    if (kind === 'print') { const w = window.open('', '_blank'); if (!w) return; w.document.write('<!doctype html><html><head><title>' + esc(title) + '</title><style>body{font:11px Arial;padding:18px}h2{margin:0 0 10px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:5px;text-align:left}th{background:#f1f4f8}</style></head><body><h2>' + esc(title) + '</h2><table>' + data.map((r, i) => '<tr>' + r.map(c => (i ? '<td>' : '<th>') + esc(c) + (i ? '</td>' : '</th>')).join('') + '</tr>').join('') + '</table></body></html>'); w.document.close(); w.focus(); setTimeout(() => w.print(), 300); return; }
    const csv = data.map(r => r.map(c => '"' + String(c).replace(/"/g, '""') + '"').join(',')).join('\n');
    const html = '<html><head><meta charset="UTF-8"></head><body><table>' + data.map(r => '<tr>' + r.map(c => '<td>' + esc(c) + '</td>').join('') + '</tr>').join('') + '</table></body></html>';
    const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([kind === 'excel' ? html : csv], { type: kind === 'excel' ? 'application/vnd.ms-excel' : 'text/csv;charset=utf-8' }));
    a.download = 'sick-sheet-register.' + (kind === 'excel' ? 'xls' : 'csv'); a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 500);
  };

  document.addEventListener('DOMContentLoaded', () => { table('ssTable'); calc(); });
})();
