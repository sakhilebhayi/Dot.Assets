/* Dot.Assets UI — hash router, views, actions. Reads and writes only through engine.js. */
'use strict';

/* ---------- helpers ---------- */
const $ = (s, r = document) => r.querySelector(s);
const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const money = n => 'R ' + Math.round(Number(n) || 0).toLocaleString('en-ZA');
const moneyM = n => Math.abs(n) >= 1e6 ? 'R ' + (n / 1e6).toFixed(2) + 'm' : money(n);
const dt = s => s ? new Date(s).toLocaleString('en-ZA', { year: 'numeric', month: 'short', day: '2-digit', hour: '2-digit', minute: '2-digit' }) : '—';
const dOnly = s => s ? String(s).slice(0, 10) : '—';
const pct = (v, d = 0) => v == null || isNaN(v) ? '—' : v.toFixed(d) + '%';
const hrs = m => { const neg = m < 0; m = Math.abs(Math.round(m)); return (neg ? '-' : '') + Math.floor(m / 60) + 'h' + String(m % 60).padStart(2, '0'); };
function ro(n, width = 0, unit = '', cls = '') {
  const s = String(n), pad = width > s.length ? '0'.repeat(width - s.length) : '';
  return `<div class="ro ${cls}"><span class="z" aria-hidden="true">${pad}</span>${esc(s)}${unit ? `<span class="u">${esc(unit)}</span>` : ''}</div>`;
}
const chipCls = s => ({
  VERIFIED: 'ok', CLOSED: 'ok', APPROVED: 'ok', COMPLETED: 'ok', EXACT: 'ok', HIGH: 'ok', 'IN SERVICE': 'ok', PRODUCTION: 'ok', PASS: 'ok', ACTIVE: 'info',
  MISSING: 'bad', REJECTED: 'bad', 'NO MATCH': 'bad', DISPOSED: 'bad', CONFLICT: 'bad', FAIL: 'bad', ESCALATED: 'bad', 'REGISTER ONLY': 'bad',
  OPEN: 'warn', PENDING: 'warn', 'PENDING APPROVAL': 'warn', INVESTIGATING: 'warn', DISCREPANCY: 'warn', POSSIBLE: 'warn', MISMATCH: 'warn', REQUESTED: 'warn', 'NOT VERIFIED': 'warn', 'USER VALIDATION': 'warn', SUBMITTED: 'warn', UNKNOWN: 'warn', 'PENDING INFORMATION': 'warn',
  RESOLVED: 'info', 'IN PROGRESS': 'info', ASSIGNED: 'info', DUPLICATE: '', UAT: 'info', TRANSFERRED: 'info', 'UNDER MAINTENANCE': 'warn', RETIRED: 'warn',
}[s] ?? '');
const chip = s => `<span class="chip ${chipCls(s)}">${esc(s)}</span>`;
const rag = r => `<span class="dot ${r}" aria-hidden="true"></span><span class="sr-only">${{ g: 'Within SLA', a: 'Approaching SLA', r: 'SLA breached' }[r]}</span>`;
const opts = (list, sel, blank) => (blank != null ? `<option value="">${esc(blank)}</option>` : '') + list.map(o => { const [v, l] = Array.isArray(o) ? o : [o, o]; return `<option value="${esc(v)}" ${String(v) === String(sel ?? '') ? 'selected' : ''}>${esc(l)}</option>`; }).join('');
const deptOpts = sel => opts(S.departments.map(d => [d.id, d.name]), sel, '—');
const locOpts = sel => opts(S.locations.map(l => [l.id, `${l.code} · ${l.name}`]), sel, '—');
const ccOpts = sel => opts(S.costCentres.map(c => [c.id, `${c.code} ${c.name}`]), sel, '—');
const userOpts = (sel, filter = () => true) => opts(S.users.filter(filter).map(u => [u.id, `${u.name} — ${ROLES[u.role].name}`]), sel, '—');
const f = (label, input, cls = '', hint = '') => `<label class="f ${cls}"><span>${label}</span>${input}${hint ? `<small>${hint}</small>` : ''}</label>`;
function bars(items, { max, cls = '', fmt = v => v } = {}) {
  const m = max ?? Math.max(1, ...items.map(i => i.value));
  if (!items.length) return '<div class="empty">No data yet</div>';
  return `<div class="bars">${items.map(i => `<div class="bar"><span class="lbl" title="${esc(i.label)}">${esc(i.label)}</span><span class="trk"><i class="${i.cls || cls}" style="width:${Math.min(100, i.value / m * 100)}%"></i></span><span class="v">${esc(fmt(i.value))}</span></div>`).join('')}</div>`;
}
function stack(parts) {
  const total = parts.reduce((s, p) => s + p.value, 0) || 1;
  return `<div class="stack" role="img" aria-label="${esc(parts.map(p => `${p.label} ${p.value}`).join(', '))}">${parts.map(p => `<i style="width:${p.value / total * 100}%;background:${p.color}"></i>`).join('')}</div>
    <div class="legend">${parts.map(p => `<span style="--c:${p.color}">${esc(p.label)} <b class="mono">${p.value}</b></span>`).join('')}</div>`;
}
const C = { ok: 'var(--ok)', amber: 'var(--amber)', bad: 'var(--bad)', info: 'var(--info)', ghost: 'var(--text-ghost)', muted: 'var(--text-muted)' };
function toast(msg, kind = '') {
  const t = document.createElement('div'); t.className = 'toast ' + kind; t.setAttribute('role', 'status'); t.textContent = msg;
  document.body.appendChild(t); setTimeout(() => t.remove(), kind === 'bad' ? 6000 : 3500);
}
// Inside the claude.ai viewer, files go through its save prompt (`downloads` capability); run locally, a plain link works.
const inViewer = !!window.claude?.use;
let saver = inViewer ? undefined : 'local';
if (inViewer) window.claude.use('downloads').then(d => { saver = d || null; render(); }, () => { saver = null; render(); });
const canSave = () => !!saver;
async function download(name, data, type = 'text/csv') {
  if (saver === 'local') {
    const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([data], { type })); a.download = name; a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
    return true;
  }
  if (!saver) { toast('Saving files is not available in this view.', 'bad'); return false; }
  try { await saver.save({ filename: name, data }); toast(`Saved ${name}`, 'ok'); return true; }
  catch (e) {
    if (e?.code === 'declined') toast('Save cancelled');
    else if (e?.code === 'rate_limited') toast('A save prompt is already open. Finish that one first.', 'bad');
    else toast('Saving files is not available in this view.', 'bad');
    return false;
  }
}
const saveBtn = (act, label) => canSave() ? `<button class="btn" data-act="${act}">${label}</button>` : '';
function ask(title, fields, okLabel = 'Confirm') {
  return new Promise(resolve => {
    const d = document.createElement('dialog');
    d.innerHTML = `<form><h3>${esc(title)}</h3><div class="form">${fields.map(fl => {
      const req = fl.required ? 'required' : '';
      const inp = fl.type === 'select' ? `<select name="${fl.name}" ${req}>${fl.options}</select>`
        : fl.type === 'textarea' ? `<textarea name="${fl.name}" ${req}>${esc(fl.value || '')}</textarea>`
        : `<input type="${fl.type || 'text'}" name="${fl.name}" value="${esc(fl.value || '')}" ${req} ${fl.attrs || ''}>`;
      return f(fl.label + (fl.required ? ' <em>*</em>' : ''), inp, 'wide', fl.hint || '');
    }).join('')}</div><div class="formbar"><button class="btn pri" type="submit">${esc(okLabel)}</button><button class="btn" type="button" data-cancel>Cancel</button></div></form>`;
    document.body.appendChild(d); d.showModal();
    const form = d.querySelector('form');
    let vals = null;
    form.addEventListener('submit', e => { e.preventDefault(); e.stopPropagation(); vals = Object.fromEntries(new FormData(form)); d.close(); });
    d.querySelector('[data-cancel]').addEventListener('click', () => d.close());
    d.addEventListener('close', () => { d.remove(); resolve(vals); });
  });
}
function guard(fn) { // every mutation: run, persist, re-render, surface failures
  return async (...args) => {
    try { const r = await fn(...args); save(); render(); return r; }
    catch (e) { toast(e.message, 'bad'); console.error(e); }
  };
}

/* ---------- table with sort + pagination ---------- */
const tstate = {};
function table(key, rows, cols, { href, pageSize = 25, empty = 'Nothing here', defaultSort } = {}) {
  const st = tstate[key] ||= { page: 0, sort: defaultSort?.[0] ?? null, dir: defaultSort?.[1] ?? 1 };
  let data = rows;
  if (st.sort != null && cols[st.sort]?.sort) {
    const g = cols[st.sort].sort;
    data = [...rows].sort((a, b) => { const x = g(a), y = g(b); return (x > y ? 1 : x < y ? -1 : 0) * st.dir; });
  }
  const pages = Math.max(1, Math.ceil(data.length / pageSize)); if (st.page >= pages) st.page = pages - 1;
  const slice = data.slice(st.page * pageSize, st.page * pageSize + pageSize);
  return `<div class="tablewrap"><table class="t"><thead><tr>${cols.map((c, i) => `<th class="${c.sort ? 'sortable' : ''} ${c.num ? 'num' : ''}" ${c.sort ? `data-act="sort" data-t="${key}" data-i="${i}" tabindex="0" aria-sort="${st.sort === i ? (st.dir > 0 ? 'ascending' : 'descending') : 'none'}"` : ''}>${esc(c.h)}${st.sort === i ? (st.dir > 0 ? ' ↑' : ' ↓') : ''}</th>`).join('')}</tr></thead>
    <tbody>${slice.map(r => `<tr ${href ? `class="click" data-href="${esc(href(r))}"` : ''}>${cols.map(c => `<td class="${c.num ? 'num' : ''}">${c.v(r)}</td>`).join('')}</tr>`).join('') || `<tr><td colspan="${cols.length}" class="empty">${esc(empty)}</td></tr>`}</tbody></table></div>
    ${data.length > pageSize ? `<div class="pager"><span>${st.page * pageSize + 1}–${Math.min(data.length, (st.page + 1) * pageSize)} of ${data.length}</span>
      <button class="btn sm" data-act="page" data-t="${key}" data-d="-1" ${st.page ? '' : 'disabled'}>Prev</button><button class="btn sm" data-act="page" data-t="${key}" data-d="1" ${st.page < pages - 1 ? '' : 'disabled'}>Next</button></div>` : `<div class="pager"><span>${data.length} record${data.length === 1 ? '' : 's'}</span></div>`}`;
}

/* ---------- shell ---------- */
const NAV = [
  ['Overview', [['dashboard', 'Governance', null], ['approvals', 'My approvals', 'approvals']]],
  ['Assets', [['assets', 'Asset register', 'asset.view'], ['movements', 'Movements', 'asset.view'], ['quality', 'Data quality', 'quality.view']]],
  ['Verify', [['verification', 'Verification', 'verify.run|verify.manage|asset.view']]],
  ['Reconcile', [['reconciliation', 'Reconciliation', 'recon.run|exc.view'], ['exceptions', 'Exceptions', 'exc.view']]],
  ['Service', [['incidents', 'Service desk', 'ticket.create'], ['sla', 'SLA', 'sla.view'], ['changes', 'Changes & UAT', 'change.manage|change.approve|admin'], ['timesheets', 'Contract & hours', 'ts.submit|admin|sla.view']]],
  ['Govern', [['reports', 'Reports', 'report.run'], ['audit-log', 'Audit trail', 'audit.view'], ['system-health', 'System health', 'health.view|admin']]],
  ['Admin', [['settings', 'Administration', 'admin']]],
];
const allowed = p => !p || p === 'approvals' || p.split('|').some(x => x === 'admin' ? can('*') || ROLES[me().role].perms.includes('*') : can(x));

function needsMe() {
  const u = me(), items = [];
  const aps = S.approvals.filter(a => a.status === 'PENDING' && can('asset.approve') && a.requestedBy !== u.id && inScope(assetById(a.assetId)));
  if (aps.length) items.push([aps.length, 'asset approval' + (aps.length > 1 ? 's' : ''), '#/approvals']);
  const mv = S.movements.filter(m => m.status === 'REQUESTED' && can('move.approve') && m.requestedBy !== u.id && inScope(assetById(m.assetId)));
  if (mv.length) items.push([mv.length, 'movement' + (mv.length > 1 ? 's' : '') + ' to approve', '#/movements']);
  const exA = S.exceptions.filter(x => x.status === 'PENDING APPROVAL' && can('exc.approve') && x.resolution?.by !== u.id);
  if (exA.length) items.push([exA.length, 'exception resolution' + (exA.length > 1 ? 's' : '') + ' to approve', '#/exceptions?status=PENDING%20APPROVAL']);
  const exM = S.exceptions.filter(x => x.assignee === u.id && ['OPEN', 'INVESTIGATING'].includes(x.status));
  if (exM.length) items.push([exM.length, 'exception' + (exM.length > 1 ? 's' : '') + ' assigned to you', '#/exceptions?mine=1']);
  const tk = S.tickets.filter(t => t.assignee === u.id && !['RESOLVED', 'USER VALIDATION', 'CLOSED'].includes(t.status));
  if (tk.length) items.push([tk.length, 'ticket' + (tk.length > 1 ? 's' : '') + ' assigned to you', '#/incidents?mine=1']);
  const val = S.tickets.filter(t => t.requester === u.id && t.status === 'USER VALIDATION');
  if (val.length) items.push([val.length, 'fix' + (val.length > 1 ? 'es' : '') + ' awaiting your confirmation', '#/incidents?mine=1']);
  if (can('sla.view')) { const br = S.tickets.filter(t => !t.resolvedAt && slaState(t).rag === 'r'); if (br.length) items.push([br.length, 'ticket' + (br.length > 1 ? 's' : '') + ' in SLA breach', '#/sla']); }
  const rfc = S.changes.filter(c => (c.stage === 'APPROVAL' && can('change.approve')) || (c.stage === 'USER SIGN-OFF' && !['consultant', 'engineer'].includes(u.role) && c.requester !== u.id && can('ticket.create')));
  if (rfc.length) items.push([rfc.length, 'change' + (rfc.length > 1 ? 's' : '') + ' awaiting you', '#/changes']);
  if (ROLES[u.role].perms.includes('*')) { const ts = S.timesheets.filter(t => t.status === 'SUBMITTED'); if (ts.length) items.push([ts.length, 'timesheet' + (ts.length > 1 ? 's' : '') + ' to approve', '#/timesheets']); }
  return items;
}

function shell() {
  const u = me(), route = ROUTE.slice(2).split(/[/?]/)[0] || 'dashboard';
  const needs = needsMe(), total = needs.reduce((s, n) => s + n[0], 0);
  const unread = myNotifications().filter(n => !n.read.includes(u.id)).length;
  const say = total
    ? `<strong>${total} thing${total > 1 ? 's' : ''} need${total > 1 ? '' : 's'} you:</strong> ${needs.map(n => `<a href="${n[2]}">${n[0]} ${esc(n[1])}</a>`).join(', ')}.`
    : `<strong>Nothing needs you right now.</strong> ${deviceQueue.length ? `${deviceQueue.length} scan${deviceQueue.length > 1 ? 's' : ''} waiting to sync on this device.` : ''}`;
  $('#rail').innerHTML = `<a class="brand" href="#/dashboard">Dot<b>.</b>Assets <small>PROTOTYPE</small></a>` + NAV.map(([g, items]) => {
    const vis = items.filter(i => allowed(i[2])); if (!vis.length) return '';
    return `<h6>${g}</h6>` + vis.map(([r, l]) => {
      const ct = r === 'approvals' ? total : r === 'exceptions' && can('exc.view') ? S.exceptions.filter(x => x.status !== 'CLOSED').length : 0;
      return `<a class="nav ${route === r ? 'on' : ''}" href="#/${r}">${l}${ct ? `<span class="ct">${ct}</span>` : ''}</a>`;
    }).join('');
  }).join('');
  $('#statebar').innerHTML = `<div class="say ${total ? '' : 'calm'}" role="status">${say}${storageOK ? '' : ' <span class="badc">This browser is not keeping data, so changes last until you close the page.</span>'}</div>
    <div class="search"><input type="search" id="gsearch" placeholder="Search assets, serials, RFID, tickets, exceptions…" aria-label="Global search" autocomplete="off"><div class="results" id="gresults" hidden></div></div>
    <div class="rel"><button class="iconbtn" data-act="notif" aria-label="Notifications">Alerts <span class="ct">${unread || ''}</span></button><div class="drawer" id="drawer" hidden></div></div>
    <div class="who"><label for="whosel">Signed in as</label><select id="whosel">${S.users.map(x => `<option value="${x.id}" ${x.id === u.id ? 'selected' : ''}>${esc(x.name)} — ${esc(ROLES[x.role].name)}</option>`).join('')}</select></div>`;
}

/* ---------- router ---------- */
let ROUTE = /^#\//.test(location.hash) ? location.hash : '#/dashboard';
function go(h, replace = false) {
  ROUTE = h;
  try { history[replace ? 'replaceState' : 'pushState'](null, '', h); } catch (e) { /* history locked: routing still works in memory */ }
  routeChanged();
}
function routeChanged() {
  if (!ROUTE.includes('/scan')) { stopCamera(); scan.current = null; scan.lastResult = null; }
  render(); window.scrollTo(0, 0);
}
const ROUTES = [
  [/^dashboard$/, vDashboard], [/^approvals$/, vApprovals],
  [/^assets$/, vAssets], [/^assets\/create$/, () => vAssetForm()], [/^assets\/([\w]+)\/edit$/, id => vAssetForm(id)], [/^assets\/([\w]+)$/, vAsset],
  [/^verification$/, vProjects], [/^verification\/create$/, vProjectForm], [/^verification\/([\w]+)\/scan$/, vScan], [/^verification\/([\w]+)$/, vProject],
  [/^reconciliation$/, vRecons], [/^reconciliation\/import$/, vImport], [/^reconciliation\/([\w]+)$/, vRecon],
  [/^exceptions$/, vExceptions], [/^exceptions\/([\w]+)$/, vException],
  [/^movements$/, vMovements], [/^quality$/, vQuality],
  [/^incidents$/, vTickets], [/^incidents\/create$/, vTicketForm], [/^incidents\/([\w]+)$/, vTicket], [/^problems$/, () => vTickets('Problem')],
  [/^sla$/, vSla], [/^sla\/dashboard$/, vSla], [/^sla\/review\/([\w]+)$/, vReview],
  [/^changes$/, vChanges], [/^changes\/create$/, vChangeForm], [/^changes\/([\w]+)$/, vChange],
  [/^timesheets$/, vTimesheets], [/^contracts$/, vTimesheets],
  [/^reports$/, vReports], [/^reports\/builder$/, vReports],
  [/^audit-log$/, vAudit], [/^system-health$/, vHealth], [/^integrations$/, vHealth],
  [/^settings$/, vAdmin], [/^users$/, () => vAdmin('users')], [/^roles$/, () => vAdmin('roles')], [/^permissions$/, () => vAdmin('roles')],
  [/^locations$/, () => vAdmin('org')], [/^departments$/, () => vAdmin('org')], [/^cost-centres$/, () => vAdmin('org')],
];
function query() { return Object.fromEntries(new URLSearchParams(ROUTE.split('?')[1] || '')); }
function render() {
  shell();
  const path = (ROUTE.slice(2) || 'dashboard').split('?')[0];
  let html = null;
  for (const [re, fn] of ROUTES) { const m = path.match(re); if (m) { html = fn(m[1]); break; } }
  $('#view').innerHTML = html ?? page('Not found', '', `<div class="note">No page at <span class="mono">#/${esc(path)}</span>. <a href="#/dashboard">Back to governance</a>.</div>`);
  afterRender.splice(0).forEach(fn => fn());
}
const afterRender = [];
function page(title, actions, body, crumb = '') {
  return `<div class="page-head"><div>${crumb ? `<span class="crumb">${crumb}</span>` : ''}<h1>${esc(title)}</h1></div><div class="actions noprint">${actions || ''}</div></div>${body}`;
}
const denied = what => page('Not authorised', '', `<div class="note bad">Your role (${esc(ROLES[me().role].name)}) does not include access to ${esc(what)}. The attempt has been recorded.</div>`);
function deny(what) { audit('access.denied', 'route', ROUTE, [], what); save(); return denied(what); }

/* ================= VIEWS ================= */

/* ---------- Governance dashboard ---------- */
function vDashboard() {
  const u = me(), A = visibleAssets(), active = A.filter(isActive);
  const value = active.reduce((s, a) => s + a.acqCost, 0), nbv = active.reduce((s, a) => s + bookValue(a), 0);
  const yearAgo = Date.now() - 365 * 864e5;
  const verified = active.filter(a => a.lastVerified && new Date(a.lastVerified) >= yearAgo).length;
  const missing = active.filter(a => a.verifStatus === 'MISSING').length;
  const exc = can('exc.view') ? S.exceptions.filter(x => x.status !== 'CLOSED' && (!x.assetId || inScope(assetById(x.assetId)))) : [];
  const finExc = exc.filter(x => FINANCE_EXC.includes(x.type));
  const lastRun = S.recons[S.recons.length - 1];
  const reconPct = lastRun ? lastRun.results.filter(r => ['EXACT', 'HIGH'].includes(r.confidence)).length / lastRun.results.length * 100 : null;
  const fy = fyBounds(); const newAssets = active.filter(a => a.acqDate && new Date(a.acqDate) >= fy.start).length;
  const comp = { standard: slaCompliance(S.tickets.filter(t => t.service === 'standard')), executive: slaCompliance(S.tickets.filter(t => t.service === 'executive')) };
  const openT = S.tickets.filter(t => t.status !== 'CLOSED');
  const breached = openT.filter(t => !t.resolvedAt && slaState(t).rag === 'r');
  const chain = verifyAuditChain();
  const overdueExc = exc.filter(x => Date.now() - new Date(x.createdAt) > 14 * 864e5);
  const risks = [];
  if (missing) risks.push([`${missing} assets not found (${moneyM(active.filter(a => a.verifStatus === 'MISSING').reduce((s, a) => s + a.acqCost, 0))} at cost)`, '#/exceptions?type=MISSING']);
  const valExc = exc.filter(x => x.type === 'VALUE'); if (valExc.length) risks.push([`${valExc.length} financial value differences between registers`, '#/exceptions?type=VALUE']);
  const dispAct = exc.filter(x => ['DISPOSED_ACTIVE', 'MISSING_ACTIVE'].includes(x.type)); if (dispAct.length) risks.push([`${dispAct.length} assets carried financially that are disposed or missing`, '#/exceptions']);
  if (breached.length) risks.push([`${breached.length} support tickets in SLA breach`, '#/sla']);
  if (!chain.ok) risks.push([`Audit chain integrity broken at entry ${chain.brokenAt}`, '#/audit-log']);
  const unverifiedHigh = active.filter(a => a.acqCost > 100000 && (!a.lastVerified || new Date(a.lastVerified) < yearAgo)); if (unverifiedHigh.length) risks.push([`${unverifiedHigh.length} high-value assets (> R100k) not verified in 12 months`, '#/reports?preset=unverified-high']);

  const byDept = S.departments.map(d => { const as = active.filter(a => a.dept === d.id); return { label: d.name, value: as.length ? as.filter(a => a.lastVerified && new Date(a.lastVerified) >= yearAgo).length / as.length * 100 : 0, n: as.length }; }).filter(x => x.n);
  const byCond = S.config.conditions.map(c => ({ label: c, value: active.filter(a => a.condition === c).length, cls: BAD_CONDITIONS.includes(c) ? 'r' : '' })).filter(x => x.value);
  const byType = Object.entries(exc.reduce((m, x) => (m[x.type] = (m[x.type] || 0) + 1, m), {})).map(([k, v]) => ({ label: EXC_TYPES[k], value: v, cls: 'a' })).sort((a, b) => b.value - a.value);
  const byCat = S.config.categories.map(c => ({ label: c.name, value: active.filter(a => a.category === c.name).reduce((s, a) => s + a.acqCost, 0) })).filter(x => x.value).sort((a, b) => b.value - a.value);

  const scopeNote = ROLES[u.role].scope === 'all' ? 'Whole organisation' : ROLES[u.role].scope === 'dept' ? `Scoped to ${deptName(u.dept)}` : ROLES[u.role].scope === 'cc' ? `Scoped to cost centre ${(u.ccs || []).map(ccName).join(', ')}` : 'Service-management role: no asset scope';
  return page('Governance', '', `
  ${A.length || ROLES[u.role].scope !== 'none' ? `
  <div class="bay c6">
    <div class="p"><h2>Assets</h2>${ro(active.length, 4)}<div class="sub">${scopeNote}</div></div>
    <div class="p"><h2>Value at cost</h2>${ro(moneyM(value))}<div class="sub">Carrying ${moneyM(nbv)}</div></div>
    <div class="p"><h2>Verified 12m</h2>${ro(active.length ? (verified / active.length * 100).toFixed(1) : '0.0', 0, '%')}<div class="sub">${verified} of ${active.length}</div></div>
    <div class="p"><h2>Reconciled</h2>${ro(reconPct == null ? '—' : reconPct.toFixed(1), 0, reconPct == null ? '' : '%')}<div class="sub">${lastRun ? `${lastRun.ref}, ${dOnly(lastRun.at)}` : 'No run yet'}</div></div>
    <div class="p"><h2>Open exceptions</h2>${ro(exc.length, 3, '', exc.length ? 'amber' : '')}<div class="sub">${overdueExc.length} older than 14 days</div></div>
    <div class="p"><h2>SLA standard</h2>${ro(comp.standard.pct == null ? '—' : comp.standard.pct.toFixed(0), 0, comp.standard.pct == null ? '' : '%')}<div class="sub">Target ${S.config.sla.standard.achievement}% · ${openT.length} open tickets</div></div>
  </div>` : ''}
  <div class="bay w21">
    <div class="p"><h2>What management is asking</h2><div class="qa">
      <div>How many assets do we have?</div><div><a href="#/assets">${active.length}</a> in use · ${A.length - active.length} disposed/planned</div>
      <div>What are they worth?</div><div>${money(value)} cost · ${money(nbv)} carrying</div>
      <div>How many have been physically verified?</div><div>${verified} in the last 12 months (${pct(active.length ? verified / active.length * 100 : 0, 1)})</div>
      <div>How many are missing?</div><div><a href="#/exceptions?type=MISSING">${missing}</a></div>
      <div>How many financial discrepancies exist?</div><div><a href="#/exceptions?fin=1">${finExc.length}</a> open</div>
      <div>New assets this financial year (${fy.label})?</div><div>${newAssets}</div>
      <div>Are we meeting our SLA?</div><div>${comp.standard.pct == null ? 'No closed tickets' : `Standard ${pct(comp.standard.pct)} vs ${S.config.sla.standard.achievement}% · Exec ${pct(comp.executive.pct)} vs ${S.config.sla.executive.achievement}%`}</div>
      <div>Is the system available?</div><div>${navigator.onLine ? 'Online' : 'Offline'} · audit chain ${chain.ok ? 'intact' : '<span class="badc">BROKEN</span>'}</div>
      <div>What actions are overdue?</div><div>${overdueExc.length} exceptions &gt; 14 days · ${breached.length} SLA breaches</div>
    </div></div>
    <div class="p"><h2>Needs executive attention</h2>${risks.length ? `<ol class="tl">${risks.map(r => `<li style="grid-template-columns:1fr"><a href="${r[1]}">${esc(r[0])}</a></li>`).join('')}</ol>` : '<div class="empty">No material risks detected in the current data.</div>'}</div>
  </div>
  <div class="bay c2">
    <div class="p"><h2>Verification coverage by department <span class="aside">% verified in 12 months</span></h2>${bars(byDept, { max: 100, cls: 'g', fmt: v => v.toFixed(0) + '%' })}</div>
    <div class="p"><h2>Open exceptions by type</h2>${bars(byType)}</div>
    <div class="p"><h2>Asset condition</h2>${bars(byCond)}</div>
    <div class="p"><h2>Value by category</h2>${bars(byCat, { cls: 'b', fmt: moneyM })}</div>
  </div>
  ${S.projects.filter(p => p.status === 'ACTIVE').map(p => { const st = projectStats(p); return `<div class="bay"><div class="p"><h2>${esc(p.name)} <span class="aside"><a href="#/verification/${p.id}">Open project</a></span></h2>
    ${stack([{ label: 'Verified', value: st.verified, color: C.ok }, { label: 'Not yet verified', value: st.notVerified, color: C.ghost }])}
    <div class="sub">${st.pct.toFixed(1)}% · ${st.location} location, ${st.custodian} custodian, ${st.condition} condition exceptions · ${st.discovered} unknown tags · ends ${dOnly(p.end)}</div></div></div>`; }).join('')}
  `);
}

/* ---------- approvals inbox ---------- */
function vApprovals() {
  const u = me();
  const aps = S.approvals.filter(a => a.status === 'PENDING' && inScope(assetById(a.assetId)));
  const mv = S.movements.filter(m => m.status === 'REQUESTED' && inScope(assetById(m.assetId)));
  const ex = can('exc.view') ? S.exceptions.filter(x => x.status === 'PENDING APPROVAL') : [];
  const hist = S.approvals.filter(a => a.status !== 'PENDING' && inScope(assetById(a.assetId))).slice(-15).reverse();
  const apCols = [
    { h: 'Ref', v: a => `<span class="mono">${a.ref}</span>` }, { h: 'Asset', v: a => { const x = assetById(a.assetId); return `<a href="#/assets/${x.id}">${esc(x.assetNo)}</a> ${esc(x.description)}`; } },
    { h: 'Request', v: a => a.kind === 'create' ? 'Register new asset' : a.kind === 'lifecycle' ? `Status → ${esc(a.payload.to)}` : `Value change: ${Object.entries(a.payload).map(([k, v]) => `${k} → ${k === 'acqCost' ? money(v) : esc(v)}`).join(', ')}` },
    { h: 'Reason', v: a => esc(a.reason) }, { h: 'Requested', v: a => `${esc(userName(a.requestedBy))}<div class="ghost mono">${dt(a.at)}</div>` },
    { h: '', v: a => can('asset.approve') && a.requestedBy !== u.id ? `<button class="btn sm pri" data-act="approval" data-id="${a.id}" data-ok="1">Approve</button> <button class="btn sm" data-act="approval" data-id="${a.id}" data-ok="0">Reject</button>` : `<span class="ghost">${a.requestedBy === u.id ? 'Your request' : 'Approver only'}</span>` },
  ];
  return page('My approvals', '', `
    <div class="bay"><div class="p"><h2>Asset approvals <span class="aside">Creation, disposal, retirement and value changes need a second person</span></h2>${table('ap', aps, apCols, { empty: 'No asset approvals pending' })}</div></div>
    <div class="bay c2">
      <div class="p"><h2>Movements awaiting approval</h2>${table('apmv', mv, [{ h: 'Ref', v: m => `<a href="#/movements" class="mono">${m.ref}</a>` }, { h: 'Asset', v: m => esc(assetById(m.assetId).assetNo) }, { h: 'To', v: m => esc(locName(m.toLocation)) }, { h: 'By', v: m => esc(userName(m.requestedBy)) }], { empty: 'None' })}</div>
      <div class="p"><h2>Exception resolutions awaiting approval</h2>${table('apex', ex, [{ h: 'Ref', v: x => `<span class="mono">${x.ref}</span>` }, { h: 'Issue', v: x => esc(EXC_TYPES[x.type]) }, { h: 'Proposed by', v: x => esc(userName(x.resolution?.by)) }], { href: x => '#/exceptions/' + x.id, empty: 'None' })}</div>
    </div>
    <div class="bay"><div class="p"><h2>Recently decided</h2>${table('aph', hist, [{ h: 'Ref', v: a => `<span class="mono">${a.ref}</span>` }, { h: 'Asset', v: a => esc(assetById(a.assetId).assetNo) }, { h: 'Kind', v: a => esc(a.kind) }, { h: 'Outcome', v: a => chip(a.status) }, { h: 'Decided by', v: a => esc(userName(a.decidedBy)) }, { h: 'When', v: a => `<span class="mono">${dt(a.decidedAt)}</span>` }], { empty: 'No decisions yet' })}</div></div>`);
}

/* ---------- asset register ---------- */
const af = { q: '', dept: '', loc: '', cat: '', status: '', verif: '', cond: '' };
function filteredAssets() {
  const q = norm(af.q);
  return visibleAssets().filter(a =>
    (!q || [a.assetNo, a.barcode, a.serial, a.rfid, a.description, a.custodian, a.manufacturer, a.model, locName(a.location)].some(v => norm(v).includes(q))) &&
    (!af.dept || a.dept === af.dept) && (!af.loc || a.location === af.loc) && (!af.cat || a.category === af.cat) &&
    (!af.status || a.status === af.status) && (!af.verif || a.verifStatus === af.verif) && (!af.cond || a.condition === af.cond));
}
function vAssets() {
  if (!can('asset.view')) return deny('the asset register');
  const rows = filteredAssets();
  const total = rows.reduce((s, a) => s + a.acqCost, 0);
  return page('Asset register', `${can('asset.create') ? '<a class="btn pri" href="#/assets/create">Register asset</a>' : ''}${saveBtn('export-assets', 'Export CSV')}`, `
  <div class="bay"><div class="p">
    <div class="filters" data-filter="assets">
      <input type="search" name="q" value="${esc(af.q)}" placeholder="Asset no., barcode, serial, RFID, description, custodian…" aria-label="Filter assets">
      <select name="dept" aria-label="Department">${deptOpts(af.dept).replace('>—<', '>All departments<')}</select>
      <select name="loc" aria-label="Location">${locOpts(af.loc).replace('>—<', '>All locations<')}</select>
      <select name="cat" aria-label="Category">${opts(S.config.categories.map(c => c.name), af.cat, 'All categories')}</select>
      <select name="status" aria-label="Lifecycle status">${opts(LIFECYCLE, af.status, 'All statuses')}</select>
      <select name="verif" aria-label="Verification">${opts(['VERIFIED', 'NOT VERIFIED', 'MISSING'], af.verif, 'Any verification')}</select>
      <select name="cond" aria-label="Condition">${opts(S.config.conditions, af.cond, 'Any condition')}</select>
    </div>
    <div class="sub" style="margin:-2px 0 8px">${rows.length} assets · ${money(total)} at cost</div>
    ${table('assets', rows, [
      { h: 'Asset no.', v: a => `<a class="mono" href="#/assets/${a.id}">${esc(a.assetNo)}</a>${a.pending ? ' <span class="chip warn">awaiting approval</span>' : ''}${a.rejected ? ' <span class="chip bad">rejected</span>' : ''}`, sort: a => a.assetNo },
      { h: 'Description', v: a => `${esc(a.description)}<div class="ghost">${esc(a.manufacturer)} ${esc(a.model)} · S/N ${esc(a.serial || '—')}</div>`, sort: a => a.description },
      { h: 'Location', v: a => esc(locName(a.location)), sort: a => locName(a.location) },
      { h: 'Custodian', v: a => esc(a.custodian || '—'), sort: a => a.custodian },
      { h: 'Status', v: a => chip(a.status), sort: a => a.status },
      { h: 'Condition', v: a => esc(a.condition), sort: a => a.condition },
      { h: 'Verified', v: a => `${chip(a.verifStatus)}<div class="ghost mono">${dOnly(a.lastVerified)}</div>`, sort: a => a.lastVerified || '' },
      { h: 'Cost', v: a => money(a.acqCost), num: 1, sort: a => a.acqCost },
    ], { href: a => '#/assets/' + a.id, defaultSort: [0, 1] })}
  </div></div>`);
}
function vAsset(id) {
  const a = assetById(id);
  if (!a || !can('asset.view')) return deny('this asset');
  if (!inScope(a)) return deny(`asset outside your scope`);
  const hist = S.audit.filter(e => e.entityId === a.id || (e.entity === 'exception' && S.exceptions.find(x => x.ref === e.entityId)?.assetId === a.id)).slice().reverse();
  const vers = S.verifications.filter(v => v.assetId === a.id).slice().reverse();
  const exc = S.exceptions.filter(x => x.assetId === a.id);
  const moves = S.movements.filter(m => m.assetId === a.id);
  const pendingAp = S.approvals.filter(x => x.assetId === a.id && x.status === 'PENDING');
  const next = (TRANSITIONS[a.status] || []);
  const kv = (k, v) => `<div>${k}</div><div>${v || '<span class="ghost">—</span>'}</div>`;
  return page(`${a.assetNo} · ${a.description}`, `
    ${can('asset.edit') && !a.rejected ? `<a class="btn" href="#/assets/${a.id}/edit">Edit</a>` : ''}
    ${can('asset.edit') && next.length && !a.pending ? `<button class="btn" data-act="transition" data-id="${a.id}">Change status</button>` : ''}
    ${can('move.request') && isActive(a) && !a.pending ? `<a class="btn" href="#/movements?asset=${a.id}">Request move</a>` : ''}
    ${can('ticket.create') ? `<a class="btn" href="#/incidents/create?asset=${a.id}&type=Maintenance%20Request">Log maintenance</a>` : ''}`, `
    ${pendingAp.length ? `<div class="note warn">${pendingAp.map(p => `${p.ref}: ${p.kind === 'lifecycle' ? 'status → ' + esc(p.payload.to) : p.kind} awaiting approval (requested by ${esc(userName(p.requestedBy))}).`).join('<br>')}</div>` : ''}
    <div class="bay c4">
      <div class="p"><h2>Status</h2>${chip(a.status)} ${chip(a.verifStatus)}<div class="sub">Condition: ${esc(a.condition)}</div></div>
      <div class="p"><h2>Cost</h2>${ro(money(a.acqCost), 0, '', 'sm')}<div class="sub">Acquired ${dOnly(a.acqDate)}</div></div>
      <div class="p"><h2>Carrying value</h2>${ro(money(bookValue(a)), 0, '', 'sm')}<div class="sub">Straight-line, ${a.usefulLife}-year life</div></div>
      <div class="p"><h2>Last verified</h2>${ro(dOnly(a.lastVerified), 0, '', 'sm')}<div class="sub">Next due ${dOnly(a.nextVerification)}</div></div>
    </div>
    <div class="bay c3">
      <div class="p"><h2>Identification</h2><div class="kv">${kv('Asset number', `<span class="mono">${esc(a.assetNo)}</span>`)}${kv('Barcode', `<span class="mono">${esc(a.barcode)}</span>`)}${kv('RFID (EPC)', `<span class="mono">${esc(a.rfid)}</span>`)}${kv('Serial', `<span class="mono">${esc(a.serial)}</span>`)}${kv('Category', esc(a.category))}${kv('Manufacturer / model', esc(`${a.manufacturer} ${a.model}`))}${kv('Ownership', esc(a.ownership))}${S.config.customFields.map(c => kv(esc(c.label), esc(a.custom?.[c.key]))).join('')}</div></div>
      <div class="p"><h2>Responsibility &amp; place</h2><div class="kv">${kv('Department', esc(deptName(a.dept)))}${kv('Cost centre', esc(ccName(a.costCentre)))}${kv('Location', esc(locName(a.location)))}${kv('Sub-location', esc(a.subLocation))}${kv('Custodian', esc(a.custodian))}${kv('Previous custodian', esc(a.prevCustodian))}${kv('Previous location', a.prevLocation ? esc(locName(a.prevLocation)) : '')}</div></div>
      <div class="p"><h2>Financial &amp; procurement</h2><div class="kv">${kv('GL account', `<span class="mono">${esc(a.glAccount)}</span>`)}${kv('Financial ref', `<span class="mono">${esc(a.finRef)}</span>`)}${kv('Supplier', esc(a.supplier))}${kv('Purchase order', esc(a.po))}${kv('Invoice', esc(a.invoice))}${kv('Warranty ends', dOnly(a.warrantyEnd))}${kv('Notes', esc(a.notes))}</div></div>
    </div>
    <div class="bay c2">
      <div class="p"><h2>Verification history</h2>${table('av' + a.id, vers, [{ h: 'When', v: v => `<span class="mono">${dt(v.scannedAt)}</span>` }, { h: 'Result', v: v => chip(v.status) }, { h: 'Found at', v: v => esc(locName(v.location)) }, { h: 'Condition', v: v => esc(v.condition) }, { h: 'By', v: v => esc(userName(v.by)) }, { h: 'Method', v: v => esc(v.method) }], { empty: 'Never verified', pageSize: 8 })}
        ${vers.some(v => v.photos?.length) ? `<div class="thumbs">${vers.flatMap(v => v.photos || []).map(p => `<img src="${p}" alt="Verification photo">`).join('')}</div>` : ''}</div>
      <div class="p"><h2>Exceptions</h2>${table('ae' + a.id, exc, [{ h: 'Ref', v: x => `<span class="mono">${x.ref}</span>` }, { h: 'Issue', v: x => esc(EXC_TYPES[x.type]) }, { h: 'Status', v: x => chip(x.status) }], { href: x => '#/exceptions/' + x.id, empty: 'No exceptions', pageSize: 8 })}</div>
      <div class="p"><h2>Lifecycle &amp; movements</h2><ol class="tl">${[...(a.lifecycle || []).map(l => ({ at: l.at, t: `${l.from} → ${l.to}${l.approved ? ' (approved)' : ''} — ${l.reason || ''}` })), ...moves.map(m => ({ at: m.requestedAt, t: `${m.ref} ${m.status}: ${locName(m.fromLocation)} → ${locName(m.toLocation)}` })), ...(a.conditionHistory || []).map(c => ({ at: c.at, t: `Condition ${c.from} → ${c.to} (${c.source})` }))].sort((x, y) => y.at.localeCompare(x.at)).map(e => `<li><time>${dt(e.at)}</time><span>${esc(e.t)}</span></li>`).join('') || '<li style="grid-template-columns:1fr" class="ghost">No lifecycle events recorded</li>'}</ol></div>
      <div class="p"><h2>Audit trail <span class="aside">who · what · from → to · why</span></h2><ol class="tl">${hist.slice(0, 40).map(e => `<li><time>${dt(e.at)}</time><span><b>${esc(e.user)}</b> ${esc(e.action)}${e.changes.map(c => ` · ${esc(c.field)}: <span class="ghost">${esc(c.from)}</span> → ${esc(c.to)}`).join('')}${e.reason ? ` <span class="muted">— ${esc(e.reason)}</span>` : ''} <span class="ghost">[${esc(e.source)}]</span></span></li>`).join('')}</ol></div>
    </div>`, `<a href="#/assets">Asset register</a> / ${esc(a.category)}`);
}
function vAssetForm(id) {
  const a = id ? assetById(id) : null;
  if (id && (!a || !inScope(a))) return deny('this asset');
  if (!can(a ? 'asset.edit' : 'asset.create')) return deny(a ? 'editing assets' : 'registering assets');
  const v = a || { assetNo: nextFreeAssetNo(), status: 'REGISTERED', condition: 'New', ownership: 'Owned', usefulLife: 5, custom: {} };
  const inp = (n, type = 'text', req = false, extra = '') => `<input type="${type}" name="${n}" value="${esc(v[n] ?? '')}" ${req ? 'required' : ''} ${extra}>`;
  return page(a ? `Edit ${a.assetNo}` : 'Register asset', '', `
  <form class="bay" data-form="asset" data-id="${a?.id || ''}"><div class="p">
    ${a ? '<div class="note">Changes to cost, acquisition date or useful life are financial values: they are sent for approval rather than applied. Every other change is applied and recorded with your reason.</div>' : '<div class="note">New assets are held as <b>awaiting approval</b> until a second authorised person approves them.</div>'}
    <div class="form">
      ${f('Asset number <em>*</em>', inp('assetNo', 'text', true, 'pattern="AST-\\d{6}" title="AST- followed by 6 digits"'))}
      ${f('Barcode <em>*</em>', inp('barcode', 'text', true))}
      ${f('RFID EPC', inp('rfid'))}
      ${f('Serial number', inp('serial'))}
      ${f('Description <em>*</em>', inp('description', 'text', true), 'wide')}
      ${f('Category <em>*</em>', `<select name="category" required>${opts(S.config.categories.map(c => c.name), v.category, '—')}</select>`, '', 'Sets GL account and useful life when blank')}
      ${f('Manufacturer', inp('manufacturer'))}${f('Model', inp('model'))}
      ${f('Acquisition date <em>*</em>', inp('acqDate', 'date', true))}
      ${f('Acquisition cost (R) <em>*</em>', inp('acqCost', 'number', true, 'min="0" step="0.01"'))}
      ${f('Useful life (years)', inp('usefulLife', 'number', false, 'min="1" max="50"'))}
      ${f('GL account', inp('glAccount'))}${f('Financial system ref', inp('finRef'))}
      ${f('Department <em>*</em>', `<select name="dept" required>${deptOpts(v.dept)}</select>`)}
      ${f('Cost centre <em>*</em>', `<select name="costCentre" required>${ccOpts(v.costCentre)}</select>`)}
      ${f('Location <em>*</em>', `<select name="location" required>${locOpts(v.location)}</select>`)}
      ${f('Sub-location', inp('subLocation'))}${f('Custodian', inp('custodian'))}
      ${f('Condition', `<select name="condition">${opts(S.config.conditions, v.condition)}</select>`)}
      ${f('Ownership', `<select name="ownership">${opts(['Owned', 'Leased', 'Donated', 'Third-party'], v.ownership)}</select>`)}
      ${!a ? f('Initial status', `<select name="status">${opts(['PLANNED', 'PROCURED', 'RECEIVED', 'REGISTERED', 'TAGGED', 'ASSIGNED', 'IN SERVICE'], v.status)}</select>`) : ''}
      ${f('Supplier', inp('supplier'))}${f('Purchase order', inp('po'))}${f('Invoice ref', inp('invoice'))}${f('Warranty end', inp('warrantyEnd', 'date'))}
      ${S.config.customFields.map(c => f(esc(c.label), `<input type="text" name="custom.${esc(c.key)}" value="${esc(v.custom?.[c.key] || '')}">`)).join('')}
      ${f('Notes', `<textarea name="notes">${esc(v.notes || '')}</textarea>`, 'wide')}
      ${f('Reason for this change <em>*</em>', `<input type="text" name="_reason" required placeholder="${a ? 'e.g. Custodian corrected after HR transfer' : 'e.g. Delivered against PO-26101'}">`, 'wide', 'Recorded in the audit trail')}
    </div>
    <div class="formbar"><button class="btn pri">${a ? 'Save changes' : 'Submit for approval'}</button><a class="btn" href="${a ? '#/assets/' + a.id : '#/assets'}">Cancel</a></div>
  </div></form>`, `<a href="#/assets">Asset register</a>`);
}
function nextFreeAssetNo() { const max = Math.max(0, ...S.assets.map(a => +String(a.assetNo).replace(/\D/g, '') || 0)); return 'AST-' + String(max + 1).padStart(6, '0'); }

/* ---------- verification ---------- */
function vProjects() {
  if (!allowed('verify.run|verify.manage|asset.view')) return deny('verification');
  const mine = me().role === 'verifier';
  const list = S.projects.filter(p => !mine || p.team.includes(me().id));
  return page('Verification projects', can('verify.manage') ? '<a class="btn pri" href="#/verification/create">New campaign</a>' : '', `
  <div class="bay"><div class="p">${table('proj', list, [
    { h: 'Ref', v: p => `<span class="mono">${p.ref}</span>` }, { h: 'Campaign', v: p => `<a href="#/verification/${p.id}">${esc(p.name)}</a>` },
    { h: 'Window', v: p => `<span class="mono">${dOnly(p.start)} → ${dOnly(p.end)}</span>` }, { h: 'Status', v: p => chip(p.status) },
    { h: 'Progress', v: p => { const s = projectStats(p); return `<div class="bar" style="grid-template-columns:1fr 54px"><span class="trk"><i class="g" style="width:${s.pct}%"></i></span><span class="v">${s.pct.toFixed(0)}%</span></div>`; } },
    { h: 'Verified', v: p => projectStats(p).verified, num: 1 }, { h: 'In scope', v: p => projectStats(p).total, num: 1 },
    { h: '', v: p => p.status === 'ACTIVE' && can('verify.run') ? `<a class="btn sm pri" href="#/verification/${p.id}/scan">Scan</a>` : '' },
  ], { href: p => '#/verification/' + p.id, empty: mine ? 'You are not assigned to any campaign' : 'No campaigns yet' })}</div></div>`);
}
function vProjectForm() {
  if (!can('verify.manage')) return deny('creating verification campaigns');
  const box = (name, list) => `<div class="checks">${list.map(([v, l]) => `<label><input type="checkbox" name="${name}" value="${esc(v)}"> ${esc(l)}</label>`).join('')}</div>`;
  return page('New verification campaign', '', `<form class="bay" data-form="project"><div class="p"><div class="form">
    ${f('Campaign name <em>*</em>', `<input type="text" name="name" required value="${new Date().getFullYear()} Annual Asset Verification">`, 'wide')}
    ${f('Start <em>*</em>', '<input type="date" name="start" required>')}${f('End <em>*</em>', '<input type="date" name="end" required>')}
    ${f('Departments', box('depts', S.departments.map(d => [d.id, d.name])), 'wide', 'None ticked = all')}
    ${f('Locations', box('locations', S.locations.map(l => [l.id, l.name])), 'wide', 'None ticked = all')}
    ${f('Asset categories', box('categories', S.config.categories.map(c => [c.name, c.name])), 'wide', 'None ticked = all')}
    ${f('Verification team <em>*</em>', box('team', S.users.filter(u => can('verify.run', u)).map(u => [u.id, u.name])), 'wide')}
    ${f('Rules', `<div class="checks"><label><input type="checkbox" name="requirePhotoForDamage" checked> Photo required for damaged/poor condition</label><label><input type="checkbox" name="requireCustodian" checked> Custodian must be confirmed</label></div>`, 'wide')}
  </div><div class="formbar"><button class="btn pri">Create campaign</button><a class="btn" href="#/verification">Cancel</a></div></div></form>`, '<a href="#/verification">Verification</a>');
}
function vProject(id) {
  const p = S.projects.find(x => x.id === id); if (!p) return deny('this project');
  const s = projectStats(p);
  const recent = s.recs.slice().reverse();
  const daily = {}; s.recs.filter(r => r.status !== 'DUPLICATE').forEach(r => { const d = r.scannedAt.slice(0, 10); daily[d] = (daily[d] || 0) + 1; });
  const days = Object.entries(daily).sort().slice(-14).map(([d, n]) => ({ label: d, value: n, cls: 'g' }));
  const byLoc = S.locations.map(l => { const sc = projectScope(p).filter(a => a.location === l.id); const ver = sc.filter(a => s.recs.some(r => r.assetId === a.id && ['VERIFIED', 'DISCREPANCY'].includes(r.status))).length; return { label: l.name, value: sc.length ? ver / sc.length * 100 : 0, n: sc.length }; }).filter(x => x.n);
  const outstanding = projectScope(p).filter(a => !s.recs.some(r => r.assetId === a.id && ['VERIFIED', 'DISCREPANCY'].includes(r.status)));
  const cell = (label, n, link) => `<div class="p"><h2>${label}</h2>${link ? `<a href="${link}" style="text-decoration:none">${ro(n, 3)}</a>` : ro(n, 3)}</div>`;
  return page(p.name, `${p.status === 'ACTIVE' && can('verify.run') && p.team.includes(me().id) ? `<a class="btn pri" href="#/verification/${p.id}/scan">Open scan station</a>` : ''}
    ${p.status === 'ACTIVE' && can('verify.manage') ? `<button class="btn danger" data-act="close-project" data-id="${p.id}">Close &amp; flag missing</button>` : ''}`, `
    <div class="note">${chip(p.status)} ${dOnly(p.start)} → ${dOnly(p.end)} · scope: ${p.depts.length ? p.depts.map(deptName).join(', ') : 'all departments'}; ${p.locations.length ? p.locations.map(locName).join(', ') : 'all locations'}; ${p.categories.length ? p.categories.join(', ') : 'all categories'} · team: ${p.team.map(userName).join(', ')}</div>
    <div class="bay"><div class="p"><h2>Progress <span class="aside">${s.pct.toFixed(1)}% of ${s.total}</span></h2>${stack([{ label: 'Verified clean', value: s.verified - s.recs.filter(r => r.status === 'DISCREPANCY').length, color: C.ok }, { label: 'Verified with discrepancy', value: s.recs.filter(r => r.status === 'DISCREPANCY').length, color: C.amber }, { label: 'Not verified', value: s.notVerified, color: C.ghost }])}</div></div>
    <div class="bay c6">
      ${cell('Total in scope', s.total)}${cell('Verified', s.verified)}${cell('Not verified', s.notVerified)}${cell('Missing', s.missing, `#/exceptions?type=MISSING&project=${p.id}`)}${cell('Newly discovered', s.discovered, `#/exceptions?type=UNKNOWN&project=${p.id}`)}${cell('Location mismatch', s.location, `#/exceptions?type=LOCATION&project=${p.id}`)}
      ${cell('Custodian mismatch', s.custodian, `#/exceptions?type=CUSTODIAN&project=${p.id}`)}${cell('Condition issue', s.condition, `#/exceptions?type=CONDITION&project=${p.id}`)}${cell('Duplicate scans', s.duplicate)}${cell('Conflicts', s.conflicts, `#/exceptions?type=SYNC_CONFLICT&project=${p.id}`)}${cell('Pending reconciliation', s.pendingRecon, `#/exceptions?project=${p.id}`)}${cell('Reconciled', s.reconciled)}
    </div>
    <div class="bay c2">
      <div class="p"><h2>Daily progress</h2>${bars(days)}</div>
      <div class="p"><h2>Coverage by location</h2>${bars(byLoc, { max: 100, cls: 'g', fmt: v => v.toFixed(0) + '%' })}</div>
      <div class="p"><h2>Latest scans</h2>${table('pr' + p.id, recent, [{ h: 'When', v: r => `<span class="mono">${dt(r.scannedAt)}</span>` }, { h: 'Asset', v: r => r.assetId ? `<a href="#/assets/${r.assetId}">${esc(assetById(r.assetId)?.assetNo)}</a>` : `<span class="mono">${esc(r.code)}</span>` }, { h: 'Result', v: r => chip(r.status) + (r.discrepancies.length ? ` <span class="ghost">${esc(r.discrepancies.join(', '))}</span>` : '') }, { h: 'By', v: r => esc(userName(r.by)) }], { pageSize: 10 })}</div>
      <div class="p"><h2>Still to verify</h2>${table('po' + p.id, outstanding, [{ h: 'Asset', v: a => `<a class="mono" href="#/assets/${a.id}">${esc(a.assetNo)}</a>` }, { h: 'Description', v: a => esc(a.description) }, { h: 'Expected at', v: a => esc(locName(a.location)), sort: a => locName(a.location) }, { h: 'Custodian', v: a => esc(a.custodian) }], { pageSize: 10, defaultSort: [2, 1] })}</div>
    </div>`, '<a href="#/verification">Verification</a>');
}

/* scan station: device adapters → one handleScan() */
const scan = { location: '', dept: '', current: null, photos: [], camera: null, serial: null, lastResult: null };
const ScannerAdapters = {
  wedge: { name: 'Keyboard-wedge scanner (USB/Bluetooth barcode, QR and UHF RFID readers in HID mode)', supported: () => true },
  // The claude.ai viewer refuses camera and serial access, so these adapters only run in a direct deployment.
  camera: { name: 'Device camera (barcode + QR via BarcodeDetector)', supported: () => !inViewer && 'BarcodeDetector' in window && !!navigator.mediaDevices?.getUserMedia },
  serial: { name: 'Serial RFID reader (Web Serial, line-delimited EPC)', supported: () => !inViewer && 'serial' in navigator },
};
function vScan(id) {
  const p = S.projects.find(x => x.id === id);
  if (!p) return deny('this project');
  if (!can('verify.run')) return deny('performing verification');
  if (!p.team.includes(me().id)) return page('Scan station', '', `<div class="note warn">You are not on the team for ${esc(p.name)}. Ask the asset manager to add you.</div>`);
  if (p.status !== 'ACTIVE') return page('Scan station', '', `<div class="note">This campaign is ${esc(p.status)}.</div>`);
  const locs = p.locations.length ? S.locations.filter(l => p.locations.includes(l.id)) : S.locations;
  const depts = p.depts.length ? S.departments.filter(d => p.depts.includes(d.id)) : S.departments;
  const cur = scan.current;
  const a = cur?.assetId ? assetById(cur.assetId) : null;
  const already = a && (S.verifications.find(v => v.projectId === p.id && v.assetId === a.id && v.status !== 'DUPLICATE') || deviceQueue.find(v => v.projectId === p.id && v.assetId === a.id));
  afterRender.push(() => { const i = $('#scaninput'); if (i && !cur) i.focus(); });
  const qMine = deviceQueue.filter(v => v.projectId === p.id);
  const sessionCount = S.verifications.filter(v => v.projectId === p.id && v.by === me().id && v.scannedAt && ymd(new Date(v.scannedAt)) === ymd(new Date())).length;
  return page('Scan station', `<a class="btn" href="#/verification/${p.id}">Project</a>`, `
  <div class="bay w21">
    <div class="p">
      <div class="form" style="margin-bottom:12px">
        ${f('1 · Department', `<select data-scan="dept">${opts(depts.map(d => [d.id, d.name]), scan.dept, 'Any department')}</select>`)}
        ${f('2 · Location you are standing in <em>*</em>', `<select data-scan="location" required>${opts(locs.map(l => [l.id, `${l.code} · ${l.name}`]), scan.location, 'Choose location')}</select>`)}
      </div>
      <form data-form="scan" class="scanbox"><label class="sr-only" for="scaninput">Scan or type asset tag</label>
        <input id="scaninput" name="code" autocomplete="off" placeholder="${scan.location ? 'Scan barcode / QR / RFID, or type asset no.' : 'Choose a location first'}" ${scan.location ? '' : 'disabled'}>
        <button class="btn pri" ${scan.location ? '' : 'disabled'}>Look up</button></form>
      <div class="formbar">
        ${ScannerAdapters.camera.supported() ? `<button class="btn" data-act="camera" ${scan.location ? '' : 'disabled'}>${scan.camera ? 'Stop camera' : 'Scan with camera'}</button>` : ''}
        ${ScannerAdapters.serial.supported() ? `<button class="btn" data-act="serial">${scan.serial ? 'RFID reader connected' : 'Connect RFID reader'}</button>` : ''}
        <span class="ghost" style="font-size:12px">USB/Bluetooth scanners type straight into the field above.</span>
      </div>
      <div id="camwrap">${scan.camera ? '<video class="cam" id="cam" playsinline muted></video>' : ''}</div>
      ${scan.lastResult ? `<div class="note ${scan.lastResult.kind}" style="margin-top:12px">${scan.lastResult.text}</div>` : ''}
      ${cur ? (a ? `
      <form data-form="verify" style="margin-top:14px">
        <h2 class="label">3 · Asset identified (${esc(cur.method)})</h2>
        ${already ? `<div class="note warn">Already verified in this campaign ${already.scannedAt ? 'on ' + dt(already.scannedAt) : '(waiting to sync)'}. Submitting again records a duplicate; different findings raise a conflict exception.</div>` : ''}
        ${['RETIRED', 'DISPOSED'].includes(a.status) ? `<div class="note bad">Register status is ${esc(a.status)}. Submitting will raise a "retired asset still present" exception.</div>` : ''}
        <div class="kv" style="margin-bottom:12px"><div>Asset</div><div><b class="mono">${esc(a.assetNo)}</b> ${esc(a.description)}</div><div>Make / serial</div><div>${esc(a.manufacturer)} ${esc(a.model)} · <span class="mono">${esc(a.serial)}</span></div>
          <div>Register location</div><div>${esc(locName(a.location))} ${a.location !== scan.location ? '<span class="chip warn">differs from where you are</span>' : '<span class="chip ok">matches</span>'}</div>
          <div>Department</div><div>${esc(deptName(a.dept))}</div></div>
        <div class="form">
          ${f('4 · Physically present', `<label class="checks"><input type="checkbox" name="present" checked required> I can see and touch this asset</label>`)}
          ${f('5 · Location confirmed', `<label class="checks"><input type="checkbox" name="locok" ${a.location === scan.location ? 'checked' : ''}> ${a.location === scan.location ? 'Matches register' : 'Record where it actually is'}</label>`, '', a.location === scan.location ? '' : `Will be recorded at ${esc(locName(scan.location))}`)}
          ${f('6 · Condition', `<select name="condition">${opts(S.config.conditions.filter(c => !['Missing', 'Disposed'].includes(c)), a.condition)}</select>`)}
          ${f('7 · Responsible person', `<input type="text" name="custodian" value="${esc(a.custodian)}" ${p.rules.requireCustodian ? 'required' : ''}>`, '', 'Change it if someone else has the asset')}
          ${f('8 · Photographs', `<input type="file" accept="image/*" capture="environment" data-photo multiple>`, '', p.rules.requirePhotoForDamage ? 'Required when condition is Poor or worse' : '')}
          ${f('9 · Notes / discrepancies', '<textarea name="notes"></textarea>', 'wide')}
        </div>
        ${scan.photos.length ? `<div class="thumbs">${scan.photos.map(ph => `<img src="${ph}" alt="Captured photo">`).join('')}</div>` : ''}
        <div class="formbar"><button class="btn pri">10 · Submit verification</button><button type="button" class="btn" data-act="scan-cancel">Wrong asset — cancel</button></div>
      </form>` : `
      <form data-form="verify-unknown" style="margin-top:14px">
        <h2 class="label">Unknown tag: <span class="mono amber">${esc(cur.code)}</span></h2>
        <div class="note warn">This tag is not in the asset register. Record what you found; an "unregistered asset" exception is raised for the asset manager.</div>
        <div class="form">
          ${f('What is it? <em>*</em>', '<input type="text" name="desc" required placeholder="e.g. HP LaserJet M404, grey">', 'wide')}
          ${f('Condition', `<select name="condition">${opts(S.config.conditions.slice(0, 8), 'Good')}</select>`)}
          ${f('With whom', '<input type="text" name="custodian">')}
          ${f('Photographs', `<input type="file" accept="image/*" capture="environment" data-photo multiple>`)}
        </div>
        ${scan.photos.length ? `<div class="thumbs">${scan.photos.map(ph => `<img src="${ph}" alt="Captured photo">`).join('')}</div>` : ''}
        <div class="formbar"><button class="btn pri">Record unknown asset</button><button type="button" class="btn" data-act="scan-cancel">Cancel</button></div>
      </form>`) : ''}
    </div>
    <div class="p sunk">
      <h2>Device sync</h2>
      <div class="kv"><div>Connection</div><div>${navigator.onLine ? '<span class="okc">Online</span>' : '<span class="badc">Offline</span>'}</div>
        <div>Queued on this device</div><div class="mono">${qMine.length}</div><div>Synced by you today</div><div class="mono">${sessionCount}</div></div>
      <div class="formbar"><button class="btn" data-act="sync" ${deviceQueue.length ? '' : 'disabled'}>Sync now</button>
        <label class="checks"><input type="checkbox" data-act="holdsync" ${S.session.holdSync ? 'checked' : ''}> Work offline (hold queue)</label></div>
      <p class="sub">Scans are written to this device first and survive a page reload or lost signal. The sync engine validates each one on arrival: duplicates are ignored, conflicting results and unknown tags become exceptions.</p>
      ${qMine.length ? `<table class="t" style="margin-top:8px"><tbody>${qMine.slice(-8).reverse().map(v => `<tr><td class="mono">${esc(v.assetId ? assetById(v.assetId)?.assetNo : v.code)}</td><td class="ghost mono">${dt(v.scannedAt)}</td></tr>`).join('')}</tbody></table>` : ''}
      <h2 style="margin-top:18px">Scanner adapters</h2>
      <div class="kv">${Object.values(ScannerAdapters).map(ad => `<div>${esc(ad.name)}</div><div>${ad.supported() ? '<span class="okc">available</span>' : `<span class="ghost">${inViewer ? 'not available in the shared view' : 'not supported by this browser'}</span>`}</div>`).join('')}</div>
    </div>
  </div>`, `<a href="#/verification">Verification</a> / <a href="#/verification/${p.id}">${esc(p.name)}</a>`);
}
function handleScan(code, method) {
  code = String(code || '').trim(); if (!code) return;
  if (!scan.location) { toast('Choose your location before scanning.', 'bad'); return; }
  const a = findByCode(code);
  if (a && !inScope(a)) { scan.lastResult = { kind: 'bad', text: 'Tag belongs to an asset outside your authorised scope.' }; audit('access.denied', 'asset', a.id, [], 'Scan outside scope'); save(); render(); return; }
  const kind = /^E2[0-9A-F]{20,}$/i.test(code) ? 'rfid' : method;
  scan.current = { code, assetId: a?.id || null, method: kind }; scan.photos = []; scan.lastResult = null;
  render();
}
async function startCamera() {
  try {
    const stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
    scan.camera = { stream }; render();
    const v = $('#cam'); v.srcObject = stream; await v.play();
    const det = new BarcodeDetector({ formats: ['qr_code', 'code_128', 'code_39', 'ean_13', 'ean_8', 'data_matrix', 'itf'] });
    const tick = async () => {
      if (!scan.camera) return;
      try { const r = await det.detect($('#cam')); if (r.length) { const code = r[0].rawValue; stopCamera(); handleScan(code, r[0].format === 'qr_code' ? 'qr' : 'barcode'); return; } } catch (e) { /* frame not ready */ }
      setTimeout(tick, 250);
    };
    tick();
  } catch (e) { scan.camera = null; toast('Camera unavailable: ' + e.message, 'bad'); render(); }
}
function stopCamera() { scan.camera?.stream.getTracks().forEach(t => t.stop()); scan.camera = null; }
async function connectSerial() {
  try {
    const port = await navigator.serial.requestPort();
    await port.open({ baudRate: 115200 });
    scan.serial = port; render(); toast('RFID reader connected. Tag reads arrive as scans.', 'ok');
    const reader = port.readable.pipeThrough(new TextDecoderStream()).getReader();
    let buf = '';
    for (;;) {
      const { value, done } = await reader.read(); if (done) break;
      buf += value; const lines = buf.split(/\r?\n/); buf = lines.pop();
      lines.map(l => l.trim()).filter(Boolean).forEach(l => { if (!scan.current) handleScan(l, 'rfid'); });
    }
  } catch (e) { scan.serial = null; if (e.name !== 'NotFoundError') toast('Reader error: ' + e.message, 'bad'); render(); }
}
function resizePhoto(file) {
  return new Promise((res, rej) => {
    if (!/^image\/(jpeg|png|webp|heic|heif)$/.test(file.type)) return rej(new Error('Only JPEG/PNG/WebP photos are accepted'));
    if (file.size > 15e6) return rej(new Error('Photo larger than 15 MB'));
    const img = new Image(), url = URL.createObjectURL(file);
    img.onload = () => { const s = Math.min(1, 480 / Math.max(img.width, img.height)); const c = document.createElement('canvas'); c.width = img.width * s; c.height = img.height * s; c.getContext('2d').drawImage(img, 0, 0, c.width, c.height); URL.revokeObjectURL(url); res(c.toDataURL('image/jpeg', 0.6)); };
    img.onerror = () => rej(new Error('Not a readable image')); img.src = url;
  });
}

/* ---------- reconciliation ---------- */
function vRecons() {
  if (!allowed('recon.run|exc.view')) return deny('reconciliation');
  return page('Reconciliation', can('recon.run') ? '<a class="btn pri" href="#/reconciliation/import">Import financial register</a>' : '', `
  <div class="note">Flow: <span class="mono">IMPORT → VALIDATE → NORMALISE → DUPLICATE CHECK → MATCH → RECONCILE → EXCEPTIONS → APPROVE</span>. The asset register is never overwritten by an import; differences become exceptions that need a second person to approve.</div>
  <div class="bay c2">
    <div class="p"><h2>Imports</h2>${table('imps', S.imports.slice().reverse(), [
      { h: 'Ref', v: i => `<span class="mono">${i.ref}</span>` }, { h: 'Name', v: i => esc(i.name) }, { h: 'Rows', v: i => `${i.valid}<span class="ghost">/${i.total}</span>`, num: 1 },
      { h: 'Imported', v: i => `<span class="mono">${dt(i.at)}</span>` },
      { h: '', v: i => can('recon.run') ? `<button class="btn sm pri" data-act="run-recon" data-id="${i.id}">Run reconciliation</button>` : '' }], { empty: 'No imports yet — import the financial asset register to begin' })}</div>
    <div class="p"><h2>Reconciliation runs</h2>${table('runs', S.recons.slice().reverse(), [
      { h: 'Ref', v: r => `<span class="mono">${r.ref}</span>` }, { h: 'Against', v: r => esc(S.imports.find(i => i.id === r.importId)?.name) },
      { h: 'Matched', v: r => pct(r.results.filter(x => ['EXACT', 'HIGH'].includes(x.confidence)).length / r.results.length * 100, 1), num: 1 },
      { h: 'Status', v: r => chip(r.status) }, { h: 'Run', v: r => `<span class="mono">${dt(r.at)}</span>` }], { href: r => '#/reconciliation/' + r.id, empty: 'No runs yet' })}</div>
  </div>`);
}
const imp = { stage: 'upload' };
function vImport() {
  if (!can('recon.run')) return deny('importing registers');
  const steps = ['UPLOAD', 'MAP COLUMNS', 'VALIDATE', 'APPROVE & IMPORT'];
  const at = { upload: 0, map: 1, validate: 2 }[imp.stage];
  let body = '';
  if (imp.stage === 'upload') {
    body = `<form class="p" data-form="import-upload"><div class="form">
      ${f('Import name <em>*</em>', `<input type="text" name="name" required value="Financial asset register ${new Date().toISOString().slice(0, 7)}">`)}
      ${f('Source type', `<select name="kind">${opts(['Financial Asset Register', 'General Ledger extract', 'Previous AFS register'], 'Financial Asset Register')}</select>`)}
      ${f('File (CSV' + (window.XLSX ? ', XLSX' : '') + ') <em>*</em>', `<input type="file" name="file" accept=".csv,text/csv${window.XLSX ? ',.xlsx,.xls' : ''}" required>`, 'wide', 'Max 10 MB. Formulas in cells are treated as text.')}
    </div><div class="formbar"><button class="btn pri">Read file</button></div></form>
    <div class="p sunk"><h2>No file to hand?</h2><p class="sub" style="max-width:68ch">Use a test financial register built from the current asset register with known differences planted in it: changed values and cost centres, rows missing on each side, a disposed asset still on the books, a duplicate line and an invalid amount. The engine should find every one.</p>
      <div class="formbar"><button type="button" class="btn pri" data-act="load-far">Load test register</button>${saveBtn('gen-far', 'Save it as CSV')}</div></div>`;
  } else if (imp.stage === 'map') {
    body = `<form class="p" data-form="import-map"><h2>Map columns <span class="aside">${imp.data.length} data rows · ${imp.headers.length} columns read from ${esc(imp.fileName)}</span></h2><div class="form">
      ${FIN_FIELDS.map(fl => f(esc(fl.label), `<select name="${fl.key}">${opts(imp.headers.map((h, i) => [i, h]), imp.mapping[fl.key], '(not in file)')}</select>`)).join('')}
    </div><h2 style="margin-top:16px">Preview</h2><div class="tablewrap"><table class="t"><thead><tr>${imp.headers.map(h => `<th>${esc(h)}</th>`).join('')}</tr></thead><tbody>${imp.data.slice(0, 5).map(r => `<tr>${r.map(c => `<td>${esc(c)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>
    <div class="formbar"><button class="btn pri">Validate</button><button type="button" class="btn" data-act="imp-reset">Start over</button></div></form>`;
  } else {
    const v = imp.validated, bad = v.filter(r => r.errors.length), warn = v.filter(r => r.warnings.length), dup = v.filter(r => r.duplicate);
    body = `<div class="p"><div class="bay c5" style="margin-bottom:12px">
      <div class="p"><h2>Total</h2>${ro(v.length, 3)}</div><div class="p"><h2>Valid</h2>${ro(v.length - bad.length, 3)}</div><div class="p"><h2>Invalid</h2>${ro(bad.length, 3, '', bad.length ? 'badc' : '')}</div><div class="p"><h2>Duplicates</h2>${ro(dup.length, 3)}</div><div class="p"><h2>Warnings</h2>${ro(warn.length, 3)}</div></div>
      ${bad.length ? `<div class="note bad">${bad.length} invalid rows will be excluded. Nothing is written until you approve; if anything fails during the write, nothing is kept.</div>` : '<div class="note ok">Every row passed validation.</div>'}
      ${table('impv', v.filter(r => r.errors.length || r.warnings.length), [{ h: 'Line', v: r => r.line, num: 1 }, { h: 'Identifier', v: r => `<span class="mono">${esc(r.data.assetNo || r.data.serial || r.data.barcode || '—')}</span>` }, { h: 'Errors', v: r => `<span class="badc">${esc(r.errors.join('; '))}</span>` }, { h: 'Warnings', v: r => `<span class="amber">${esc(r.warnings.join('; '))}</span>` }], { empty: 'No errors or warnings', pageSize: 12 })}
      <div class="formbar"><button class="btn pri" data-act="imp-commit" ${v.length - bad.length ? '' : 'disabled'}>Approve &amp; import ${v.length - bad.length} rows</button>
      ${bad.length || warn.length ? saveBtn('imp-errors', 'Export errors CSV') : ''}<button class="btn" data-act="imp-back">Back to mapping</button><button class="btn" data-act="imp-reset">Cancel</button></div></div>`;
  }
  return page('Import register', '', `<div class="pipe">${steps.map((s, i) => `<span class="${i < at ? 'done' : i === at ? 'now' : ''}">${i + 1} · ${s}</span>`).join('')}</div><div class="bay">${body}</div>`, '<a href="#/reconciliation">Reconciliation</a>');
}
function buildTestFAR() {
  const act = S.assets.filter(a => isActive(a) && !a.pending);
  const rows = [['Asset No', 'Barcode', 'Serial Number', 'Description', 'GL Account', 'Cost Centre', 'Acquisition Date', 'Historical Cost', 'Net Book Value', 'ERP Reference']];
  const cc = id => S.costCentres.find(c => c.id === id)?.code || '';
  act.forEach((a, i) => {
    if ([3, 27, 58, 101].includes(i)) return;                         // in register, not financially recorded
    let no = a.assetNo, cost = a.acqCost, ccode = cc(a.costCentre), desc = a.description, serial = a.serial;
    if ([10, 44, 87].includes(i)) cost = Math.round(cost * 1.18);       // value differences
    if ([15, 66].includes(i)) ccode = cc(S.costCentres[(S.costCentres.findIndex(c => c.id === a.costCentre) + 1) % S.costCentres.length].id);
    if (i === 21) no = '';                                              // matched on serial only
    if (i === 33) { no = ''; serial = 'XX-UNREADABLE'; }                // only secondary attributes left
    rows.push([no, i === 33 ? '' : a.barcode, serial, desc, a.glAccount || '1510', ccode, a.acqDate, cost, bookValue(a), a.finRef]);
    if (i === 50) rows.push([no, a.barcode, a.serial, desc, a.glAccount, ccode, a.acqDate, cost, bookValue(a), a.finRef]); // duplicate line
  });
  const disposed = S.assets.find(a => a.status === 'DISPOSED'); if (disposed) rows.push([disposed.assetNo, disposed.barcode, disposed.serial, disposed.description, disposed.glAccount, cc(disposed.costCentre), disposed.acqDate, disposed.acqCost, 0, disposed.finRef]);
  rows.push(['AST-900101', '', 'CN-77X1029', 'Generator 60kVA diesel', '1530', '4130', '2026-06-14', 285000, 270750, 'SAP-4599001']);
  rows.push(['AST-900102', '', 'JP-0091AB2', 'Server rack 42U', '1515', '4140', '2026-07-02', 48500, 46480, 'SAP-4599002']);
  rows.push(['AST-900103', '', '', 'Boardroom table 12-seater', '1520', '4150', '2025-02-11', 26800, 22100, 'SAP-4599003']);
  rows.push(['AST-900104', '', 'BAD-ROW', 'Row with an invalid amount', '1510', '4100', '2026-01-01', 'twelve thousand', '', 'SAP-4599004']);
  return toCSV(rows);
}
function vRecon(id) {
  const run = S.recons.find(r => r.id === id); if (!run) return deny('this reconciliation');
  if (!allowed('recon.run|exc.view')) return deny('reconciliation');
  const sm = reconSummary(run), q = query();
  const order = ['EXACT', 'HIGH', 'POSSIBLE', 'MISMATCH', 'NO MATCH', 'REGISTER ONLY'];
  const colors = { EXACT: C.ok, HIGH: 'color-mix(in srgb, var(--ok) 60%, transparent)', POSSIBLE: C.amber, MISMATCH: 'color-mix(in srgb, var(--amber) 55%, transparent)', 'NO MATCH': C.bad, 'REGISTER ONLY': 'color-mix(in srgb, var(--bad) 55%, transparent)' };
  const results = q.conf ? run.results.filter(r => r.confidence === q.conf) : run.results;
  const openExc = sm.exc.filter(x => x.status !== 'CLOSED');
  const A = sm.additions, F = sm.afs;
  const glRows = Object.entries(sm.gl).map(([k, v]) => ({ k, ...v, var: v.fin - v.reg })).sort((a, b) => a.k.localeCompare(b.k));
  return page(`${run.ref} · ${sm.imp.name}`, `${run.status === 'OPEN' && can('recon.approve') && run.by !== me().id ? `<button class="btn pri" data-act="approve-recon" data-id="${run.id}">Approve reconciliation</button>` : ''}`, `
    <div class="note">${chip(run.status)} Run by ${esc(userName(run.by))} on ${dt(run.at)} against ${esc(sm.imp.ref)} (${sm.imp.valid} valid rows, ${sm.imp.invalid} rejected at import). ${run.approvedBy ? `Approved by ${esc(userName(run.approvedBy))} ${dt(run.approvedAt)}${run.approvalNote ? ': ' + esc(run.approvalNote) : ''}.` : `${openExc.length} of ${sm.exc.length} exceptions still open.`}</div>
    <div class="bay"><div class="p"><h2>Match confidence</h2>${stack(order.filter(o => sm.by[o]).map(o => ({ label: o, value: sm.by[o], color: colors[o] })))}</div></div>
    <div class="bay c3">
      <div class="p"><h2>GL reconciliation <span class="aside">financial register vs asset register, at cost</span></h2><div class="tablewrap"><table class="t"><thead><tr><th>GL</th><th class="num">Financial</th><th class="num">Register</th><th class="num">Variance</th></tr></thead><tbody>
        ${glRows.map(g => `<tr><td class="mono">${esc(g.k)}</td><td class="num">${money(g.fin)}</td><td class="num">${money(g.reg)}</td><td class="num ${Math.abs(g.var) > 1 ? 'amber' : 'ghost'}">${money(g.var)}</td></tr>`).join('')}
        <tr><td><b>Total</b></td><td class="num"><b>${money(glRows.reduce((s, g) => s + g.fin, 0))}</b></td><td class="num"><b>${money(glRows.reduce((s, g) => s + g.reg, 0))}</b></td><td class="num"><b>${money(glRows.reduce((s, g) => s + g.var, 0))}</b></td></tr></tbody></table></div></div>
      <div class="p"><h2>Current-year additions <span class="aside">${sm.fy.label}</span></h2><div class="qa">
        <div>Financial register additions</div><div>${A.glAdditions} · ${money(A.glValue)}</div>
        <div>Asset register additions</div><div>${A.regAdditions} · ${money(A.regValue)}</div>
        <div>Physically verified additions</div><div>${A.verified}</div><div>Unverified additions</div><div>${A.unverified}</div>
        <div>In register, missing financial record</div><div class="${A.missingFin ? 'amber' : ''}">${A.missingFin}</div>
        <div>Financial addition missing from register</div><div class="${A.missingReg ? 'amber' : ''}">${A.missingReg}</div>
        <div>Duplicate additions</div><div>${A.duplicates}</div><div>Value difference</div><div class="${Math.abs(A.valueDiff) > 1 ? 'amber' : ''}">${money(A.valueDiff)}</div></div></div>
      <div class="p"><h2>AFS roll-forward <span class="aside">at cost</span></h2><div class="qa">
        <div>Opening balance (acquired before ${dOnly(sm.fy.start.toISOString())})</div><div>${money(F.opening)}</div>
        <div>+ Additions</div><div>${money(F.additions)}</div><div>− Disposals in year</div><div>${money(F.disposals)}</div>
        <div><b>Expected closing balance</b></div><div><b>${money(F.expected)}</b></div><div>Asset register (active)</div><div>${money(F.register)}</div>
        <div><b>Unexplained difference</b></div><div class="${Math.abs(F.expected - F.register) > 1 ? 'amber' : 'okc'}"><b>${money(F.expected - F.register)}</b></div></div></div>
    </div>
    <div class="bay"><div class="p"><h2>Line results</h2>
      <div class="filters">${['', ...order].map(o => `<a class="btn sm ${q.conf === o || (!q.conf && !o) ? 'pri' : ''}" href="#/reconciliation/${run.id}${o ? '?conf=' + encodeURIComponent(o) : ''}">${o || 'All'} ${o ? `<span class="mono">${sm.by[o] || 0}</span>` : ''}</a>`).join('')}</div>
      ${table('rr' + run.id + (q.conf || ''), results, [
        { h: 'Line', v: r => r.line ?? '—', num: 1, sort: r => r.line ?? 1e9 },
        { h: 'Financial record', v: r => r.row ? `<span class="mono">${esc(r.row.assetNo || r.row.serial || r.row.barcode)}</span> ${esc(r.row.description)}<div class="ghost">${money(r.row.acqCost)}</div>` : '<span class="ghost">— not in import —</span>' },
        { h: 'Asset register', v: r => r.assetId ? `<a class="mono" href="#/assets/${r.assetId}">${esc(assetById(r.assetId).assetNo)}</a> ${esc(assetById(r.assetId).description)}<div class="ghost">${money(assetById(r.assetId).acqCost)}</div>` : '<span class="ghost">— no match —</span>' },
        { h: 'Confidence', v: r => chip(r.confidence) + (r.basis ? `<div class="ghost">on ${esc(r.basis)}${r.basis === 'secondary' ? ' · ' + r.score : ''}</div>` : ''), sort: r => order.indexOf(r.confidence) },
        { h: 'Differences', v: r => r.diffs.map(d => `${esc(d.field)}`).join(', ') || '' },
      ], { pageSize: 20 })}</div></div>
    <div class="bay"><div class="p"><h2>Exceptions raised by this run</h2>${table('rx' + run.id, sm.exc, [{ h: 'Ref', v: x => `<span class="mono">${x.ref}</span>` }, { h: 'Issue', v: x => esc(EXC_TYPES[x.type]), sort: x => x.type }, { h: 'Detail', v: x => esc(x.detail) }, { h: 'Assigned', v: x => esc(userName(x.assignee)) }, { h: 'Status', v: x => chip(x.status), sort: x => x.status }], { href: x => '#/exceptions/' + x.id, pageSize: 15 })}</div></div>`,
    '<a href="#/reconciliation">Reconciliation</a>');
}

/* ---------- exceptions ---------- */
function vExceptions() {
  if (!can('exc.view')) return deny('exceptions');
  const q = query(), u = me();
  let list = S.exceptions.filter(x => !x.assetId || inScope(assetById(x.assetId)));
  if (q.status) list = list.filter(x => x.status === q.status); else if (!q.all) list = list.filter(x => x.status !== 'CLOSED');
  if (q.type) list = list.filter(x => x.type === q.type);
  if (q.project) list = list.filter(x => x.projectId === q.project);
  if (q.mine) list = list.filter(x => x.assignee === u.id);
  if (q.fin) list = list.filter(x => FINANCE_EXC.includes(x.type));
  const link = (k, v) => { const n = { ...q }; if (v) n[k] = v; else delete n[k]; return '#/exceptions?' + new URLSearchParams(n); };
  return page('Exceptions', saveBtn('export-exc', 'Export CSV'), `
  <div class="bay"><div class="p">
    <div class="filters">
      <select data-nav aria-label="Status"><option value="${link('status', '')}">Open (all statuses except closed)</option>${['OPEN', 'INVESTIGATING', 'PENDING APPROVAL', 'CLOSED'].map(s => `<option value="${link('status', s)}" ${q.status === s ? 'selected' : ''}>${s}</option>`).join('')}</select>
      <select data-nav aria-label="Type"><option value="${link('type', '')}">All types</option>${Object.entries(EXC_TYPES).map(([k, l]) => `<option value="${link('type', k)}" ${q.type === k ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select>
      <a class="btn sm ${q.mine ? 'pri' : ''}" href="${link('mine', q.mine ? '' : '1')}">Assigned to me</a>
      <a class="btn sm ${q.fin ? 'pri' : ''}" href="${link('fin', q.fin ? '' : '1')}">Financial only</a>
      ${q.project ? `<a class="btn sm pri" href="${link('project', '')}">Project filter ×</a>` : ''}
    </div>
    ${table('exc', list, [
      { h: 'Ref', v: x => `<span class="mono">${x.ref}</span>`, sort: x => x.ref },
      { h: 'Issue', v: x => esc(EXC_TYPES[x.type]), sort: x => x.type },
      { h: 'Asset', v: x => x.assetId ? `<span class="mono">${esc(assetById(x.assetId)?.assetNo)}</span>` : '<span class="ghost">—</span>' },
      { h: 'Detail', v: x => `<span class="muted">${esc(x.detail)}</span>` },
      { h: 'Assigned', v: x => esc(userName(x.assignee)), sort: x => userName(x.assignee) },
      { h: 'Age', v: x => Math.floor((Date.now() - new Date(x.createdAt)) / 864e5) + 'd', num: 1, sort: x => x.createdAt },
      { h: 'Status', v: x => chip(x.status), sort: x => x.status },
    ], { href: x => '#/exceptions/' + x.id, empty: 'No exceptions match', defaultSort: [5, 1] })}
  </div></div>`);
}
function vException(id) {
  const x = S.exceptions.find(e => e.id === id);
  if (!x || !can('exc.view')) return deny('this exception');
  const a = x.assetId ? assetById(x.assetId) : null;
  if (a && !inScope(a)) return deny('exception outside your scope');
  const u = me();
  const resOpts = [['accept', 'Accept as-is (no register change)']];
  if (x.proposed?.field && a) resOpts.unshift(['update_register', `Update register: ${x.proposed.field} → ${x.proposed.field === 'location' ? locName(x.proposed.value) : x.proposed.field === 'costCentre' ? ccName(x.proposed.value) : x.proposed.field === 'acqCost' ? money(x.proposed.value) : x.proposed.value}`]);
  if (x.type === 'POSSIBLE_MATCH') resOpts.unshift(['link_match', `Confirm match and link financial record ${x.proposed?.value}`]);
  if (['MISSING', 'MISSING_ACTIVE', 'CONDITION'].includes(x.type) && a) resOpts.push(['write_off', 'Write off / dispose asset']);
  if (x.type === 'UNKNOWN') resOpts.unshift(['register_new', 'Register as a new asset']);
  const working = can('exc.work') && ['OPEN', 'INVESTIGATING'].includes(x.status);
  return page(`${x.ref} · ${EXC_TYPES[x.type]}`, '', `
  <div class="bay w21">
    <div class="p"><h2>Case</h2><div class="kv">
      <div>Status</div><div>${chip(x.status)}</div><div>Issue</div><div>${esc(EXC_TYPES[x.type])}</div><div>Detail</div><div>${esc(x.detail)}</div>
      <div>Asset</div><div>${a ? `<a href="#/assets/${a.id}">${esc(a.assetNo)} ${esc(a.description)}</a>` : '—'}</div>
      <div>Source</div><div>${esc(x.source)}</div><div>Raised</div><div class="mono">${dt(x.createdAt)}</div>
      <div>Assigned to</div><div>${esc(userName(x.assignee))}</div>
      ${x.resolution ? `<div>Proposed resolution</div><div>${esc(resOpts.find(r => r[0] === x.resolution.type)?.[1] || x.resolution.type)}<div class="muted">${esc(x.resolution.note)} — ${esc(userName(x.resolution.by))}</div></div>` : ''}
      ${x.approvedBy ? `<div>Approved by</div><div>${esc(userName(x.approvedBy))} <span class="mono ghost">${dt(x.closedAt)}</span></div>` : ''}
    </div>
    ${working ? `<form data-form="exc-resolve" data-id="${x.id}" style="margin-top:16px"><h2 class="label">Propose resolution</h2><div class="form">
      ${f('Resolution <em>*</em>', `<select name="resolution" required>${opts(resOpts)}</select>`, 'wide')}
      ${f('Evidence / note <em>*</em>', '<textarea name="note" required placeholder="What did you check, and what did you find?"></textarea>', 'wide')}
    </div><div class="formbar"><button class="btn pri">Submit for approval</button>${x.status === 'OPEN' ? `<button type="button" class="btn" data-act="exc" data-op="investigate" data-id="${x.id}">Start investigation</button>` : ''}
      <button type="button" class="btn" data-act="exc-assign" data-id="${x.id}">Reassign</button></div></form>` : ''}
    ${x.status === 'PENDING APPROVAL' && can('exc.approve') ? (x.resolution?.by === u.id ? '<div class="note" style="margin-top:14px">You proposed this resolution, so a different approver must decide it.</div>' : `<div class="formbar"><button class="btn pri" data-act="exc" data-op="approve" data-id="${x.id}">Approve &amp; apply</button><button class="btn danger" data-act="exc" data-op="reject" data-id="${x.id}">Reject</button></div>`) : ''}
    </div>
    <div class="p"><h2>Case history</h2><ol class="tl">${x.history.slice().reverse().map(h => `<li><time>${dt(h.at)}</time><span><b>${esc(userName(h.by))}</b> ${esc(h.text)}</span></li>`).join('')}</ol></div>
  </div>`, '<a href="#/exceptions">Exceptions</a>');
}

/* ---------- movements ---------- */
function vMovements() {
  if (!can('asset.view')) return deny('movements');
  const q = query(), u = me();
  const list = S.movements.filter(m => inScope(assetById(m.assetId))).slice().reverse();
  const pre = q.asset ? assetById(q.asset) : null;
  return page('Asset movements', '', `
  <div class="pipe">${['REQUEST', 'VALIDATE', 'APPROVAL', 'MOVE', 'SCAN', 'CONFIRM NEW LOCATION', 'UPDATE REGISTER', 'AUDIT LOG'].map(s => `<span class="done">${s}</span>`).join('')}</div>
  ${can('move.request') ? `<form class="bay" data-form="move"><div class="p"><h2>Request a move</h2><div class="form">
    ${f('Asset <em>*</em>', `<input type="text" name="asset" list="assetlist" required value="${esc(pre?.assetNo || '')}" placeholder="AST-000123"><datalist id="assetlist">${visibleAssets().filter(a => isActive(a) && !a.pending).map(a => `<option value="${esc(a.assetNo)}">${esc(a.description)} · ${esc(locName(a.location))}</option>`).join('')}</datalist>`)}
    ${f('New location <em>*</em>', `<select name="toLocation" required>${locOpts('')}</select>`)}
    ${f('New custodian <em>*</em>', '<input type="text" name="toCustodian" required>')}
    ${f('New department', `<select name="toDept">${deptOpts('')}</select>`, '', 'Leave blank to keep current')}
    ${f('Reason <em>*</em>', '<input type="text" name="reason" required>', 'wide')}
    ${f('Supporting document ref', '<input type="text" name="docRef" placeholder="e.g. Memo HLT-2026-114">')}
  </div><div class="formbar"><button class="btn pri">Submit request</button></div></div></form>` : ''}
  <div class="bay"><div class="p"><h2>Movement log</h2>${table('mv', list, [
    { h: 'Ref', v: m => `<span class="mono">${m.ref}</span>` },
    { h: 'Asset', v: m => `<a class="mono" href="#/assets/${m.assetId}">${esc(assetById(m.assetId).assetNo)}</a> ${esc(assetById(m.assetId).description)}` },
    { h: 'From → to', v: m => `${esc(locName(m.fromLocation))} → <b>${esc(locName(m.toLocation))}</b><div class="ghost">${esc(m.fromCustodian)} → ${esc(m.toCustodian)}</div>` },
    { h: 'Reason', v: m => esc(m.reason) },
    { h: 'Requested', v: m => `${esc(userName(m.requestedBy))}<div class="ghost mono">${dt(m.requestedAt)}</div>` },
    { h: 'Status', v: m => chip(m.status) + (m.approvedBy ? `<div class="ghost">by ${esc(userName(m.approvedBy))}</div>` : '') },
    { h: '', v: m => m.status === 'REQUESTED' && can('move.approve') && m.requestedBy !== u.id ? `<button class="btn sm pri" data-act="move" data-op="approve" data-id="${m.id}">Approve</button> <button class="btn sm" data-act="move" data-op="reject" data-id="${m.id}">Reject</button>`
      : m.status === 'APPROVED' ? `<button class="btn sm pri" data-act="move" data-op="confirm" data-id="${m.id}">Scan at destination</button>` : '' },
  ], { empty: 'No movements yet' })}</div></div>`);
}

/* ---------- data quality ---------- */
function vQuality() {
  if (!can('quality.view')) return deny('data quality');
  const qd = dataQuality(visibleAssets());
  const kinds = Object.entries(qd.issues.reduce((m, i) => (m[i.kind] = (m[i.kind] || 0) + 1, m), {})).map(([k, v]) => ({ label: k, value: v, cls: 'a' })).sort((a, b) => b.value - a.value);
  const q = query(); const list = q.kind ? qd.issues.filter(i => i.kind === q.kind) : qd.issues;
  const score = (l, v) => `<div class="p"><h2>${l}</h2>${ro(v == null ? '—' : v.toFixed(1), 0, v == null ? '' : '%', v != null && v < 90 ? 'amber' : '')}</div>`;
  return page('Data quality', can('exc.work') ? '<button class="btn" data-act="raise-dups">Raise exceptions for duplicates</button>' : '', `
  <div class="bay c6">${score('Overall', qd.score)}${score('Completeness', qd.completeness)}${score('Uniqueness', qd.uniqueness)}${score('Financial match', qd.financialMatch)}${score('Location accuracy', qd.locationAccuracy)}${score('Verification', qd.verification)}</div>
  <div class="bay w12"><div class="p"><h2>Issues by kind</h2>${bars(kinds)}<div class="filters" style="margin-top:12px">${kinds.map(k => `<a class="btn sm ${q.kind === k.label ? 'pri' : ''}" href="#/quality${q.kind === k.label ? '' : '?kind=' + encodeURIComponent(k.label)}">${esc(k.label)}</a>`).join('')}</div></div>
  <div class="p"><h2>Issues ${q.kind ? '· ' + esc(q.kind) : ''}</h2>${table('dq' + (q.kind || ''), list, [{ h: 'Asset', v: i => `<a class="mono" href="#/assets/${i.asset.id}">${esc(i.asset.assetNo)}</a>` }, { h: 'Description', v: i => esc(i.asset.description) }, { h: 'Issue', v: i => esc(i.kind), sort: i => i.kind }, { h: 'Detail', v: i => `<span class="mono">${esc(i.detail)}</span>` }], { pageSize: 15 })}</div></div>`);
}

/* ---------- service desk ---------- */
function visibleTickets() { const u = me(); return S.tickets.filter(t => can('ticket.view') || t.requester === u.id); }
function vTickets(typeFilter) {
  if (!can('ticket.create') && !can('ticket.view')) return deny('the service desk');
  const q = query(), u = me();
  let list = visibleTickets();
  if (typeFilter) list = list.filter(t => t.type === typeFilter);
  if (q.mine) list = list.filter(t => t.assignee === u.id || t.requester === u.id);
  if (!q.all) list = list.filter(t => t.status !== 'CLOSED');
  return page(typeFilter ? 'Problems' : 'Service desk', '<a class="btn pri" href="#/incidents/create">Log a call</a>', `
  <div class="bay"><div class="p">
    <div class="filters"><a class="btn sm ${q.mine ? 'pri' : ''}" href="#/incidents${q.mine ? '' : '?mine=1'}">Mine</a><a class="btn sm ${q.all ? 'pri' : ''}" href="#/incidents${q.all ? '' : '?all=1'}">Include closed</a><a class="btn sm" href="#/problems">Problems only</a></div>
    ${table('tk' + (typeFilter || ''), list, [
      { h: '', v: t => rag(slaState(t).rag), sort: t => ({ r: 0, a: 1, g: 2 }[slaState(t).rag]) },
      { h: 'Ref', v: t => `<span class="mono">${t.ref}</span>`, sort: t => t.ref },
      { h: 'Type', v: t => esc(t.type) }, { h: 'Title', v: t => esc(t.title) },
      { h: 'Pri', v: t => `<span class="mono">${t.priority}</span>${t.service === 'executive' ? ' <span class="chip info">exec</span>' : ''}`, sort: t => t.priority },
      { h: 'Line', v: t => 'L' + t.line, sort: t => t.line }, { h: 'Assigned', v: t => esc(userName(t.assignee)) },
      { h: 'Status', v: t => chip(t.status), sort: t => TICKET_FLOW.indexOf(t.status) },
      { h: 'Time left', v: t => { const s = slaState(t); return s.done ? (s.resMet ? '<span class="okc">met</span>' : '<span class="badc">breached</span>') : `<span class="${s.rag === 'r' ? 'badc' : s.rag === 'a' ? 'amber' : ''}">${hrs(s.remainingMin)}</span>`; }, num: 1, sort: t => slaState(t).remainingMin },
    ], { href: t => '#/incidents/' + t.id, empty: 'No tickets', defaultSort: [0, 1] })}
  </div></div>`);
}
function vTicketForm() {
  if (!can('ticket.create')) return deny('logging calls');
  const q = query(), u = me();
  return page('Log a call', '', `<form class="bay" data-form="ticket"><div class="p"><div class="form">
    ${f('Type <em>*</em>', `<select name="type">${opts(['Incident', 'Service Request', 'Problem', 'Maintenance Request'], q.type || 'Incident')}</select>`)}
    ${f('Priority <em>*</em>', `<select name="priority">${opts([['P1', 'P1 — Critical: service down'], ['P2', 'P2 — High: major function impaired'], ['P3', 'P3 — Medium: workaround exists'], ['P4', 'P4 — Low / request']], 'P3')}</select>`)}
    ${f('Service class', `<select name="service">${opts([['standard', S.config.sla.standard.label], ['executive', S.config.sla.executive.label]], u.role === 'exec' ? 'executive' : 'standard')}</select>`, '', 'Executive service applies to executive users and escalated incidents')}
    ${f('Category', `<select name="category">${opts(['Application', 'Verification', 'Reconciliation', 'Reporting', 'Integration', 'Devices', 'Access', 'Asset maintenance'], q.type ? 'Asset maintenance' : 'Application')}</select>`)}
    ${f('Severity', `<select name="severity">${opts(['Minor', 'Moderate', 'Major', 'Critical'], 'Moderate')}</select>`)}
    ${f('Related asset', `<input type="text" name="asset" value="${esc(q.asset ? assetById(q.asset)?.assetNo : '')}" placeholder="AST-000123">`)}
    ${f('Title <em>*</em>', '<input type="text" name="title" required>', 'wide')}
    ${f('Description <em>*</em>', '<textarea name="description" required></textarea>', 'wide')}
  </div><div class="formbar"><button class="btn pri">Log call</button><a class="btn" href="#/incidents">Cancel</a></div></div></form>`, '<a href="#/incidents">Service desk</a>');
}
function vTicket(id) {
  const t = S.tickets.find(x => x.id === id), u = me();
  if (!t || !(can('ticket.view') || t.requester === u.id)) return deny('this ticket');
  const s = slaState(t), cal = S.config.sla[t.service];
  const worker = can('ticket.work') && (t.assignee === u.id || can('ticket.l' + t.line) || ROLES[u.role].perms.includes('*'));
  const btn = (to, label, cls = '') => `<button class="btn ${cls}" data-act="tstatus" data-id="${t.id}" data-to="${to}">${label}</button>`;
  const acts = [];
  if (worker) {
    if (['OPEN', 'ESCALATED'].includes(t.status) || (t.status === 'ASSIGNED' && t.assignee !== u.id)) acts.push(`<button class="btn pri" data-act="tassign" data-id="${t.id}">Assign</button>`);
    if (t.status === 'ASSIGNED') acts.push(btn('IN PROGRESS', 'Start work', 'pri'));
    if (t.status === 'IN PROGRESS') { acts.push(`<button class="btn pri" data-act="tresolve" data-id="${t.id}">Resolve</button>`); acts.push(btn('PENDING INFORMATION', 'Need information')); }
    if (t.status === 'PENDING INFORMATION') acts.push(btn('IN PROGRESS', 'Information received', 'pri'));
    if (['ASSIGNED', 'IN PROGRESS', 'PENDING INFORMATION'].includes(t.status) && t.line < 3) acts.push(`<button class="btn danger" data-act="tescalate" data-id="${t.id}">Escalate to L${t.line + 1}</button>`);
    if (t.status === 'RESOLVED') acts.push(btn('USER VALIDATION', 'Ask user to confirm', 'pri'));
  }
  if (t.status === 'USER VALIDATION' && (t.requester === u.id || ROLES[u.role].perms.includes('*'))) { acts.push(btn('CLOSED', 'Confirm fixed — close', 'pri')); acts.push(btn('IN PROGRESS', 'Not fixed — reopen', 'danger')); }
  const kv = (k, v) => `<div>${k}</div><div>${v || '<span class="ghost">—</span>'}</div>`;
  return page(`${t.ref} · ${t.title}`, '', `
  <div class="pipe">${TICKET_FLOW.map(st => `<span class="${TICKET_FLOW.indexOf(st) < TICKET_FLOW.indexOf(t.status) ? 'done' : st === t.status ? 'now' : ''}">${st}</span>`).join('')}</div>
  <div class="bay c4">
    <div class="p"><h2>SLA</h2><div>${rag(s.rag)}<b>${s.done ? (s.resMet ? 'Met' : 'Breached') : s.rag === 'r' ? 'Breached' : s.rag === 'a' ? 'Approaching breach' : 'Within SLA'}</b></div><div class="sub">${esc(cal.label)} · ${t.priority}</div></div>
    <div class="p"><h2>Response</h2>${ro(hrs(s.respUsed), 0, '', 'sm')}<div class="sub">target ${hrs(s.respMin)} · due ${dt(s.respDue)} ${t.respondedAt ? (s.respMet ? '· met' : '· missed') : ''}</div></div>
    <div class="p"><h2>Resolution</h2>${ro(hrs(s.resUsed), 0, '', 'sm')}<div class="sub">target ${hrs(s.resMin)} · due ${dt(s.resDue)}</div></div>
    <div class="p"><h2>${s.done ? 'Resolved' : s.remainingMin >= 0 ? 'Time remaining' : 'Overdue by'}</h2>${ro(s.done ? dt(t.resolvedAt) : hrs(Math.abs(s.remainingMin)), 0, '', 'sm ' + (s.rag === 'r' ? 'badc' : ''))}<div class="sub">${cal.allDay ? 'Clock runs 24/7' : `Clock runs ${cal.open}–${cal.close} weekdays, excl. public holidays`}</div></div>
  </div>
  ${acts.length ? `<div class="formbar" style="margin:-4px 0 14px">${acts.join('')}</div>` : ''}
  <div class="bay w21">
    <div class="p"><h2>Call</h2><div class="kv">${kv('Reference', `<span class="mono">${t.ref}</span> <span class="ghost">(kept through every escalation)</span>`)}${kv('Type', esc(t.type))}${kv('Requester', esc(userName(t.requester)))}${kv('Department', esc(deptName(t.dept)))}${kv('Category', esc(t.category))}${kv('Severity', esc(t.severity))}${kv('Support line', 'L' + t.line + ' — ' + ROLES[LINE_ROLE[t.line]].name)}${kv('Assigned engineer', esc(userName(t.assignee)))}${kv('Related asset', t.assetId ? `<a href="#/assets/${t.assetId}">${esc(assetById(t.assetId)?.assetNo)}</a>` : '')}${kv('Description', esc(t.description))}${kv('Resolution', esc(t.resolution))}${kv('Root cause', esc(t.rootCause))}</div>
      ${t.type === 'Problem' ? `<form data-form="problem" data-id="${t.id}" style="margin-top:14px"><h2 class="label">Problem record</h2><div class="form">
        ${f('Related incidents', `<input type="text" name="linked" value="${esc((t.linked || []).join(', '))}" placeholder="INC-000001, INC-000004">`, 'wide')}
        ${f('Impact', `<input type="text" name="impact" value="${esc(t.impact || '')}">`)}${f('Workaround', `<input type="text" name="workaround" value="${esc(t.workaround || '')}">`)}
        ${f('Root cause', `<input type="text" name="rootCause" value="${esc(t.rootCause || '')}">`)}${f('Permanent fix', `<input type="text" name="permanentFix" value="${esc(t.permanentFix || '')}">`)}
        ${f('Preventative action', `<input type="text" name="preventative" value="${esc(t.preventative || '')}">`, 'wide')}
        ${f('Known error', `<label class="checks"><input type="checkbox" name="knownError" ${t.knownError ? 'checked' : ''}> Published as known error</label>`)}
      </div>${worker ? '<div class="formbar"><button class="btn">Save problem record</button></div>' : ''}</form>` : ''}
      <form data-form="tcomment" data-id="${t.id}" style="margin-top:14px"><div class="form">${f('Add note', '<textarea name="text" required></textarea>', 'wide')}</div><div class="formbar"><button class="btn">Add note</button></div></form>
    </div>
    <div class="p"><h2>History</h2><ol class="tl">${t.history.slice().reverse().map(h => `<li><time>${dt(h.at)}</time><span><b>${esc(userName(h.by))}</b> ${esc(h.text)}</span></li>`).join('')}</ol></div>
  </div>`, '<a href="#/incidents">Service desk</a>');
}

/* ---------- SLA ---------- */
function vSla() {
  if (!can('sla.view')) return deny('SLA reporting');
  const now = new Date();
  const months = [...Array(6)].map((_, i) => { const d = new Date(now.getFullYear(), now.getMonth() - 5 + i, 1); return { key: d.toISOString().slice(0, 7), label: d.toLocaleString('en-ZA', { month: 'short', year: '2-digit' }) }; });
  const svc = k => {
    const ts = S.tickets.filter(t => t.service === k), c = slaCompliance(ts);
    const resp = ts.filter(t => t.respondedAt); const respMet = resp.filter(t => slaState(t).respMet).length;
    return { ...c, respPct: resp.length ? respMet / resp.length * 100 : null, open: ts.filter(t => !t.resolvedAt).length, target: S.config.sla[k].achievement };
  };
  const st = svc('standard'), ex = svc('executive');
  const open = S.tickets.filter(t => !t.resolvedAt).sort((a, b) => slaState(a).remainingMin - slaState(b).remainingMin);
  const trend = months.map(m => { const c = slaCompliance(S.tickets.filter(t => t.resolvedAt?.startsWith(m.key))); return { label: m.label, value: c.pct ?? 0, cls: c.pct == null ? '' : c.pct >= S.config.sla.standard.achievement ? 'g' : 'r', n: c.closed }; });
  const cell = (label, c) => `<div class="p"><h2>${label}</h2>${ro(c.pct == null ? '—' : c.pct.toFixed(1), 0, c.pct == null ? '' : '%', c.pct != null && c.pct < c.target ? 'badc' : '')}<div class="sub">Resolution, ${c.met}/${c.closed} met · target ${c.target}%<br>Response ${pct(c.respPct, 1)} · ${c.open} open</div></div>`;
  return page('SLA performance', ROLES[me().role].perms.includes('*') || can('change.approve') || me().role === 'consultant' ? '<button class="btn pri" data-act="gen-review">Generate quarterly review pack</button>' : '', `
  <div class="bay c4">${cell('Standard service', st)}${cell('Executive service', ex)}
    <div class="p"><h2>Breached, open</h2>${ro(open.filter(t => slaState(t).rag === 'r').length, 2, '', 'badc')}<div class="sub">${open.filter(t => slaState(t).rag === 'a').length} approaching (≥ ${Math.round(S.config.slaAmberAt * 100)}% of target used)</div></div>
    <div class="p"><h2>Support hours, this month</h2>${(() => { const u = utilisation(); return ro(u.monthUsed.toFixed(1), 0, `/${S.config.contract.monthlyHours}h`); })()}<div class="sub"><a href="#/timesheets">Contract utilisation</a></div></div></div>
  <div class="bay w12">
    <div class="p"><h2>Resolution compliance by month <span class="aside">standard target ${S.config.sla.standard.achievement}%</span></h2>${bars(trend, { max: 100, fmt: v => v ? v.toFixed(0) + '%' : '—' })}</div>
    <div class="p"><h2>Open tickets by time remaining</h2>${table('slaopen', open, [{ h: '', v: t => rag(slaState(t).rag) }, { h: 'Ref', v: t => `<span class="mono">${t.ref}</span>` }, { h: 'Title', v: t => esc(t.title) }, { h: 'Pri', v: t => t.priority }, { h: 'Due', v: t => `<span class="mono">${dt(slaState(t).resDue)}</span>` }, { h: 'Left', v: t => hrs(slaState(t).remainingMin), num: 1 }], { href: t => '#/incidents/' + t.id, empty: 'No open tickets' })}</div>
  </div>
  <div class="bay"><div class="p"><h2>Quarterly SLA reviews</h2>${table('reviews', S.reviews.slice().reverse(), [{ h: 'Quarter', v: r => esc(r.quarter) }, { h: 'Generated', v: r => `<span class="mono">${dt(r.generatedAt)}</span>` }, { h: 'Status', v: r => chip(r.status) }, { h: 'Actions', v: r => `${r.actions.filter(a => a.done).length}/${r.actions.length} done` }], { href: r => '#/sla/review/' + r.id, empty: 'No review packs yet' })}</div></div>`);
}
function quarterOf(d = new Date()) { const q = Math.floor(d.getMonth() / 3); return { label: `${d.getFullYear()} Q${q + 1}`, start: new Date(d.getFullYear(), q * 3, 1), end: new Date(d.getFullYear(), q * 3 + 3, 0, 23, 59, 59) }; }
function buildReview() {
  const prev = new Date(); prev.setMonth(prev.getMonth() - 3); const q = quarterOf(prev);
  const inQ = d => d && new Date(d) >= q.start && new Date(d) <= q.end;
  const ts = S.tickets.filter(t => inQ(t.createdAt));
  const c = slaCompliance(ts);
  const sheets = S.timesheets.filter(x => inQ(x.date) && x.status === 'APPROVED');
  return {
    id: uid(), quarter: q.label, from: q.start.toISOString(), to: q.end.toISOString(), generatedAt: nowISO(), generatedBy: me().id, status: 'DRAFT', minutes: '', actions: [],
    snapshot: {
      tickets: ts.length, byType: ts.reduce((m, t) => (m[t.type] = (m[t.type] || 0) + 1, m), {}), compliance: c.pct, met: c.met, closed: c.closed,
      avgResponseH: ts.filter(t => t.respondedAt).reduce((s, t, _, a) => s + slaState(t).respUsed / 60 / a.length, 0),
      avgResolutionH: ts.filter(t => t.resolvedAt).reduce((s, t, _, a) => s + slaState(t).resUsed / 60 / a.length, 0),
      breaches: ts.filter(t => t.resolvedAt && !slaState(t).resMet).map(t => t.ref),
      hours: sheets.reduce((s, x) => s + x.hours, 0), meetingHours: sheets.filter(x => x.activity === 'SLA meeting').reduce((s, x) => s + x.hours, 0),
      outstanding: S.tickets.filter(t => !t.resolvedAt).map(t => `${t.ref} ${t.title}`),
      changes: S.changes.map(ch => `${ch.ref} ${ch.title} — ${ch.stage}`), problems: S.tickets.filter(t => t.type === 'Problem').map(t => `${t.ref} ${t.title}${t.knownError ? ' (known error)' : ''}`),
      openExceptions: S.exceptions.filter(x => x.status !== 'CLOSED').length, auditOk: verifyAuditChain().ok,
    },
  };
}
function vReview(id) {
  const r = S.reviews.find(x => x.id === id); if (!r) return deny('this review');
  const sn = r.snapshot, flow = ['DRAFT', 'REVIEWED', 'MEETING HELD', 'MINUTES APPROVED'];
  const canEdit = ROLES[me().role].perms.includes('*') || can('change.approve') || me().role === 'consultant';
  const list = (arr) => arr.length ? `<ul style="margin:0;padding-left:18px">${arr.map(x => `<li>${esc(x)}</li>`).join('')}</ul>` : '<span class="ghost">None</span>';
  return page(`SLA review · ${r.quarter}`, `${canEdit && r.status !== 'MINUTES APPROVED' ? `<button class="btn pri" data-act="review-next" data-id="${r.id}">Mark ${flow[flow.indexOf(r.status) + 1]}</button>` : ''}`, `
  <div class="pipe">${flow.map(s => `<span class="${flow.indexOf(s) < flow.indexOf(r.status) ? 'done' : s === r.status ? 'now' : ''}">${s}</span>`).join('')}</div>
  <div class="bay c2">
    <div class="p"><h2>Service performance</h2><div class="qa">
      <div>Tickets logged</div><div>${sn.tickets} (${Object.entries(sn.byType).map(([k, v]) => `${v} ${k}`).join(', ') || 'none'})</div>
      <div>Resolution SLA achieved</div><div>${pct(sn.compliance, 1)} (${sn.met}/${sn.closed}) vs ${S.config.sla.standard.achievement}%</div>
      <div>Average response</div><div>${sn.avgResponseH.toFixed(1)} business h</div><div>Average resolution</div><div>${sn.avgResolutionH.toFixed(1)} business h</div>
      <div>SLA breaches</div><div>${sn.breaches.join(', ') || 'none'}</div>
      <div>Support hours used</div><div>${sn.hours.toFixed(1)} h of ${S.config.contract.monthlyHours * 3} h</div>
      <div>SLA meeting hours</div><div>${sn.meetingHours.toFixed(1)} of ${S.config.contract.quarterlyMeetingHours} h</div>
      <div>Open asset exceptions</div><div>${sn.openExceptions}</div><div>Audit chain</div><div>${sn.auditOk ? 'intact' : 'BROKEN'}</div></div></div>
    <div class="p"><h2>Outstanding issues</h2>${list(sn.outstanding)}<h2 style="margin-top:14px">Changes</h2>${list(sn.changes)}<h2 style="margin-top:14px">Problems</h2>${list(sn.problems)}</div>
  </div>
  <div class="bay c2">
    <form class="p" data-form="review-minutes" data-id="${r.id}"><h2>Minutes, risks &amp; recommendations</h2><textarea name="minutes" style="min-height:180px" ${canEdit ? '' : 'readonly'}>${esc(r.minutes)}</textarea>${canEdit ? '<div class="formbar"><button class="btn">Save minutes</button></div>' : ''}</form>
    <div class="p"><h2>Action items</h2>
      <table class="t"><tbody>${r.actions.map((a, i) => `<tr><td>${a.done ? '<s>' : ''}${esc(a.text)}${a.done ? '</s>' : ''}</td><td>${esc(userName(a.owner))}</td><td class="mono ${!a.done && a.due < ymd(new Date()) ? 'badc' : ''}">${esc(a.due)}</td><td>${canEdit && !a.done ? `<button class="btn sm" data-act="review-done" data-id="${r.id}" data-i="${i}">Done</button>` : a.done ? chip('CLOSED') : ''}</td></tr>`).join('') || '<tr><td class="empty">No actions yet</td></tr>'}</tbody></table>
      ${canEdit ? `<form data-form="review-action" data-id="${r.id}" class="form" style="margin-top:10px">${f('Action', '<input type="text" name="text" required>', 'wide')}${f('Owner', `<select name="owner" required>${userOpts('')}</select>`)}${f('Due', '<input type="date" name="due" required>')}<div class="formbar"><button class="btn">Add action</button></div></form>` : ''}
    </div>
  </div>`, '<a href="#/sla">SLA</a>');
}

/* ---------- changes & UAT ---------- */
const CHANGE_FLOW = ['DEVELOPMENT', 'TEST', 'UAT', 'USER SIGN-OFF', 'APPROVAL', 'PRODUCTION'];
function vChanges() {
  if (!allowed('change.manage|change.approve|admin')) return deny('change management');
  return page('Changes & UAT', can('change.manage') ? '<a class="btn pri" href="#/changes/create">New RFC</a>' : '', `
    <div class="pipe">${CHANGE_FLOW.map(s => `<span class="done">${s}</span>`).join('')}</div>
    <div class="bay"><div class="p">${table('rfc', S.changes.slice().reverse(), [{ h: 'RFC', v: c => `<span class="mono">${c.ref}</span>` }, { h: 'Title', v: c => esc(c.title) }, { h: 'Risk', v: c => esc(c.risk) }, { h: 'Stage', v: c => chip(c.stage) }, { h: 'Tests', v: c => `${c.tests.filter(t => t.pass).length}/${c.tests.length} pass` }, { h: 'Scheduled', v: c => `<span class="mono">${esc(c.scheduled || '—')}</span>` }], { href: c => '#/changes/' + c.id, empty: 'No change requests' })}</div></div>`);
}
function vChangeForm() {
  if (!can('change.manage')) return deny('raising changes');
  return page('New request for change', '', `<form class="bay" data-form="rfc"><div class="p"><div class="form">
    ${f('Title <em>*</em>', '<input type="text" name="title" required>', 'wide')}
    ${f('Description <em>*</em>', '<textarea name="description" required></textarea>', 'wide')}
    ${f('Business justification <em>*</em>', '<textarea name="justification" required></textarea>', 'wide')}
    ${f('Risk', `<select name="risk">${opts(['Low', 'Medium', 'High'], 'Medium')}</select>`)}${f('Impact', '<input type="text" name="impact">')}
    ${f('Scheduled deployment', '<input type="datetime-local" name="scheduled">')}
    ${f('Implementation plan <em>*</em>', '<textarea name="plan" required></textarea>', 'wide')}
    ${f('Rollback plan <em>*</em>', '<textarea name="rollback" required></textarea>', 'wide')}
  </div><div class="formbar"><button class="btn pri">Raise RFC</button></div></div></form>`, '<a href="#/changes">Changes</a>');
}
function vChange(id) {
  const c = S.changes.find(x => x.id === id); if (!c) return deny('this change');
  const u = me(), i = CHANGE_FLOW.indexOf(c.stage);
  const allPass = c.tests.length && c.tests.every(t => t.pass === true);
  let next = '';
  if (c.stage === 'DEVELOPMENT' && can('change.manage')) next = 'Move to TEST';
  if (c.stage === 'TEST' && can('change.manage')) next = 'Move to UAT';
  if (c.stage === 'UAT' && can('change.manage')) next = allPass ? 'Request user sign-off' : '';
  if (c.stage === 'USER SIGN-OFF' && !['consultant', 'engineer'].includes(u.role) && c.requester !== u.id && can('ticket.create')) next = 'Sign off UAT';
  if (c.stage === 'APPROVAL' && can('change.approve')) next = 'Approve for production';
  const kv = (k, v) => `<div>${k}</div><div>${esc(v) || '<span class="ghost">—</span>'}</div>`;
  return page(`${c.ref} · ${c.title}`, next ? `<button class="btn pri" data-act="rfc-next" data-id="${c.id}">${next}</button>` : '', `
  <div class="pipe">${CHANGE_FLOW.map((s, k) => `<span class="${k < i ? 'done' : k === i ? 'now' : ''}">${s}</span>`).join('')}</div>
  ${c.stage === 'UAT' && !allPass ? '<div class="note warn">User sign-off is blocked until every test case has an actual result and passes. No change goes to production without UAT.</div>' : ''}
  ${c.stage === 'USER SIGN-OFF' && !next ? '<div class="note">Waiting for a business user (not the requester or implementer) to sign off UAT.</div>' : ''}
  <div class="bay w21">
    <div class="p"><h2>Request</h2><div class="kv">${kv('Requester', userName(c.requester))}${kv('Description', c.description)}${kv('Justification', c.justification)}${kv('Risk', c.risk)}${kv('Impact', c.impact)}${kv('Implementation plan', c.plan)}${kv('Rollback plan', c.rollback)}${kv('Scheduled', c.scheduled)}${kv('Signed off by', c.signedOffBy ? userName(c.signedOffBy) : '')}${kv('Approved by', c.approvedBy ? userName(c.approvedBy) : '')}${kv('Deployment result', c.deployResult)}${kv('Post-implementation review', c.pir)}</div>
      ${c.stage === 'PRODUCTION' && can('change.manage') ? `<form data-form="rfc-pir" data-id="${c.id}" style="margin-top:12px"><div class="form">${f('Deployment result', `<select name="deployResult">${opts(['Successful', 'Successful with issues', 'Rolled back'], c.deployResult)}</select>`)}${f('Post-implementation review', `<textarea name="pir">${esc(c.pir || '')}</textarea>`, 'wide')}</div><div class="formbar"><button class="btn">Save</button></div></form>` : ''}
    </div>
    <div class="p"><h2>History</h2><ol class="tl">${c.history.slice().reverse().map(h => `<li><time>${dt(h.at)}</time><span><b>${esc(userName(h.by))}</b> ${esc(h.text)}</span></li>`).join('') || '<li style="grid-template-columns:1fr" class="ghost">Raised</li>'}</ol></div>
  </div>
  <div class="bay"><div class="p"><h2>Test cases <span class="aside">UAT evidence</span></h2>
    <table class="t"><thead><tr><th>Case</th><th>Expected</th><th>Actual</th><th>Result</th><th>Tester</th><th>Date</th><th></th></tr></thead><tbody>
    ${c.tests.map(t => `<tr><td>${esc(t.case)}</td><td>${esc(t.expected)}</td><td>${esc(t.actual) || '<span class="ghost">not run</span>'}</td><td>${t.pass == null ? chip('PENDING') : chip(t.pass ? 'PASS' : 'FAIL')}</td><td>${esc(userName(t.tester) || '')}</td><td class="mono">${t.at ? dt(t.at) : ''}</td>
      <td>${['TEST', 'UAT'].includes(c.stage) ? `<button class="btn sm" data-act="rfc-test" data-id="${c.id}" data-t="${t.id}">Record result</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="7" class="empty">No test cases</td></tr>'}</tbody></table>
    ${['DEVELOPMENT', 'TEST', 'UAT'].includes(c.stage) && (can('change.manage') || can('ticket.create')) ? `<form data-form="rfc-case" data-id="${c.id}" class="form" style="margin-top:10px">${f('Test case', '<input type="text" name="case" required>')}${f('Expected result', '<input type="text" name="expected" required>')}<div class="formbar"><button class="btn">Add test case</button></div></form>` : ''}
  </div></div>`, '<a href="#/changes">Changes</a>');
}

/* ---------- contract & timesheets ---------- */
function utilisation(ref = new Date()) {
  const mKey = ref.toISOString().slice(0, 7), q = quarterOf(ref);
  const counted = S.timesheets.filter(t => t.status !== 'REJECTED');
  const monthUsed = counted.filter(t => t.date.startsWith(mKey)).reduce((s, t) => s + t.hours, 0);
  const qMeet = counted.filter(t => t.activity === 'SLA meeting' && new Date(t.date) >= q.start && new Date(t.date) <= q.end).reduce((s, t) => s + t.hours, 0);
  return { monthUsed, monthLeft: S.config.contract.monthlyHours - monthUsed, qMeet, quarter: q.label };
}
function vTimesheets() {
  if (!allowed('ts.submit|admin|sla.view')) return deny('contract and timesheets');
  const c = S.config.contract, u = me(), ut = utilisation(), isAdmin = ROLES[u.role].perms.includes('*');
  const now = new Date();
  const months = [...Array(6)].map((_, i) => { const d = new Date(now.getFullYear(), now.getMonth() - 5 + i, 1); const k = d.toISOString().slice(0, 7); const h = S.timesheets.filter(t => t.status !== 'REJECTED' && t.date.startsWith(k)).reduce((s, t) => s + t.hours, 0); return { label: d.toLocaleString('en-ZA', { month: 'short', year: '2-digit' }), value: h, cls: h > c.monthlyHours ? 'r' : 'b' }; });
  const daysLeft = Math.ceil((new Date(c.renewal) - now) / 864e5);
  const list = (can('ts.submit') && !isAdmin ? S.timesheets.filter(t => t.consultant === u.id) : S.timesheets).slice().sort((a, b) => b.date.localeCompare(a.date));
  return page('Contract & support hours', '', `
  ${ut.monthUsed > c.monthlyHours ? `<div class="note bad">Over-utilisation: ${ut.monthUsed.toFixed(1)}h logged against ${c.monthlyHours}h allocated this month.</div>` : ut.monthUsed > c.monthlyHours * 0.85 ? `<div class="note warn">${(ut.monthUsed / c.monthlyHours * 100).toFixed(0)}% of this month's support allocation used.</div>` : ''}
  <div class="bay c4">
    <div class="p"><h2>Monthly support</h2>${ro(ut.monthUsed.toFixed(1), 0, `/${c.monthlyHours}h`)}<div class="sub">Remaining ${ut.monthLeft.toFixed(1)}h · approved + submitted</div></div>
    <div class="p"><h2>SLA meeting ${ut.quarter}</h2>${ro(ut.qMeet.toFixed(1), 0, `/${c.quarterlyMeetingHours}h`)}<div class="sub">Remaining ${(c.quarterlyMeetingHours - ut.qMeet).toFixed(1)}h</div></div>
    <div class="p"><h2>Renewal</h2>${ro(dOnly(c.renewal), 0, '', 'sm')}<div class="sub">${daysLeft} days · term ${dOnly(c.start)} → ${dOnly(c.end)}</div></div>
    <div class="p"><h2>Pending approval</h2>${ro(S.timesheets.filter(t => t.status === 'SUBMITTED').length, 2)}<div class="sub">timesheet entries</div></div>
  </div>
  <div class="bay w12">
    <div class="p"><h2>Contract</h2><div class="kv"><div>Provider</div><div>${esc(c.provider)}</div><div>Licence</div><div>${esc(c.licence)}</div><div>Monthly support</div><div>${c.monthlyHours} hours</div><div>Quarterly SLA meeting</div><div>${c.quarterlyMeetingHours} hours</div><div>SLA targets</div><div>Standard ${S.config.sla.standard.achievement}% · Executive ${S.config.sla.executive.achievement}%</div><div>Escalation</div><div>${esc(c.escalation)}</div></div>
      <h2 style="margin-top:16px">Hours by month</h2>${bars(months, { max: Math.max(c.monthlyHours, ...months.map(m => m.value)), fmt: v => v.toFixed(1) + 'h' })}</div>
    <div class="p">
      ${can('ts.submit') ? `<form data-form="timesheet"><h2>Log time</h2><div class="form">
        ${f('Date <em>*</em>', `<input type="date" name="date" required value="${ymd(new Date())}">`)}${f('Start <em>*</em>', '<input type="time" name="start" required value="08:30">')}${f('End <em>*</em>', '<input type="time" name="end" required value="10:30">')}
        ${f('Activity', `<select name="activity">${opts(['Support', 'Change', 'Maintenance', 'SLA meeting', 'Training'], 'Support')}</select>`)}
        ${f('Ticket / RFC', `<input type="text" name="ticketRef" list="refs"><datalist id="refs">${[...S.tickets, ...S.changes].map(x => `<option value="${x.ref}">${esc(x.title)}</option>`).join('')}</datalist>`)}
        ${f('Description <em>*</em>', '<input type="text" name="description" required>', 'wide')}
      </div><div class="formbar"><button class="btn pri">Submit timesheet</button></div></form>` : ''}
      <h2 style="margin-top:${can('ts.submit') ? '18px' : '0'}">Entries</h2>
      ${table('ts', list, [{ h: 'Ref', v: t => `<span class="mono">${t.ref}</span>` }, { h: 'Consultant', v: t => esc(userName(t.consultant)) }, { h: 'Date', v: t => `<span class="mono">${t.date} ${t.start || ''}</span>`, sort: t => t.date }, { h: 'Hours', v: t => t.hours.toFixed(2), num: 1 }, { h: 'Activity', v: t => esc(t.activity) }, { h: 'Ticket/RFC', v: t => `<span class="mono">${esc(t.ticketRef)}</span>` }, { h: 'Description', v: t => esc(t.description) },
        { h: 'Status', v: t => chip(t.status) + (t.status === 'SUBMITTED' && isAdmin && t.consultant !== u.id ? ` <button class="btn sm pri" data-act="ts" data-op="APPROVED" data-id="${t.id}">Approve</button> <button class="btn sm" data-act="ts" data-op="REJECTED" data-id="${t.id}">Reject</button>` : '') }], { empty: 'No entries' })}
    </div>
  </div>`);
}

/* ---------- reports ---------- */
const DATASETS = {
  assets: { label: 'Assets', rows: () => visibleAssets(), cols: {
    assetNo: ['Asset no.', a => a.assetNo], barcode: ['Barcode', a => a.barcode], serial: ['Serial', a => a.serial], rfid: ['RFID', a => a.rfid], description: ['Description', a => a.description], category: ['Category', a => a.category],
    dept: ['Department', a => deptName(a.dept)], costCentre: ['Cost centre', a => ccName(a.costCentre)], location: ['Location', a => locName(a.location)], custodian: ['Custodian', a => a.custodian],
    status: ['Status', a => a.status], condition: ['Condition', a => a.condition], verifStatus: ['Verification', a => a.verifStatus], lastVerified: ['Last verified', a => dOnly(a.lastVerified)],
    acqDate: ['Acquired', a => a.acqDate], acqCost: ['Cost', a => a.acqCost], bookValue: ['Carrying value', a => bookValue(a)], glAccount: ['GL', a => a.glAccount] } },
  exceptions: { label: 'Exceptions', rows: () => can('exc.view') ? S.exceptions.filter(x => !x.assetId || inScope(assetById(x.assetId))) : [], cols: {
    ref: ['Ref', x => x.ref], type: ['Type', x => EXC_TYPES[x.type]], asset: ['Asset', x => assetById(x.assetId)?.assetNo || ''], detail: ['Detail', x => x.detail], status: ['Status', x => x.status],
    assignee: ['Assigned', x => userName(x.assignee)], created: ['Raised', x => dOnly(x.createdAt)], source: ['Source', x => x.source], location: ['Location', x => locName(assetById(x.assetId)?.location)] } },
  verifications: { label: 'Verification records', rows: () => S.verifications.filter(v => !v.assetId || inScope(assetById(v.assetId))), cols: {
    project: ['Project', v => S.projects.find(p => p.id === v.projectId)?.name], asset: ['Asset', v => assetById(v.assetId)?.assetNo || v.code], status: ['Result', v => v.status], location: ['Found at', v => locName(v.location)],
    condition: ['Condition', v => v.condition], custodian: ['Custodian', v => v.custodian], by: ['Verified by', v => userName(v.by)], method: ['Method', v => v.method], at: ['Scanned', v => dt(v.scannedAt)], discrepancies: ['Discrepancies', v => v.discrepancies.join('; ')] } },
  movements: { label: 'Movements', rows: () => S.movements.filter(m => inScope(assetById(m.assetId))), cols: {
    ref: ['Ref', m => m.ref], asset: ['Asset', m => assetById(m.assetId).assetNo], from: ['From', m => locName(m.fromLocation)], to: ['To', m => locName(m.toLocation)], fromC: ['From custodian', m => m.fromCustodian], toC: ['To custodian', m => m.toCustodian],
    reason: ['Reason', m => m.reason], status: ['Status', m => m.status], requested: ['Requested by', m => userName(m.requestedBy)], approved: ['Approved by', m => userName(m.approvedBy)], at: ['Requested', m => dOnly(m.requestedAt)] } },
  tickets: { label: 'Incidents & requests', rows: () => visibleTickets(), cols: {
    ref: ['Ref', t => t.ref], type: ['Type', t => t.type], title: ['Title', t => t.title], priority: ['Priority', t => t.priority], service: ['Service', t => t.service], status: ['Status', t => t.status], line: ['Line', t => 'L' + t.line],
    assignee: ['Assigned', t => userName(t.assignee)], created: ['Logged', t => dt(t.createdAt)], respH: ['Response h', t => +(slaState(t).respUsed / 60).toFixed(2)], resH: ['Resolution h', t => +(slaState(t).resUsed / 60).toFixed(2)], sla: ['SLA', t => { const s = slaState(t); return s.done ? (s.resMet ? 'Met' : 'Breached') : { g: 'Within', a: 'Approaching', r: 'Breached' }[s.rag]; }] } },
  timesheets: { label: 'Support utilisation', rows: () => S.timesheets, cols: {
    consultant: ['Consultant', t => userName(t.consultant)], date: ['Date', t => t.date], month: ['Month', t => t.date.slice(0, 7)], hours: ['Hours', t => t.hours], activity: ['Activity', t => t.activity], ref: ['Ticket/RFC', t => t.ticketRef], status: ['Status', t => t.status] } },
  audit: { label: 'Audit trail', rows: () => can('audit.view') ? S.audit : [], cols: {
    seq: ['#', e => e.seq], at: ['When', e => dt(e.at)], user: ['Who', e => e.user], role: ['Role', e => e.role], action: ['What', e => e.action], entity: ['Entity', e => `${e.entity} ${e.entityId}`],
    changes: ['From → to', e => e.changes.map(c => `${c.field}: ${c.from} → ${c.to}`).join('; ')], reason: ['Why', e => e.reason], source: ['Source', e => e.source], where: ['Where', e => e.where] } },
};
const PRESETS = [
  { id: 'register', name: 'Asset register', ds: 'assets', cols: ['assetNo', 'description', 'category', 'location', 'custodian', 'status', 'condition', 'acqCost', 'bookValue'] },
  { id: 'verification', name: 'Asset verification', ds: 'verifications', cols: ['project', 'asset', 'status', 'location', 'condition', 'by', 'at'] },
  { id: 'missing', name: 'Missing assets', ds: 'exceptions', cols: ['ref', 'asset', 'location', 'detail', 'status'], filters: [['type', 'equals', EXC_TYPES.MISSING]] },
  { id: 'found', name: 'Newly found assets', ds: 'exceptions', cols: ['ref', 'detail', 'status', 'created'], filters: [['type', 'equals', EXC_TYPES.UNKNOWN]] },
  { id: 'location', name: 'Location exceptions', ds: 'exceptions', cols: ['ref', 'asset', 'detail', 'status', 'assignee'], filters: [['type', 'equals', EXC_TYPES.LOCATION]] },
  { id: 'costcentre', name: 'Cost centre summary', ds: 'assets', cols: ['costCentre', 'acqCost'], group: 'costCentre' },
  { id: 'condition', name: 'Asset condition', ds: 'assets', cols: ['condition', 'acqCost'], group: 'condition' },
  { id: 'movement', name: 'Asset movements', ds: 'movements', cols: ['ref', 'asset', 'from', 'to', 'toC', 'status', 'approved', 'at'] },
  { id: 'exceptions', name: 'Exception report', ds: 'exceptions', cols: ['ref', 'type', 'asset', 'status', 'assignee', 'created'] },
  { id: 'additions', name: 'Current-year additions', ds: 'assets', cols: ['assetNo', 'description', 'acqDate', 'acqCost', 'verifStatus'], filters: [['acqDate', 'gte', ymd(fyBounds().start)]] },
  { id: 'unverified-high', name: 'High-value unverified', ds: 'assets', cols: ['assetNo', 'description', 'location', 'acqCost', 'lastVerified'], filters: [['acqCost', 'gt', '100000'], ['verifStatus', 'not', 'VERIFIED']] },
  { id: 'sla', name: 'SLA / incident report', ds: 'tickets', cols: ['ref', 'type', 'priority', 'status', 'respH', 'resH', 'sla'] },
  { id: 'utilisation', name: 'Support utilisation', ds: 'timesheets', cols: ['month', 'hours'], group: 'month' },
  { id: 'audit', name: 'Audit report', ds: 'audit', cols: ['seq', 'at', 'user', 'action', 'entity', 'changes', 'reason'] },
];
let rep = null;
function runReport(spec) {
  const ds = DATASETS[spec.ds];
  let rows = ds.rows().map(r => Object.fromEntries(Object.entries(ds.cols).map(([k, [, g]]) => [k, g(r) ?? ''])));
  (spec.filters || []).forEach(([k, op, val]) => {
    if (!k || !ds.cols[k]) return;
    rows = rows.filter(r => { const v = r[k], n = Number(v), m = Number(val);
      return op === 'contains' ? norm(v).includes(norm(val)) : op === 'equals' ? norm(v) === norm(val) : op === 'not' ? norm(v) !== norm(val)
        : op === 'gt' ? n > m : op === 'lt' ? n < m : op === 'gte' ? String(v) >= String(val) : true; });
  });
  if (spec.sort) rows.sort((a, b) => (a[spec.sort] > b[spec.sort] ? 1 : a[spec.sort] < b[spec.sort] ? -1 : 0) * (spec.dir || 1));
  if (spec.group) {
    const g = {}; rows.forEach(r => { const k = r[spec.group] || '(blank)'; const o = g[k] ||= { [spec.group]: k, count: 0 }; spec.cols.filter(c => c !== spec.group).forEach(c => { if (typeof r[c] === 'number') o[c] = (o[c] || 0) + r[c]; }); o.count++; });
    return { headers: [spec.group, 'count', ...spec.cols.filter(c => c !== spec.group)], rows: Object.values(g), grouped: true };
  }
  return { headers: spec.cols, rows };
}
function vReports() {
  if (!can('report.run')) return deny('reports');
  const q = query();
  if (q.preset) { const p = PRESETS.find(x => x.id === q.preset) || S.savedReports.find(x => x.id === q.preset); if (p) rep = JSON.parse(JSON.stringify({ ...p, filters: p.filters || [] })); }
  if (!rep) rep = JSON.parse(JSON.stringify({ ...PRESETS[0], filters: [] }));
  const ds = DATASETS[rep.ds], out = runReport(rep), label = k => ds.cols[k]?.[0] || k;
  const fmtCell = (k, v) => typeof v === 'number' && ['acqCost', 'bookValue'].includes(k) ? money(v) : esc(v);
  return page('Reports', `${saveBtn('rep-csv', 'Export CSV')}${window.XLSX ? saveBtn('rep-xlsx', 'Export Excel') : ''}`, `
  <div class="bay w12">
    <div class="p noprint"><h2>Standard reports</h2><div class="filters">${PRESETS.map(p => `<a class="btn sm ${rep.id === p.id ? 'pri' : ''}" href="#/reports?preset=${p.id}">${esc(p.name)}</a>`).join('')}</div>
      ${S.savedReports.filter(r => r.owner === me().id || r.shared).length ? `<h2 style="margin-top:12px">Saved views</h2><div class="filters">${S.savedReports.filter(r => r.owner === me().id || r.shared).map(p => `<a class="btn sm ${rep.id === p.id ? 'pri' : ''}" href="#/reports?preset=${p.id}">${esc(p.name)}${p.shared ? ' · shared' : ''}</a>`).join('')}</div>` : ''}
      <form data-form="report" style="margin-top:14px"><h2>Builder</h2><div class="form">
        ${f('Dataset', `<select name="ds" data-rep-ds>${opts(Object.entries(DATASETS).map(([k, d]) => [k, d.label]), rep.ds)}</select>`, 'wide')}
        ${f('Columns', `<div class="checks">${Object.entries(ds.cols).map(([k, [l]]) => `<label><input type="checkbox" name="cols" value="${k}" ${rep.cols.includes(k) ? 'checked' : ''}> ${esc(l)}</label>`).join('')}</div>`, 'wide')}
        ${[0, 1].map(i => { const fl = rep.filters[i] || []; return f(`Filter ${i + 1}`, `<div style="display:flex;gap:4px"><select name="fk${i}">${opts(Object.entries(ds.cols).map(([k, [l]]) => [k, l]), fl[0], '—')}</select><select name="fo${i}">${opts([['contains', 'contains'], ['equals', '='], ['not', '≠'], ['gt', '>'], ['lt', '<'], ['gte', '≥']], fl[1] || 'contains')}</select><input type="text" name="fv${i}" value="${esc(fl[2] || '')}" style="width:100%"></div>`, 'wide'); }).join('')}
        ${f('Group by', `<select name="group">${opts(Object.entries(ds.cols).map(([k, [l]]) => [k, l]), rep.group, '(none)')}</select>`)}
        ${f('Sort by', `<select name="sort">${opts(Object.entries(ds.cols).map(([k, [l]]) => [k, l]), rep.sort, '(none)')}</select>`)}
      </div><div class="formbar"><button class="btn pri">Run</button><button type="button" class="btn" data-act="rep-save">Save view</button></div></form>
    </div>
    <div class="p"><h2>${esc(rep.name || 'Custom report')} <span class="aside">${out.rows.length} ${out.grouped ? 'groups' : 'rows'} · generated ${dt(nowISO())} by ${esc(me().name)}</span></h2>
      <div class="tablewrap"><table class="t"><thead><tr>${out.headers.map(h => `<th>${esc(h === 'count' ? 'Count' : label(h))}</th>`).join('')}</tr></thead><tbody>
      ${out.rows.slice(0, 500).map(r => `<tr>${out.headers.map(h => `<td class="${typeof r[h] === 'number' ? 'num' : ''}">${fmtCell(h, r[h])}</td>`).join('')}</tr>`).join('') || `<tr><td class="empty" colspan="${out.headers.length}">No rows match</td></tr>`}
      </tbody></table></div>${out.rows.length > 500 ? `<div class="pager">Showing 500 of ${out.rows.length}; exports include every row.</div>` : ''}
    </div>
  </div>`);
}

/* ---------- audit ---------- */
function vAudit() {
  if (!can('audit.view')) return deny('the audit trail');
  const q = query(), chain = verifyAuditChain();
  let list = S.audit.slice().reverse();
  if (q.q) { const n = norm(q.q); list = list.filter(e => [e.user, e.action, e.entity, e.entityId, e.reason, JSON.stringify(e.changes)].some(v => norm(v).includes(n))); }
  return page('Audit trail', `${saveBtn('export-audit', 'Export CSV')}<button class="btn" data-act="verify-chain">Verify integrity</button>`, `
  <div class="note ${chain.ok ? 'ok' : 'bad'}">${chain.ok ? `Hash chain intact across ${chain.count} entries. Each entry includes the hash of the one before it, so any edit or deletion breaks every hash after it.` : `Chain broken at entry ${chain.brokenAt}: the log has been altered outside the application.`}</div>
  <div class="bay"><div class="p">
    <form class="filters" data-form="audit-filter"><input type="search" name="q" value="${esc(q.q || '')}" placeholder="Filter by who, what, entity, reason…" aria-label="Filter audit"><button class="btn">Filter</button></form>
    ${table('audit' + (q.q || ''), list, [
      { h: '#', v: e => `<span class="mono ghost">${e.seq}</span>`, num: 1 }, { h: 'When', v: e => `<span class="mono">${dt(e.at)}</span>` },
      { h: 'Who', v: e => `${esc(e.user)}<div class="ghost">${esc(e.role)}</div>` }, { h: 'What', v: e => `<span class="mono">${esc(e.action)}</span>` },
      { h: 'Record', v: e => `${esc(e.entity)} <span class="mono">${esc(e.entityId)}</span>` },
      { h: 'From → to', v: e => e.changes.map(c => `${esc(c.field)}: <span class="ghost">${esc(String(c.from).slice(0, 60))}</span> → ${esc(String(c.to).slice(0, 60))}`).join('<br>') },
      { h: 'Why', v: e => esc(e.reason) }, { h: 'Where', v: e => `${esc(e.source)}<div class="ghost">${esc(e.where)}</div>` },
      { h: 'Hash', v: e => `<span class="mono ghost">${e.hash.slice(0, 8)}</span>` },
    ], { pageSize: 40 })}
  </div></div>`);
}

/* ---------- system health & integrations ---------- */
function vHealth() {
  if (!allowed('health.view|admin')) return deny('system health');
  const bytes = JSON.stringify(S).length * 2;
  const limit = 5 * 1024 * 1024;
  const photos = S.verifications.reduce((s, v) => s + (v.photos || []).reduce((t, p) => t + p.length * 2, 0), 0);
  const auditBytes = JSON.stringify(S.audit).length * 2;
  const chain = verifyAuditChain();
  afterRender.push(async () => { if (navigator.storage?.estimate) { const e = await navigator.storage.estimate(); const el = $('#quota'); if (el) el.textContent = `${(e.usage / 1048576).toFixed(1)} MB used of ${(e.quota / 1048576).toFixed(0)} MB browser quota`; } });
  const cap = [['Assets', S.assets.length, 2000], ['Verification records', S.verifications.length, 5000], ['Exceptions', S.exceptions.length, 3000], ['Audit entries', S.audit.length, 20000], ['Tickets', S.tickets.length, 2000]];
  const mb = b => (b / 1048576).toFixed(2) + ' MB';
  const integrations = [
    ['CSV import/export', 'Active', 'ok', 'Reconciliation import, reports, audit export'],
    ['Excel (XLSX) import/export', window.XLSX ? 'Active' : 'Library not loaded', window.XLSX ? 'ok' : 'warn', 'SheetJS loaded from cdnjs'],
    ['Keyboard-wedge barcode / RFID', 'Active', 'ok', 'Any HID-mode scanner'],
    ['Camera barcode / QR', ScannerAdapters.camera.supported() ? 'Active' : 'Unavailable here', ScannerAdapters.camera.supported() ? 'ok' : '', 'BarcodeDetector API (Chrome/Edge/Android) in a direct deployment; the shared view blocks the camera'],
    ['Serial RFID reader', ScannerAdapters.serial.supported() ? 'Active' : 'Unavailable here', ScannerAdapters.serial.supported() ? 'ok' : '', 'Web Serial API (desktop Chrome/Edge) in a direct deployment'],
    ['File exports (CSV, Excel, backup)', canSave() ? 'Active' : 'Unavailable here', canSave() ? 'ok' : 'warn', inViewer ? 'Through the viewer\'s save prompt' : 'Browser download'],
    ['REST API / webhooks', 'Needs server', 'warn', 'Requires the Laravel backend: Sanctum tokens, rate limiting, /api/v1'],
    ['ERP / GL scheduled import (SFTP, DB)', 'Needs server', 'warn', 'Requires queue workers + scheduler and an approved connection'],
    ['Email / SMS notifications', 'Needs server', 'warn', 'In-app notifications active; SMTP/SMS gateway credentials required'],
    ['Identity provider (SAML/OIDC, MFA)', 'Needs server', 'warn', 'Prototype uses a user switcher in place of sign-in'],
  ];
  return page('System health', saveBtn('backup', 'Download backup'), `
  <div class="bay c4">
    <div class="p"><h2>Application</h2><div>${rag(navigator.onLine ? 'g' : 'a')}<b>${navigator.onLine ? 'Online' : 'Offline (local mode)'}</b></div><div class="sub">Automation last ran ${esc(S.automation.lastRun?.daily || 'never')}</div></div>
    <div class="p"><h2>Audit chain</h2><div>${rag(chain.ok ? 'g' : 'r')}<b>${chain.ok ? 'Intact' : 'Broken at ' + chain.brokenAt}</b></div><div class="sub">${S.audit.length} entries</div></div>
    <div class="p"><h2>Device sync queue</h2>${ro(deviceQueue.length, 3, '', deviceQueue.length ? 'amber' : '')}<div class="sub">${S.session.holdSync ? 'Held (offline mode)' : 'Auto-sync on'}</div></div>
    <div class="p"><h2>Storage</h2>${ro((bytes / limit * 100).toFixed(1), 0, '%', bytes / limit > .8 || !storageOK ? 'badc' : '')}<div class="sub">${storageOK ? `${mb(bytes)} of ~5 MB local limit` : 'Not saving: storage blocked or full'}</div></div>
  </div>
  ${bytes / limit > .8 ? '<div class="note bad">Local storage above 80%. Download a backup and clear old photos, or move to the server deployment.</div>' : ''}
  <div class="bay c2">
    <div class="p"><h2>Storage breakdown</h2><div class="kv"><div>Application data</div><div class="mono">${mb(bytes)}</div><div>Photos</div><div class="mono">${mb(photos)}</div><div>Audit log</div><div class="mono">${mb(auditBytes)}</div><div>Browser quota</div><div class="mono" id="quota">checking…</div>
      <div>Retention: audit</div><div>${S.config.retention.auditYears} years</div><div>Retention: photos</div><div>${S.config.retention.photosYears} years</div><div>Retention: backups</div><div>${S.config.retention.backupsDays} days</div></div></div>
    <div class="p"><h2>Capacity <span class="aside">warning at 80% of planning limit</span></h2>${bars(cap.map(([l, v, m]) => ({ label: `${l} (${v}/${m})`, value: v / m * 100, cls: v / m > .8 ? 'r' : 'g' })), { max: 100, fmt: v => v.toFixed(0) + '%' })}</div>
  </div>
  <div class="bay"><div class="p"><h2>Integration adapters</h2><table class="t"><thead><tr><th>Adapter</th><th>Status</th><th>Notes</th></tr></thead><tbody>${integrations.map(([n, s, c, d]) => `<tr><td>${esc(n)}</td><td><span class="chip ${c}">${esc(s)}</span></td><td class="muted">${esc(d)}</td></tr>`).join('')}</tbody></table></div></div>`);
}

/* ---------- administration ---------- */
function vAdmin(tab) {
  if (!ROLES[me().role].perms.includes('*')) return deny('administration');
  tab = tab || query().tab || 'users';
  const tabs = [['users', 'Users'], ['roles', 'Roles & permissions'], ['org', 'Organisation'], ['sla', 'SLA rules'], ['match', 'Matching rules'], ['config', 'Configuration'], ['data', 'Data & backup']];
  let body = '';
  if (tab === 'users') body = `<div class="bay w21"><div class="p">${table('users', S.users, [{ h: 'Name', v: u => esc(u.name) }, { h: 'Role', v: u => `<select data-act="set-role" data-id="${u.id}" aria-label="Role for ${esc(u.name)}">${opts(Object.entries(ROLES).map(([k, r]) => [k, r.name]), u.role)}</select>` }, { h: 'Department', v: u => esc(deptName(u.dept)) }, { h: 'Scope', v: u => esc(ROLES[u.role].scope) }])}</div>
    <form class="p" data-form="user"><h2>Add user</h2><div class="form">${f('Name <em>*</em>', '<input type="text" name="name" required>', 'wide')}${f('Role', `<select name="role">${opts(Object.entries(ROLES).map(([k, r]) => [k, r.name]), 'readonly')}</select>`, 'wide')}${f('Department', `<select name="dept">${deptOpts('')}</select>`, 'wide')}${f('Cost centres (cc managers)', `<select name="ccs">${ccOpts('')}</select>`, 'wide')}</div><div class="formbar"><button class="btn pri">Add user</button></div></form></div>`;
  if (tab === 'roles') { const all = [...new Set(Object.values(ROLES).flatMap(r => r.perms).filter(p => p !== '*'))].sort();
    body = `<div class="bay"><div class="p tablewrap"><table class="t"><thead><tr><th>Permission</th>${Object.values(ROLES).map(r => `<th style="writing-mode:vertical-rl;transform:rotate(180deg)">${esc(r.name)}</th>`).join('')}</tr></thead><tbody>${all.map(p => `<tr><td class="mono">${p}</td>${Object.values(ROLES).map(r => `<td>${r.perms.includes('*') || r.perms.includes(p) ? '<span class="okc">●</span>' : '<span class="ghost">·</span>'}</td>`).join('')}</tr>`).join('')}
      <tr><td><b>Data scope</b></td>${Object.values(ROLES).map(r => `<td class="mono">${r.scope}</td>`).join('')}</tr></tbody></table><p class="sub">Every route and action checks these permissions; scoped roles only ever see assets in their department or cost centre, including in search, reports and exports. Approvers can never approve their own requests.</p></div></div>`; }
  if (tab === 'org') body = `<div class="bay c3">
    <div class="p"><h2>Departments</h2>${table('depts', S.departments, [{ h: 'Code', v: d => `<span class="mono">${esc(d.code)}</span>` }, { h: 'Name', v: d => esc(d.name) }, { h: 'Assets', v: d => S.assets.filter(a => a.dept === d.id).length, num: 1 }])}<form data-form="org" data-kind="departments" class="form">${f('Code', '<input type="text" name="code" required>')}${f('Name', '<input type="text" name="name" required>')}<div class="formbar"><button class="btn">Add</button></div></form></div>
    <div class="p"><h2>Locations</h2>${table('locs', S.locations, [{ h: 'Code', v: l => `<span class="mono">${esc(l.code)}</span>` }, { h: 'Name', v: l => esc(l.name) }, { h: 'Assets', v: l => S.assets.filter(a => a.location === l.id).length, num: 1 }])}<form data-form="org" data-kind="locations" class="form">${f('Code', '<input type="text" name="code" required>')}${f('Name', '<input type="text" name="name" required>')}<div class="formbar"><button class="btn">Add</button></div></form></div>
    <div class="p"><h2>Cost centres</h2>${table('ccs', S.costCentres, [{ h: 'Code', v: c => `<span class="mono">${esc(c.code)}</span>` }, { h: 'Name', v: c => esc(c.name) }, { h: 'Dept', v: c => esc(deptName(c.dept)) }])}<form data-form="org" data-kind="costCentres" class="form">${f('Code', '<input type="text" name="code" required pattern="\\d{4}">')}${f('Name', '<input type="text" name="name" required>')}${f('Department', `<select name="dept">${deptOpts('')}</select>`)}<div class="formbar"><button class="btn">Add</button></div></form></div></div>`;
  if (tab === 'sla') body = `<form class="bay c2" data-form="sla">${['standard', 'executive'].map(k => { const r = S.config.sla[k]; return `<div class="p"><h2>${esc(r.label)}</h2><div class="form">
    ${f('Achievement target %', `<input type="number" name="${k}.achievement" value="${r.achievement}" min="1" max="100">`)}
    ${f('Clock', `<select name="${k}.allDay">${opts([['0', 'Business hours'], ['1', '24/7']], r.allDay ? '1' : '0')}</select>`)}
    ${f('Support opens', `<input type="time" name="${k}.open" value="${r.open}">`)}${f('Support closes', `<input type="time" name="${k}.close" value="${r.close}">`)}
    ${['P1', 'P2', 'P3', 'P4'].map(p => f(`${p} response / resolution (h)`, `<div style="display:flex;gap:4px"><input type="number" step="0.25" min="0.25" name="${k}.${p}.resp" value="${r.targets[p].resp}"><input type="number" step="0.25" min="0.25" name="${k}.${p}.res" value="${r.targets[p].res}"></div>`)).join('')}
    </div></div>`; }).join('')}
    <div class="p full"><div class="form">${f('Amber warning at % of target used', `<input type="number" name="amber" min="10" max="99" value="${Math.round(S.config.slaAmberAt * 100)}">`)}${f('Public holidays (one per line, YYYY-MM-DD)', `<textarea name="holidays">${esc(S.config.holidays.join('\n'))}</textarea>`, 'wide')}${f('Reason for change <em>*</em>', '<input type="text" name="_reason" required>', 'wide')}</div><div class="formbar"><button class="btn pri">Save SLA rules</button></div></div></form>`;
  if (tab === 'match') { const m = S.config.match; body = `<form class="bay" data-form="match"><div class="p"><div class="form">
    ${f('Primary keys (checked in order)', `<div class="checks">${m.primary.map(p => `<label><input type="checkbox" name="p.${p.key}" ${p.on ? 'checked' : ''}> ${p.key}</label>`).join('')}</div>`, 'wide', 'Asset number → EXACT; barcode/serial/RFID → HIGH CONFIDENCE')}
    ${f('Secondary matching', `<label class="checks"><input type="checkbox" name="secondaryOn" ${m.secondaryOn ? 'checked' : ''}> Score description, cost centre, date and value when no key matches</label>`, 'wide')}
    ${Object.entries(m.weights).map(([k, v]) => f(`Weight: ${k}`, `<input type="number" name="w.${k}" value="${v}" min="0" max="100">`)).join('')}
    ${f('POSSIBLE MATCH threshold', `<input type="number" name="possibleAt" value="${m.possibleAt}" min="1" max="100">`)}
    ${f('Value tolerance %', `<input type="number" step="0.1" name="valueTolerancePct" value="${m.valueTolerancePct}" min="0">`)}
    ${f('Description similarity minimum (0–1)', `<input type="number" step="0.05" name="descriptionMin" value="${m.descriptionMin}" min="0" max="1">`)}
    ${f('Reason for change <em>*</em>', '<input type="text" name="_reason" required placeholder="Reference the approved RFC">', 'wide')}
  </div><div class="formbar"><button class="btn pri">Save matching rules</button></div></div></form>`; }
  if (tab === 'config') body = `<form class="bay c2" data-form="config"><div class="p"><h2>Asset categories</h2>${f('One per line: name | GL | useful life', `<textarea name="categories" style="min-height:160px">${esc(S.config.categories.map(c => `${c.name} | ${c.gl} | ${c.life}`).join('\n'))}</textarea>`)}</div>
    <div class="p"><h2>Conditions</h2>${f('One per line', `<textarea name="conditions" style="min-height:160px">${esc(S.config.conditions.join('\n'))}</textarea>`)}</div>
    <div class="p"><h2>Custom asset fields</h2>${f('One per line: key | label', `<textarea name="customFields">${esc(S.config.customFields.map(c => `${c.key} | ${c.label}`).join('\n'))}</textarea>`)}</div>
    <div class="p"><h2>Contract</h2><div class="form">${f('Monthly support hours', `<input type="number" name="monthlyHours" value="${S.config.contract.monthlyHours}">`)}${f('Quarterly meeting hours', `<input type="number" name="quarterlyMeetingHours" value="${S.config.contract.quarterlyMeetingHours}">`)}${f('Renewal date', `<input type="date" name="renewal" value="${S.config.contract.renewal}">`)}${f('Audit retention (years)', `<input type="number" name="auditYears" value="${S.config.retention.auditYears}" min="5">`)}</div></div>
    <div class="p full">${f('Reason for change <em>*</em>', '<input type="text" name="_reason" required>')}<div class="formbar"><button class="btn pri">Save configuration</button></div></div></form>`;
  if (tab === 'data') body = `<div class="bay c3">
    <div class="p"><h2>Backup</h2><p class="sub">Full state including the audit chain, as JSON. Store it encrypted; it contains every record.</p><div class="formbar">${canSave() ? '<button class="btn pri" data-act="backup">Download backup</button>' : '<span class="ghost">Saving files is not available in this view.</span>'}</div></div>
    <form class="p" data-form="restore"><h2>Restore</h2><p class="sub">The backup's audit chain is verified before anything is replaced. A broken chain is refused.</p>${f('Backup file', '<input type="file" name="file" accept="application/json,.json" required>')}<div class="formbar"><button class="btn danger">Restore</button></div></form>
    <div class="p"><h2>Reset prototype</h2><p class="sub">Replaces all data with the sample organisation. Download a backup first if you need this data.</p><div class="formbar"><button class="btn danger" data-act="reset">Reset to sample data</button></div></div></div>`;
  return page('Administration', '', `<div class="tabs">${tabs.map(([k, l]) => `<a href="#/settings?tab=${k}" class="${tab === k ? 'on' : ''}">${l}</a>`).join('')}</div>${body}`);
}

/* ================= ACTIONS ================= */
const ACT = {
  sort: el => { const st = tstate[el.dataset.t]; const i = +el.dataset.i; st.dir = st.sort === i ? -st.dir : 1; st.sort = i; render(); },
  page: el => { tstate[el.dataset.t].page += +el.dataset.d; render(); },
  notif: () => {
    const d = $('#drawer'), u = me(); d.hidden = !d.hidden; if (d.hidden) return;
    const list = myNotifications().slice(0, 40);
    d.innerHTML = list.map(n => `<div class="n ${n.read.includes(u.id) ? '' : 'unread'}"><time>${dt(n.at)}</time>${n.link ? `<a href="${n.link}">${esc(n.text)}</a>` : esc(n.text)}</div>`).join('') || '<div class="n ghost">No notifications</div>';
    list.forEach(n => { if (!n.read.includes(u.id)) n.read.push(u.id); }); save();
  },
  approval: guard(async el => { const ok = el.dataset.ok === '1'; const v = await ask(ok ? 'Approve request' : 'Reject request', [{ name: 'note', label: ok ? 'Approval note' : 'Reason for rejection', required: !ok }], ok ? 'Approve' : 'Reject'); if (!v) return; decideApproval(el.dataset.id, ok, v.note); toast(ok ? 'Approved and applied' : 'Rejected', 'ok'); }),
  transition: guard(async el => {
    const a = assetById(el.dataset.id);
    const v = await ask(`Change status of ${a.assetNo}`, [{ name: 'to', label: 'New status', type: 'select', options: opts(TRANSITIONS[a.status].map(s => [s, s + (SENSITIVE_TRANSITIONS.includes(s) ? ' (needs approval)' : '')])) }, { name: 'reason', label: 'Reason', required: true }]);
    if (!v) return; const ap = requestTransition(a, v.to, v.reason); toast(ap ? `${ap.ref} sent for approval` : `Status changed to ${v.to}`, 'ok');
  }),
  'export-assets': () => { const rows = filteredAssets(); download('asset-register.csv', toCSV([['Asset no', 'Barcode', 'RFID', 'Serial', 'Description', 'Category', 'Department', 'Cost centre', 'Location', 'Custodian', 'Status', 'Condition', 'Verification', 'Last verified', 'Acquired', 'Cost', 'Carrying value', 'GL'], ...rows.map(a => [a.assetNo, a.barcode, a.rfid, a.serial, a.description, a.category, deptName(a.dept), ccName(a.costCentre), locName(a.location), a.custodian, a.status, a.condition, a.verifStatus, dOnly(a.lastVerified), a.acqDate, a.acqCost, bookValue(a), a.glAccount])])); audit('export', 'report', 'asset-register', [], `${rows.length} rows`); save(); },
  'close-project': guard(async el => { const p = S.projects.find(x => x.id === el.dataset.id); const st = projectStats(p); const v = await ask(`Close ${p.name}?`, [{ name: 'confirm', label: `${st.notVerified} unverified assets will be marked MISSING and raised as exceptions. Type CLOSE to continue.`, required: true }], 'Close campaign'); if (!v) return; if (v.confirm !== 'CLOSE') throw new Error('Type CLOSE to confirm.'); const n = closeProject(p); toast(`Campaign closed: ${n} assets flagged missing`, 'ok'); }),
  camera: () => { if (scan.camera) { stopCamera(); render(); } else startCamera(); },
  serial: () => { if (!scan.serial) connectSerial(); },
  'scan-cancel': () => { scan.current = null; scan.photos = []; render(); },
  sync: guard(() => { const r = syncQueue(); toast(r.reason ? `Not synced: ${r.reason}` : `${r.synced} verification${r.synced === 1 ? '' : 's'} synced`, r.reason ? 'bad' : 'ok'); }),
  holdsync: guard(el => { S.session.holdSync = el.checked; audit('device.sync.' + (el.checked ? 'held' : 'resumed'), 'device', S.session.device, [], ''); if (!el.checked) syncQueue(); }),
  'gen-far': () => download('test-financial-register.csv', buildTestFAR()),
  'load-far': () => loadImportText(buildTestFAR(), 'test-financial-register.csv', `Test financial register ${ymd(new Date())}`, 'Financial Asset Register'),
  'imp-reset': () => { Object.keys(imp).forEach(k => delete imp[k]); imp.stage = 'upload'; render(); },
  'imp-back': () => { imp.stage = 'map'; render(); },
  'imp-errors': () => download('import-errors.csv', toCSV([['Line', 'Identifier', 'Errors', 'Warnings'], ...imp.validated.filter(r => r.errors.length || r.warnings.length).map(r => [r.line, r.data.assetNo || r.data.serial || '', r.errors.join('; '), r.warnings.join('; ')])])),
  'imp-commit': guard(async () => { const i = commitImport(imp.name, imp.kind, imp.headers, imp.mapping, imp.validated); Object.keys(imp).forEach(k => delete imp[k]); imp.stage = 'upload'; toast(`${i.ref}: ${i.valid} rows imported`, 'ok'); go('#/reconciliation'); }),
  'run-recon': guard(el => { if (!can('recon.run')) throw new Error('No permission'); const r = runReconciliation(el.dataset.id); go('#/reconciliation/' + r.id); }),
  'approve-recon': guard(async el => {
    const run = S.recons.find(r => r.id === el.dataset.id); const open = S.exceptions.filter(x => x.runId === run.id && x.status !== 'CLOSED').length;
    if (run.by === me().id) throw new Error('Segregation of duties: the person who ran the reconciliation cannot approve it.');
    const v = await ask('Approve reconciliation', [{ name: 'note', label: open ? `${open} exceptions are still open. Approving records a qualified sign-off — state why.` : 'Sign-off note', required: !!open, type: 'textarea' }], open ? 'Approve with qualification' : 'Approve');
    if (!v) return; run.status = 'APPROVED'; run.approvedBy = me().id; run.approvedAt = nowISO(); run.approvalNote = v.note; run.openAtApproval = open;
    audit('reconciliation.approved', 'reconciliation', run.ref, [{ field: 'status', from: 'OPEN', to: 'APPROVED' }], v.note || 'No open exceptions');
  }),
  exc: guard(async el => {
    const x = S.exceptions.find(e => e.id === el.dataset.id), op = el.dataset.op;
    let note = '';
    if (op === 'reject' || op === 'investigate') { const v = await ask(op === 'reject' ? 'Reject resolution' : 'Start investigation', [{ name: 'note', label: 'Note', required: op === 'reject' }]); if (!v) return; note = v.note; }
    excAction(x, op, { note }); toast(`${x.ref}: ${x.status}`, 'ok');
  }),
  'exc-assign': guard(async el => { const x = S.exceptions.find(e => e.id === el.dataset.id); const v = await ask('Reassign exception', [{ name: 'userId', label: 'Assign to', type: 'select', required: true, options: userOpts(x.assignee, u => can('exc.work', u)) }, { name: 'note', label: 'Note' }]); if (!v) return; excAction(x, 'assign', v); }),
  'export-exc': () => { const rows = S.exceptions.filter(x => !x.assetId || inScope(assetById(x.assetId))); download('exceptions.csv', toCSV([['Ref', 'Type', 'Asset', 'Detail', 'Status', 'Assigned', 'Raised', 'Source', 'Resolution'], ...rows.map(x => [x.ref, EXC_TYPES[x.type], assetById(x.assetId)?.assetNo || '', x.detail, x.status, userName(x.assignee), x.createdAt, x.source, x.resolution?.note || ''])])); audit('export', 'report', 'exceptions', [], `${rows.length} rows`); save(); },
  move: guard(async el => {
    const m = S.movements.find(x => x.id === el.dataset.id), a = assetById(m.assetId), op = el.dataset.op;
    if (op === 'approve' || op === 'reject') {
      if (!can('move.approve') || !inScope(a)) throw new Error('No permission to approve this movement.');
      if (m.requestedBy === me().id) throw new Error('Segregation of duties: you cannot approve your own request.');
      const v = await ask(op === 'approve' ? 'Approve movement' : 'Reject movement', [{ name: 'note', label: 'Note', required: op === 'reject' }]); if (!v) return;
      m.status = op === 'approve' ? 'APPROVED' : 'REJECTED'; m.approvedBy = me().id; m.decidedAt = nowISO(); m.note = v.note;
      if (op === 'approve' && a.status === 'IN SERVICE') applyLifecycle(a, 'TRANSFERRED', `Movement ${m.ref} approved`);
      audit('movement.' + op, 'movement', m.ref, [{ field: 'status', from: 'REQUESTED', to: m.status }], v.note);
      notify(m.requestedBy, `${m.ref} ${m.status.toLowerCase()}`, '#/movements');
    } else {
      const v = await ask(`Confirm ${a.assetNo} at ${locName(m.toLocation)}`, [{ name: 'code', label: 'Scan the asset tag at the destination', required: true, attrs: 'autofocus autocomplete="off"' }], 'Confirm arrival');
      if (!v) return; if (findByCode(v.code)?.id !== a.id) throw new Error('Scanned tag does not match this asset. Movement not confirmed.');
      const before = { location: a.location, custodian: a.custodian, dept: a.dept };
      a.prevLocation = a.location; a.prevCustodian = a.custodian; a.location = m.toLocation; a.custodian = m.toCustodian; if (m.toDept) a.dept = m.toDept;
      audit('asset.moved', 'asset', a.id, diff(before, a, ['location', 'custodian', 'dept']), `${m.ref}: ${m.reason}`, 'Movement');
      if (a.status === 'TRANSFERRED') applyLifecycle(a, 'IN SERVICE', `Arrival confirmed by scan (${m.ref})`);
      m.status = 'COMPLETED'; m.completedAt = nowISO(); m.confirmedBy = me().id;
      audit('movement.completed', 'movement', m.ref, [{ field: 'status', from: 'APPROVED', to: 'COMPLETED' }], 'Tag scanned at destination');
      toast(`${a.assetNo} register updated`, 'ok');
    }
  }),
  'raise-dups': guard(() => {
    const qd = dataQuality(visibleAssets()); let n = 0;
    qd.issues.filter(i => i.kind.startsWith('Duplicate')).forEach(i => { const t = i.kind === 'Duplicate serial' ? 'DUP_SERIAL' : 'DUP_ASSETNO'; const before = S.exceptions.length; raiseException({ type: t, assetId: i.asset.id, detail: `${i.kind}: ${i.detail} is shared with another asset.`, key: norm(i.detail), source: 'Data quality engine' }); if (S.exceptions.length > before) n++; });
    toast(n ? `${n} duplicate exceptions raised` : 'No new duplicates — all already have open exceptions', 'ok');
  }),
  tassign: guard(async el => {
    const t = S.tickets.find(x => x.id === el.dataset.id), role = LINE_ROLE[t.line];
    const v = await ask(`Assign ${t.ref} (L${t.line})`, [{ name: 'userId', label: 'Engineer', type: 'select', required: true, options: userOpts(t.assignee, u => u.role === role || ROLES[u.role].perms.includes('*')) }]);
    if (!v) return; const from = t.assignee; t.assignee = v.userId; ticketEvent(t, `Assigned to ${userName(v.userId)}`, { action: 'assigned', changes: [{ field: 'assignee', from: userName(from), to: userName(v.userId) }] });
    setTicketStatus(t, 'ASSIGNED'); notify(v.userId, `${t.ref} assigned to you`, '#/incidents/' + t.id);
  }),
  tstatus: guard(async el => { const t = S.tickets.find(x => x.id === el.dataset.id); let note = ''; if (['PENDING INFORMATION', 'IN PROGRESS'].includes(el.dataset.to) && t.status === 'USER VALIDATION' || el.dataset.to === 'PENDING INFORMATION') { const v = await ask('Note', [{ name: 'note', label: el.dataset.to === 'PENDING INFORMATION' ? 'What information is needed?' : 'Why is it not fixed?', required: true }]); if (!v) return; note = v.note; } setTicketStatus(t, el.dataset.to, note); }),
  tresolve: guard(async el => { const t = S.tickets.find(x => x.id === el.dataset.id); const v = await ask(`Resolve ${t.ref}`, [{ name: 'resolution', label: 'Resolution', required: true, type: 'textarea' }, { name: 'rootCause', label: 'Root cause', required: t.type === 'Incident' }]); if (!v) return; t.resolution = v.resolution; t.rootCause = v.rootCause; setTicketStatus(t, 'RESOLVED', v.resolution); }),
  tescalate: guard(async el => {
    const t = S.tickets.find(x => x.id === el.dataset.id); const v = await ask(`Escalate ${t.ref} to L${t.line + 1}`, [{ name: 'note', label: 'Diagnosis so far / reason', required: true, type: 'textarea' }]); if (!v) return;
    const from = t.line; t.line++; t.assignee = null; if (!t.respondedAt) t.respondedAt = nowISO();
    ticketEvent(t, `Escalated L${from} → L${t.line}: ${v.note}`, { action: 'escalated', changes: [{ field: 'line', from: 'L' + from, to: 'L' + t.line }] });
    setTicketStatus(t, 'ESCALATED'); notify('role:' + LINE_ROLE[t.line], `${t.ref} escalated to L${t.line}`, '#/incidents/' + t.id);
    if (t.service === 'executive' || t.priority === 'P1') notify('role:exec', `${t.ref} (${t.priority}) escalated to L${t.line}`, '#/incidents/' + t.id);
  }),
  'gen-review': guard(() => { const r = buildReview(); S.reviews.push(r); audit('sla.review.generated', 'review', r.quarter, [], 'Quarter close'); go('#/sla/review/' + r.id); }),
  'review-next': guard(el => { const r = S.reviews.find(x => x.id === el.dataset.id); const flow = ['DRAFT', 'REVIEWED', 'MEETING HELD', 'MINUTES APPROVED']; const from = r.status; if (from === 'MEETING HELD' && !r.minutes.trim()) throw new Error('Record the minutes before approving them.'); r.status = flow[flow.indexOf(from) + 1]; audit('sla.review.' + r.status.toLowerCase().replace(/ /g, '_'), 'review', r.quarter, [{ field: 'status', from, to: r.status }], ''); }),
  'review-done': guard(el => { const r = S.reviews.find(x => x.id === el.dataset.id); const a = r.actions[+el.dataset.i]; a.done = true; a.doneAt = nowISO(); audit('sla.review.action_done', 'review', r.quarter, [{ field: 'action', from: 'open', to: 'done' }], a.text); }),
  'rfc-next': guard(async el => {
    const c = S.changes.find(x => x.id === el.dataset.id), i = CHANGE_FLOW.indexOf(c.stage), to = CHANGE_FLOW[i + 1], u = me();
    if (c.stage === 'UAT' && !(c.tests.length && c.tests.every(t => t.pass === true))) throw new Error('All UAT test cases must pass first.');
    if (c.stage === 'USER SIGN-OFF') { if (c.requester === u.id || ['consultant', 'engineer'].includes(u.role)) throw new Error('Sign-off must come from a business user who did not request or build the change.'); c.signedOffBy = u.id; }
    if (c.stage === 'APPROVAL') { if (!can('change.approve')) throw new Error('Only change approvers can release to production.'); c.approvedBy = u.id; }
    const v = await ask(`${c.ref}: ${c.stage} → ${to}`, [{ name: 'note', label: 'Note / evidence', required: ['USER SIGN-OFF', 'APPROVAL'].includes(c.stage) }]); if (!v) return;
    c.history.push({ at: nowISO(), by: u.id, text: `${c.stage} → ${to}${v.note ? ': ' + v.note : ''}` });
    audit('change.stage', 'change', c.ref, [{ field: 'stage', from: c.stage, to }], v.note); c.stage = to;
    if (to === 'USER SIGN-OFF') notify('role:asset_mgr', `${c.ref} awaits UAT sign-off`, '#/changes/' + c.id);
    if (to === 'APPROVAL') notify('role:exec', `${c.ref} awaits production approval`, '#/changes/' + c.id);
  }),
  'rfc-test': guard(async el => {
    const c = S.changes.find(x => x.id === el.dataset.id), t = c.tests.find(x => x.id === el.dataset.t);
    const v = await ask('Record test result', [{ name: 'actual', label: `Actual result (expected: ${t.expected})`, required: true, value: t.actual }, { name: 'pass', label: 'Outcome', type: 'select', options: opts([['1', 'Pass'], ['0', 'Fail']]) }]); if (!v) return;
    const from = t.pass; t.actual = v.actual; t.pass = v.pass === '1'; t.tester = me().id; t.at = nowISO();
    c.history.push({ at: t.at, by: me().id, text: `Test "${t.case}": ${t.pass ? 'PASS' : 'FAIL'}` });
    audit('change.test', 'change', c.ref, [{ field: t.case, from: from == null ? 'not run' : from ? 'pass' : 'fail', to: t.pass ? 'pass' : 'fail' }], v.actual);
  }),
  ts: guard(el => { const t = S.timesheets.find(x => x.id === el.dataset.id); if (t.consultant === me().id) throw new Error('You cannot approve your own timesheet.'); const from = t.status; t.status = el.dataset.op; t.approvedBy = me().id; audit('timesheet.' + t.status.toLowerCase(), 'timesheet', t.ref, [{ field: 'status', from, to: t.status }], ''); notify(t.consultant, `${t.ref} ${t.status.toLowerCase()}`, '#/timesheets'); }),
  'rep-csv': () => { const out = runReport(rep); const ds = DATASETS[rep.ds]; download((rep.name || 'report').replace(/\W+/g, '-').toLowerCase() + '.csv', toCSV([out.headers.map(h => h === 'count' ? 'Count' : ds.cols[h]?.[0] || h), ...out.rows.map(r => out.headers.map(h => r[h]))])); audit('export', 'report', rep.name || 'custom', [], `${out.rows.length} rows CSV`); save(); },
  'rep-xlsx': () => { const out = runReport(rep); const ds = DATASETS[rep.ds]; const ws = XLSX.utils.aoa_to_sheet([out.headers.map(h => h === 'count' ? 'Count' : ds.cols[h]?.[0] || h), ...out.rows.map(r => out.headers.map(h => r[h]))]); const wb = XLSX.utils.book_new(); XLSX.utils.book_append_sheet(wb, ws, 'Report'); download((rep.name || 'report').replace(/\W+/g, '-').toLowerCase() + '.xlsx', XLSX.write(wb, { type: 'array', bookType: 'xlsx' }), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); audit('export', 'report', rep.name || 'custom', [], `${out.rows.length} rows XLSX`); save(); },
  'rep-save': guard(async () => { const v = await ask('Save report view', [{ name: 'name', label: 'Name', required: true, value: rep.name === PRESETS.find(p => p.id === rep.id)?.name ? rep.name + ' (copy)' : rep.name }, { name: 'shared', label: 'Share with others who can run reports?', type: 'select', options: opts([['0', 'Only me'], ['1', 'Shared']]) }]); if (!v) return; const s = { ...JSON.parse(JSON.stringify(rep)), id: uid(), name: v.name, owner: me().id, shared: v.shared === '1' }; S.savedReports.push(s); rep = s; audit('report.saved', 'report', s.name, [], ''); }),
  'export-audit': () => { download('audit-trail.csv', toCSV([['Seq', 'When', 'Who', 'Role', 'Action', 'Entity', 'Id', 'Changes', 'Reason', 'Source', 'Where', 'Hash'], ...S.audit.map(e => [e.seq, e.at, e.user, e.role, e.action, e.entity, e.entityId, e.changes.map(c => `${c.field}: ${c.from} -> ${c.to}`).join('; '), e.reason, e.source, e.where, e.hash])])); audit('export', 'audit', 'audit-trail', [], `${S.audit.length} entries`); save(); },
  'verify-chain': () => { const r = verifyAuditChain(); toast(r.ok ? `Chain intact: ${r.count} entries verified` : `BROKEN at entry ${r.brokenAt}`, r.ok ? 'ok' : 'bad'); },
  backup: () => { download(`dot-assets-backup-${ymd(new Date())}.json`, exportBackup(), 'application/json'); audit('system.backup', 'system', 'backup', [], 'Backup downloaded'); save(); },
  reset: guard(async () => { const v = await ask('Reset all data?', [{ name: 'c', label: 'This replaces every record with the sample organisation. Type RESET.', required: true }], 'Reset'); if (!v) return; if (v.c !== 'RESET') throw new Error('Type RESET to confirm.'); deviceQueue = []; saveQueue(); seed(); toast('Sample data restored', 'ok'); go('#/dashboard'); }),
};
ACT['set-role'] = guard(el => { const u = S.users.find(x => x.id === el.dataset.id); if (u.id === me().id && el.value !== 'admin') throw new Error('You cannot remove your own administrator role.'); const from = u.role; u.role = el.value; audit('user.role.changed', 'user', u.name, [{ field: 'role', from: ROLES[from].name, to: ROLES[u.role].name }], 'Administration'); });

/* ---------- forms ---------- */
const FORMS = {
  asset: guard(async (fd, form) => {
    const id = form.dataset.id, a = id ? assetById(id) : null;
    const v = Object.fromEntries([...fd.entries()].filter(([k]) => !k.startsWith('custom.') && k !== '_reason'));
    const custom = Object.fromEntries([...fd.entries()].filter(([k]) => k.startsWith('custom.')).map(([k, x]) => [k.slice(7), x]));
    const reason = fd.get('_reason');
    const cat = S.config.categories.find(c => c.name === v.category);
    if (!v.glAccount && cat) v.glAccount = cat.gl;
    if (!v.usefulLife && cat) v.usefulLife = cat.life;
    v.acqCost = Number(v.acqCost); v.usefulLife = Number(v.usefulLife) || 5;
    const clash = k => v[k] && S.assets.find(x => x.id !== id && norm(x[k]) === norm(v[k]));
    for (const k of ['assetNo', 'barcode', 'rfid']) if (clash(k)) throw new Error(`${k} ${v[k]} is already used by ${clash(k).assetNo}.`);
    if (clash('serial')) toast(`Warning: serial ${v.serial} also on ${clash('serial').assetNo}`, 'bad');
    if (!a) {
      const asset = makeAsset({ ...v, custom, pending: true });
      S.assets.push(asset);
      audit('asset.created', 'asset', asset.id, Object.entries(v).filter(([, x]) => x !== '' && x != null).map(([field, to]) => ({ field, from: '', to })), reason);
      requestApproval('create', asset.id, { assetNo: asset.assetNo }, reason);
      go('#/assets/' + asset.id); toast('Asset registered and sent for approval', 'ok'); return;
    }
    const fin = ['acqCost', 'acqDate', 'usefulLife'];
    const finChanges = Object.fromEntries(fin.filter(k => String(a[k]) !== String(v[k])).map(k => [k, v[k]]));
    const plain = Object.keys(v).filter(k => !fin.includes(k) && k !== 'status');
    const ch = diff(a, v, plain);
    const cch = Object.keys(custom).filter(k => (a.custom?.[k] || '') !== custom[k]).map(k => ({ field: 'custom.' + k, from: a.custom?.[k] || '', to: custom[k] }));
    if (ch.find(c => c.field === 'location')) a.prevLocation = a.location;
    if (ch.find(c => c.field === 'custodian')) a.prevCustodian = a.custodian;
    plain.forEach(k => { a[k] = v[k]; }); a.custom = { ...a.custom, ...custom };
    if (ch.length || cch.length) audit('asset.updated', 'asset', a.id, [...ch, ...cch], reason);
    if (Object.keys(finChanges).length) { const ap = requestApproval('value', a.id, finChanges, reason); toast(`Financial changes sent for approval (${ap.ref})`, 'ok'); }
    else toast(ch.length + cch.length ? 'Saved' : 'No changes', 'ok');
    go('#/assets/' + a.id);
  }),
  project: guard(fd => {
    const team = fd.getAll('team'); if (!team.length) throw new Error('Assign at least one verification officer.');
    if (fd.get('end') < fd.get('start')) throw new Error('End date is before start date.');
    const p = { id: uid(), ref: nextRef('VP'), name: fd.get('name'), start: fd.get('start'), end: fd.get('end'), depts: fd.getAll('depts'), locations: fd.getAll('locations'), categories: fd.getAll('categories'), team,
      rules: { requirePhotoForDamage: !!fd.get('requirePhotoForDamage'), requireCustodian: !!fd.get('requireCustodian') }, status: 'ACTIVE', createdBy: me().id, createdAt: nowISO() };
    S.projects.push(p);
    audit('project.created', 'project', p.id, [{ field: 'name', from: '', to: p.name }], `${projectScope(p).length} assets in scope`);
    team.forEach(t => notify(t, `You are assigned to ${p.name}`, '#/verification/' + p.id));
    go('#/verification/' + p.id);
  }),
  scan: fd => handleScan(fd.get('code'), 'barcode'),
  verify: guard(fd => {
    const p = S.projects.find(x => x.id === ROUTE.split('/')[2]), cur = scan.current;
    const cond = fd.get('condition');
    if (p.rules.requirePhotoForDamage && BAD_CONDITIONS.includes(cond) && !scan.photos.length) throw new Error(`A photo is required for condition "${cond}".`);
    enqueueVerification({ projectId: p.id, assetId: cur.assetId, code: cur.code, method: cur.method, location: scan.location, condition: cond, custodian: fd.get('custodian').trim(), notes: fd.get('notes'), photos: scan.photos, scannedAt: nowISO() });
    const r = syncQueue();
    const last = r.results?.[r.results.length - 1];
    scan.lastResult = last ? { kind: last.status === 'VERIFIED' ? 'ok' : last.status === 'DISCREPANCY' ? 'warn' : 'bad', text: `${esc(assetById(cur.assetId).assetNo)}: <b>${last.status}</b>${last.discrepancies.length ? ' — exceptions raised for ' + esc(last.discrepancies.join(', ')) : ''}. Ready for next scan.` }
      : { kind: 'warn', text: `${esc(assetById(cur.assetId).assetNo)} saved on this device (${r.reason}). It will sync when you reconnect.` };
    scan.current = null; scan.photos = [];
  }),
  'verify-unknown': guard(fd => {
    const p = S.projects.find(x => x.id === ROUTE.split('/')[2]), cur = scan.current;
    enqueueVerification({ projectId: p.id, assetId: null, code: cur.code, method: cur.method, location: scan.location, condition: fd.get('condition'), custodian: fd.get('custodian'), unknownDesc: fd.get('desc'), photos: scan.photos, scannedAt: nowISO() });
    const r = syncQueue();
    scan.lastResult = { kind: 'warn', text: r.reason ? `Unknown tag saved on device (${r.reason}).` : `Unknown tag <span class="mono">${esc(cur.code)}</span> recorded; exception raised for the asset manager.` };
    scan.current = null; scan.photos = [];
  }),
  'import-upload': async (fd) => {
    try {
      const file = fd.get('file'); if (!file?.size) throw new Error('Choose a file.');
      if (file.size > 10e6) throw new Error('File is larger than 10 MB.');
      let rows;
      if (/\.xlsx?$/i.test(file.name)) { if (!window.XLSX) throw new Error('Excel support not loaded; save as CSV.'); const wb = XLSX.read(await file.arrayBuffer(), { type: 'array', cellFormula: false, cellDates: true }); rows = XLSX.utils.sheet_to_json(wb.Sheets[wb.SheetNames[0]], { header: 1, raw: false, defval: '' }); }
      else rows = parseCSV(await file.text());
      loadImportRows(rows, file.name, fd.get('name'), fd.get('kind'));
    } catch (e) { toast(e.message, 'bad'); }
  },
  'import-map': fd => {
    imp.mapping = Object.fromEntries(FIN_FIELDS.map(fl => [fl.key, fd.get(fl.key) === '' ? null : +fd.get(fl.key)]).filter(([, v]) => v != null));
    if (!['assetNo', 'serial', 'barcode'].some(k => k in imp.mapping)) { toast('Map at least one identifier column (asset number, barcode or serial).', 'bad'); return; }
    imp.validated = validateImport(imp.headers, imp.data, imp.mapping); imp.stage = 'validate'; render();
  },
  move: guard(fd => {
    const a = S.assets.find(x => norm(x.assetNo) === norm(fd.get('asset')));
    if (!a || !inScope(a)) throw new Error('Asset not found in your scope.');
    if (!isActive(a) || a.pending) throw new Error(`${a.assetNo} is ${a.status} and cannot be moved.`);
    if (S.movements.find(m => m.assetId === a.id && ['REQUESTED', 'APPROVED'].includes(m.status))) throw new Error(`${a.assetNo} already has a movement in progress.`);
    if (fd.get('toLocation') === a.location && norm(fd.get('toCustodian')) === norm(a.custodian)) throw new Error('New location and custodian are the same as current.');
    const m = { id: uid(), ref: nextRef('MOV'), assetId: a.id, fromLocation: a.location, toLocation: fd.get('toLocation'), fromCustodian: a.custodian, toCustodian: fd.get('toCustodian'), toDept: fd.get('toDept'), reason: fd.get('reason'), docRef: fd.get('docRef'), status: 'REQUESTED', requestedBy: me().id, requestedAt: nowISO() };
    S.movements.push(m);
    audit('movement.requested', 'movement', m.ref, [{ field: 'location', from: locName(m.fromLocation), to: locName(m.toLocation) }, { field: 'custodian', from: m.fromCustodian, to: m.toCustodian }], m.reason);
    notify('role:dept_mgr', `${m.ref}: move ${a.assetNo} needs approval`, '#/movements'); notify('role:asset_mgr', `${m.ref}: move ${a.assetNo} needs approval`, '#/movements');
    toast(`${m.ref} submitted for approval`, 'ok');
  }),
  ticket: guard(fd => {
    const a = fd.get('asset') ? S.assets.find(x => norm(x.assetNo) === norm(fd.get('asset'))) : null;
    if (fd.get('asset') && !a) throw new Error('Related asset not found.');
    const t = { id: uid(), ref: nextRef(fd.get('type') === 'Problem' ? 'PRB' : 'INC'), type: fd.get('type'), title: fd.get('title'), description: fd.get('description'), priority: fd.get('priority'), service: fd.get('service'), category: fd.get('category'), severity: fd.get('severity'),
      assetId: a?.id || null, status: 'OPEN', requester: me().id, dept: me().dept, assignee: null, line: 1, createdAt: nowISO(), history: [], linked: [] };
    t.history.push({ at: t.createdAt, by: me().id, text: 'Logged' });
    S.tickets.push(t);
    audit('ticket.created', 'ticket', t.ref, [{ field: 'priority', from: '', to: t.priority }], t.title);
    notify('role:servicedesk', `New ${t.priority} ${t.type.toLowerCase()}: ${t.ref} ${t.title}`, '#/incidents/' + t.id);
    if (t.service === 'executive') notify('role:engineer', `Executive call ${t.ref}`, '#/incidents/' + t.id);
    go('#/incidents/' + t.id);
  }),
  tcomment: guard((fd, form) => { const t = S.tickets.find(x => x.id === form.dataset.id); ticketEvent(t, 'Note: ' + fd.get('text'), { action: 'note' }); }),
  problem: guard((fd, form) => {
    const t = S.tickets.find(x => x.id === form.dataset.id);
    const v = { linked: fd.get('linked').split(/[,\s]+/).filter(Boolean), impact: fd.get('impact'), workaround: fd.get('workaround'), rootCause: fd.get('rootCause'), permanentFix: fd.get('permanentFix'), preventative: fd.get('preventative'), knownError: !!fd.get('knownError') };
    const bad = v.linked.filter(r => !S.tickets.find(x => x.ref === r)); if (bad.length) throw new Error('Unknown ticket refs: ' + bad.join(', '));
    const ch = diff({ ...t, linked: (t.linked || []).join(',') }, { ...v, linked: v.linked.join(',') }, Object.keys(v));
    Object.assign(t, v); ticketEvent(t, 'Problem record updated', { action: 'problem', changes: ch }); toast('Problem record saved', 'ok');
  }),
  'review-minutes': guard((fd, form) => { const r = S.reviews.find(x => x.id === form.dataset.id); const from = r.minutes; r.minutes = fd.get('minutes'); audit('sla.review.minutes', 'review', r.quarter, [{ field: 'minutes', from: from.slice(0, 40), to: r.minutes.slice(0, 40) }], ''); toast('Minutes saved', 'ok'); }),
  'review-action': guard((fd, form) => { const r = S.reviews.find(x => x.id === form.dataset.id); r.actions.push({ text: fd.get('text'), owner: fd.get('owner'), due: fd.get('due'), done: false }); audit('sla.review.action', 'review', r.quarter, [], fd.get('text')); notify(fd.get('owner'), `SLA review action: ${fd.get('text')}`, '#/sla/review/' + r.id); }),
  rfc: guard(fd => { const c = { id: uid(), ref: nextRef('RFC'), ...Object.fromEntries(fd), requester: me().id, stage: 'DEVELOPMENT', tests: [], history: [], createdAt: nowISO() }; S.changes.push(c); audit('change.created', 'change', c.ref, [], c.title); go('#/changes/' + c.id); }),
  'rfc-case': guard((fd, form) => { const c = S.changes.find(x => x.id === form.dataset.id); c.tests.push({ id: uid(), case: fd.get('case'), expected: fd.get('expected'), actual: '', pass: null, tester: '', at: '' }); audit('change.testcase', 'change', c.ref, [], fd.get('case')); }),
  'rfc-pir': guard((fd, form) => { const c = S.changes.find(x => x.id === form.dataset.id); const ch = diff(c, Object.fromEntries(fd), ['deployResult', 'pir']); Object.assign(c, Object.fromEntries(fd)); audit('change.pir', 'change', c.ref, ch, ''); }),
  timesheet: guard(fd => {
    const [sh, sm] = fd.get('start').split(':').map(Number), [eh, em] = fd.get('end').split(':').map(Number);
    const hours = ((eh * 60 + em) - (sh * 60 + sm)) / 60; if (hours <= 0) throw new Error('End time must be after start time.');
    if (fd.get('ticketRef') && ![...S.tickets, ...S.changes].find(x => x.ref === fd.get('ticketRef'))) throw new Error('Unknown ticket/RFC reference.');
    const overlap = S.timesheets.find(t => t.consultant === me().id && t.date === fd.get('date') && t.start && (() => { const [a, b] = t.start.split(':').map(Number); const s0 = a * 60 + b, e0 = s0 + t.hours * 60; return sh * 60 + sm < e0 && eh * 60 + em > s0; })());
    if (overlap) throw new Error(`Overlaps ${overlap.ref}.`);
    const t = { id: uid(), ref: nextRef('TS'), consultant: me().id, date: fd.get('date'), start: fd.get('start'), end: fd.get('end'), hours, activity: fd.get('activity'), ticketRef: fd.get('ticketRef'), description: fd.get('description'), status: 'SUBMITTED', submittedAt: nowISO() };
    S.timesheets.push(t); audit('timesheet.submitted', 'timesheet', t.ref, [{ field: 'hours', from: 0, to: hours }], t.description);
    notify('role:admin', `${t.ref}: ${hours}h from ${me().name} awaiting approval`, '#/timesheets');
    const u = utilisation(); if (u.monthUsed > S.config.contract.monthlyHours) notify('role:admin', `Support hours over allocation: ${u.monthUsed.toFixed(1)}h of ${S.config.contract.monthlyHours}h`, '#/timesheets');
  }),
  report: fd => {
    const cols = fd.getAll('cols'); if (!cols.length) { toast('Pick at least one column.', 'bad'); return; }
    rep = { id: 'custom', name: 'Custom report', ds: fd.get('ds'), cols, group: fd.get('group') || null, sort: fd.get('sort') || null, dir: 1,
      filters: [0, 1].map(i => [fd.get('fk' + i), fd.get('fo' + i), fd.get('fv' + i)]).filter(x => x[0] && x[2] !== '') };
    if (rep.group && !cols.includes(rep.group)) rep.cols.unshift(rep.group);
    go('#/reports', true);
  },
  'audit-filter': fd => { go('#/audit-log' + (fd.get('q') ? '?q=' + encodeURIComponent(fd.get('q')) : '')); },
  user: guard(fd => { const u = { id: 'u' + uid(), name: fd.get('name'), role: fd.get('role'), dept: fd.get('dept'), ccs: fd.get('ccs') ? [fd.get('ccs')] : [] }; S.users.push(u); audit('user.created', 'user', u.name, [{ field: 'role', from: '', to: ROLES[u.role].name }], 'Administration'); }),
  org: guard((fd, form) => { const kind = form.dataset.kind; const code = fd.get('code').trim(); if (S[kind].find(x => norm(x.code) === norm(code))) throw new Error(`Code ${code} already exists.`); const o = { id: kind.slice(0, 2) + uid(), code, name: fd.get('name').trim(), ...(fd.get('dept') ? { dept: fd.get('dept') } : {}) }; S[kind].push(o); audit('config.' + kind + '.added', kind, code, [{ field: 'name', from: '', to: o.name }], 'Administration'); }),
  sla: guard(fd => {
    const before = JSON.stringify(S.config.sla);
    ['standard', 'executive'].forEach(k => { const r = S.config.sla[k]; r.achievement = +fd.get(k + '.achievement'); r.allDay = fd.get(k + '.allDay') === '1'; r.open = fd.get(k + '.open'); r.close = fd.get(k + '.close');
      ['P1', 'P2', 'P3', 'P4'].forEach(p => { const resp = +fd.get(`${k}.${p}.resp`), res = +fd.get(`${k}.${p}.res`); if (res < resp) throw new Error(`${k} ${p}: resolution target is shorter than response.`); r.targets[p] = { resp, res }; }); });
    const hol = fd.get('holidays').split(/\s+/).filter(Boolean); const badH = hol.find(h => !/^\d{4}-\d{2}-\d{2}$/.test(h)); if (badH) throw new Error('Invalid holiday date: ' + badH);
    S.config.holidays = hol; S.config.slaAmberAt = +fd.get('amber') / 100;
    audit('config.sla.changed', 'config', 'sla', [{ field: 'sla', from: before, to: JSON.stringify(S.config.sla) }], fd.get('_reason')); toast('SLA rules saved; all SLA figures recalculated', 'ok');
  }),
  match: guard(fd => {
    const m = S.config.match, before = JSON.stringify(m);
    m.primary.forEach(p => { p.on = !!fd.get('p.' + p.key); }); m.secondaryOn = !!fd.get('secondaryOn');
    Object.keys(m.weights).forEach(k => { m.weights[k] = +fd.get('w.' + k); });
    m.possibleAt = +fd.get('possibleAt'); m.valueTolerancePct = +fd.get('valueTolerancePct'); m.descriptionMin = +fd.get('descriptionMin');
    audit('config.matching.changed', 'config', 'matching', [{ field: 'matching', from: before, to: JSON.stringify(m) }], fd.get('_reason')); toast('Matching rules saved; they apply to the next reconciliation run', 'ok');
  }),
  config: guard(fd => {
    const before = JSON.stringify({ c: S.config.categories, k: S.config.conditions, f: S.config.customFields });
    const cats = fd.get('categories').split('\n').map(l => l.split('|').map(s => s.trim())).filter(r => r[0]).map(([name, gl, life]) => ({ name, gl: gl || '', life: +life || 5 }));
    const inUse = [...new Set(S.assets.map(a => a.category))].filter(c => !cats.find(x => x.name === c)); if (inUse.length) throw new Error('Cannot remove categories in use: ' + inUse.join(', '));
    S.config.categories = cats; S.config.conditions = fd.get('conditions').split('\n').map(s => s.trim()).filter(Boolean);
    S.config.customFields = fd.get('customFields').split('\n').map(l => l.split('|').map(s => s.trim())).filter(r => r[0] && r[1]).map(([key, label]) => ({ key: key.replace(/\W/g, ''), label }));
    S.config.contract.monthlyHours = +fd.get('monthlyHours'); S.config.contract.quarterlyMeetingHours = +fd.get('quarterlyMeetingHours'); S.config.contract.renewal = fd.get('renewal');
    S.config.retention.auditYears = Math.max(5, +fd.get('auditYears'));
    audit('config.changed', 'config', 'general', [{ field: 'config', from: before, to: JSON.stringify({ c: S.config.categories, k: S.config.conditions, f: S.config.customFields }) }], fd.get('_reason')); toast('Configuration saved', 'ok');
  }),
  restore: async fd => { try { const text = await fd.get('file').text(); restoreBackup(text); deviceQueue = []; saveQueue(); toast('Backup restored and verified', 'ok'); render(); } catch (e) { toast(e.message, 'bad'); } },
};
FORMS['exc-resolve'] = guard((fd, form) => { const x = S.exceptions.find(e => e.id === form.dataset.id); excAction(x, 'resolve', { resolution: fd.get('resolution'), note: fd.get('note') }); toast(`${x.ref} sent for approval`, 'ok'); });

function loadImportRows(rows, fileName, name, kind) {
  if (rows.length < 2) throw new Error('File has no data rows.');
  Object.assign(imp, { stage: 'map', name, kind, fileName, headers: rows[0].map(String), data: rows.slice(1), mapping: guessMapping(rows[0].map(String)) });
  audit('import.read', 'import', fileName, [], `${rows.length - 1} rows read, not yet committed`); save(); render();
}
function loadImportText(text, fileName, name, kind) { try { loadImportRows(parseCSV(text), fileName, name, kind); } catch (e) { toast(e.message, 'bad'); } }

/* ---------- global search ---------- */
function globalSearch(q) {
  const n = norm(q); if (n.length < 2) return [];
  const out = [];
  visibleAssets().forEach(a => { if ([a.assetNo, a.barcode, a.serial, a.rfid, a.description, a.custodian, locName(a.location), ccName(a.costCentre)].some(v => norm(v).includes(n))) out.push(['asset', `${a.assetNo} · ${a.description} · ${locName(a.location)}`, '#/assets/' + a.id]); });
  visibleTickets().forEach(t => { if (norm(t.ref).includes(n) || norm(t.title).includes(n)) out.push(['ticket', `${t.ref} · ${t.title}`, '#/incidents/' + t.id]); });
  if (can('exc.view')) S.exceptions.forEach(x => { if ((norm(x.ref).includes(n) || norm(x.detail).includes(n)) && (!x.assetId || inScope(assetById(x.assetId)))) out.push(['exception', `${x.ref} · ${EXC_TYPES[x.type]}`, '#/exceptions/' + x.id]); });
  S.projects.forEach(p => { if (norm(p.name).includes(n) || norm(p.ref).includes(n)) out.push(['project', p.name, '#/verification/' + p.id]); });
  S.changes.forEach(c => { if (allowed('change.manage|change.approve|admin') && (norm(c.ref).includes(n) || norm(c.title).includes(n))) out.push(['change', `${c.ref} · ${c.title}`, '#/changes/' + c.id]); });
  return out.slice(0, 14);
}

/* ---------- wiring ---------- */
document.addEventListener('click', e => {
  const link = e.target.closest('a[href^="#/"]');
  if (link && !e.metaKey && !e.ctrlKey) { e.preventDefault(); $('#gresults') && ($('#gresults').hidden = true); $('#drawer') && ($('#drawer').hidden = true); go(link.getAttribute('href')); return; }
  const act = e.target.closest('[data-act]');
  if (act && act.tagName !== 'SELECT' && act.type !== 'checkbox' && ACT[act.dataset.act]) { e.preventDefault(); ACT[act.dataset.act](act); return; }
  const row = e.target.closest('tr[data-href]');
  if (row && !e.target.closest('a,button,select,input')) { go(row.dataset.href); return; }
  if (!e.target.closest('.search')) { const r = $('#gresults'); if (r) r.hidden = true; }
  if (!e.target.closest('.rel')) { const d = $('#drawer'); if (d) d.hidden = true; }
});
document.addEventListener('keydown', e => {
  if (e.key === 'Enter' && e.target.matches('th.sortable')) ACT.sort(e.target);
  if (e.key === '/' && !e.target.matches('input,textarea,select')) { e.preventDefault(); $('#gsearch')?.focus(); }
});
document.addEventListener('change', e => {
  const el = e.target;
  if (el.id === 'whosel') {
    const from = me(); audit('session.logout', 'user', from.name, [], 'Switched user'); S.session.userId = el.value; audit('session.login', 'user', me().name, [], 'Prototype user switch');
    scan.current = null; save(); go('#/dashboard'); render(); return;
  }
  if (el.dataset.act === 'set-role' || el.dataset.act === 'holdsync') { ACT[el.dataset.act](el); return; }
  if (el.matches('[data-nav]')) { go(el.value); return; }
  if (el.matches('[data-scan]')) { scan[el.dataset.scan] = el.value; scan.current = null; render(); return; }
  if (el.matches('[data-rep-ds]')) { rep = { id: 'custom', name: 'Custom report', ds: el.value, cols: Object.keys(DATASETS[el.value].cols).slice(0, 6), filters: [] }; render(); return; }
  if (el.matches('[data-photo]')) {
    Promise.all([...el.files].slice(0, 3).map(resizePhoto)).then(ph => { scan.photos.push(...ph); render(); }).catch(err => toast(err.message, 'bad'));
    return;
  }
  const flt = el.closest('[data-filter="assets"]'); if (flt && el.name) { af[el.name] = el.value; tstate.assets && (tstate.assets.page = 0); render(); }
});
let searchT;
document.addEventListener('input', e => {
  if (e.target.id === 'gsearch') {
    clearTimeout(searchT); searchT = setTimeout(() => {
      const r = globalSearch(e.target.value), box = $('#gresults');
      box.hidden = !e.target.value;
      box.innerHTML = r.map(([k, l, h]) => `<a href="${h}"><span class="k">${k}</span>${esc(l)}</a>`).join('') || '<a aria-disabled="true" class="ghost">No matches in your scope</a>';
    }, 120);
  }
  const flt = e.target.closest('[data-filter="assets"]');
  if (flt && e.target.name === 'q') { clearTimeout(searchT); searchT = setTimeout(() => { af.q = e.target.value; tstate.assets && (tstate.assets.page = 0); const pos = e.target.selectionStart; render(); const i = $('[data-filter="assets"] input[name=q]'); i.focus(); i.setSelectionRange(pos, pos); }, 200); }
});
document.addEventListener('submit', e => {
  const form = e.target.closest('form[data-form]'); if (!form) return;
  e.preventDefault();
  const fn = FORMS[form.dataset.form]; if (fn) fn(new FormData(form), form);
});
const fromHistory = () => { if (/^#\//.test(location.hash) && location.hash !== ROUTE) { ROUTE = location.hash; routeChanged(); } };
window.addEventListener('popstate', fromHistory);
window.addEventListener('hashchange', fromHistory);
window.addEventListener('online', () => { const r = syncQueue(); if (r.synced) toast(`Back online: ${r.synced} queued verifications synced`, 'ok'); render(); });
window.addEventListener('offline', () => { toast('Offline: scans will queue on this device', 'bad'); render(); });
window.addEventListener('storage', e => { if (e.key === STORE_KEY) { load(); render(); } });

load();
runAutomation(); save();
setInterval(() => { const out = runAutomation(); if (out.length) { save(); render(); } }, 60000);
render();
