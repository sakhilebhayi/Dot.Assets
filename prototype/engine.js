/* Dot.Assets engine — state, RBAC, audit chain, SLA calendar, verification sync,
   reconciliation matching. All persistence is localStorage in this prototype;
   every mutation goes through commit()/audit() so nothing changes silently. */
'use strict';

const STORE_KEY = 'dot-assets-v1';
const QUEUE_KEY = 'dot-assets-device-queue';

const LIFECYCLE = ['PLANNED', 'PROCURED', 'RECEIVED', 'REGISTERED', 'TAGGED', 'ASSIGNED', 'IN SERVICE', 'TRANSFERRED', 'UNDER MAINTENANCE', 'RETIRED', 'DISPOSED'];
const TRANSITIONS = {
  PLANNED: ['PROCURED'], PROCURED: ['RECEIVED'], RECEIVED: ['REGISTERED'], REGISTERED: ['TAGGED'],
  TAGGED: ['ASSIGNED'], ASSIGNED: ['IN SERVICE'], 'IN SERVICE': ['TRANSFERRED', 'UNDER MAINTENANCE', 'RETIRED'],
  TRANSFERRED: ['IN SERVICE'], 'UNDER MAINTENANCE': ['IN SERVICE', 'RETIRED'], RETIRED: ['DISPOSED', 'IN SERVICE'], DISPOSED: [],
};
const SENSITIVE_TRANSITIONS = ['RETIRED', 'DISPOSED'];
const BAD_CONDITIONS = ['Poor', 'Damaged', 'Beyond economical repair', 'Obsolete'];

const EXC_TYPES = {
  NOT_IN_FAR: 'Physical asset has no financial record',
  FAR_NOT_IN_REGISTER: 'Financial asset absent from asset register',
  MISSING: 'Asset not physically found',
  DUP_ASSETNO: 'Duplicate asset number',
  DUP_SERIAL: 'Duplicate serial number',
  LOCATION: 'Incorrect location',
  COSTCENTRE: 'Incorrect cost centre',
  CUSTODIAN: 'Incorrect custodian',
  DESCRIPTION: 'Incorrect description',
  CONDITION: 'Damaged / poor-condition asset',
  VALUE: 'Incorrect financial value',
  GL: 'Incorrect GL account',
  UNKNOWN: 'Unregistered asset found (unknown tag)',
  RETIRED_PRESENT: 'Retired/disposed asset still physically present',
  MISSING_ACTIVE: 'Physically missing asset still financially active',
  DISPOSED_ACTIVE: 'Disposed asset still financially active',
  POSSIBLE_MATCH: 'Low-confidence match needs confirmation',
  SYNC_CONFLICT: 'Conflicting verification results',
};
const FINANCE_EXC = ['NOT_IN_FAR', 'FAR_NOT_IN_REGISTER', 'VALUE', 'GL', 'MISSING_ACTIVE', 'DISPOSED_ACTIVE', 'POSSIBLE_MATCH', 'COSTCENTRE'];

/* ---------- Roles & permissions ---------- */
const ROLES = {
  admin:      { name: 'System Administrator', scope: 'all', perms: ['*'] },
  asset_mgr:  { name: 'Asset Manager', scope: 'all', perms: ['asset.view', 'asset.create', 'asset.edit', 'asset.approve', 'verify.run', 'verify.manage', 'recon.run', 'exc.view', 'exc.work', 'exc.approve', 'move.request', 'move.approve', 'report.run', 'ticket.create', 'quality.view'] },
  finance:    { name: 'Finance Manager', scope: 'all', perms: ['asset.view', 'asset.approve', 'recon.run', 'recon.approve', 'exc.view', 'exc.work', 'exc.approve', 'report.run', 'ticket.create', 'quality.view'] },
  auditor:    { name: 'Auditor', scope: 'all', perms: ['asset.view', 'exc.view', 'report.run', 'audit.view', 'ticket.view', 'quality.view', 'sla.view'] },
  verifier:   { name: 'Verification Officer', scope: 'all', perms: ['asset.view', 'verify.run', 'ticket.create'] },
  dept_mgr:   { name: 'Department Manager', scope: 'dept', perms: ['asset.view', 'move.request', 'move.approve', 'report.run', 'ticket.create', 'exc.view'] },
  cc_mgr:     { name: 'Cost Centre Manager', scope: 'cc', perms: ['asset.view', 'asset.approve', 'move.approve', 'report.run', 'ticket.create', 'exc.view'] },
  servicedesk:{ name: 'ICT Service Desk', scope: 'none', perms: ['ticket.create', 'ticket.view', 'ticket.work', 'ticket.l1', 'sla.view'] },
  consultant: { name: 'Service Provider Consultant', scope: 'none', perms: ['ticket.create', 'ticket.view', 'ticket.work', 'ticket.l2', 'ts.submit', 'change.manage', 'sla.view'] },
  engineer:   { name: 'Service Provider Engineer', scope: 'none', perms: ['ticket.create', 'ticket.view', 'ticket.work', 'ticket.l3', 'ts.submit', 'change.manage', 'sla.view', 'health.view'] },
  exec:       { name: 'Executive', scope: 'all', perms: ['asset.view', 'exc.view', 'report.run', 'ticket.view', 'ticket.create', 'change.approve', 'sla.view', 'quality.view', 'health.view'] },
  readonly:   { name: 'Read-only User', scope: 'all', perms: ['asset.view', 'report.run'] },
};

let S = null;          // persisted application state
let deviceQueue = [];  // offline verification queue (separate key: it belongs to the device, not the server)

/* ---------- utils ---------- */
const uid = () => Math.random().toString(36).slice(2, 10) + Date.now().toString(36).slice(-4);
const nowISO = () => new Date().toISOString();
function cyrb53(str, seed = 0) {
  let h1 = 0xdeadbeef ^ seed, h2 = 0x41c6ce57 ^ seed;
  for (let i = 0; i < str.length; i++) {
    const ch = str.charCodeAt(i);
    h1 = Math.imul(h1 ^ ch, 2654435761); h2 = Math.imul(h2 ^ ch, 1597334677);
  }
  h1 = Math.imul(h1 ^ (h1 >>> 16), 2246822507) ^ Math.imul(h2 ^ (h2 >>> 13), 3266489909);
  h2 = Math.imul(h2 ^ (h2 >>> 16), 2246822507) ^ Math.imul(h1 ^ (h1 >>> 13), 3266489909);
  return (4294967296 * (2097151 & h2) + (h1 >>> 0)).toString(16).padStart(14, '0');
}
function mulberry32(a) { return () => { a |= 0; a = a + 0x6D2B79F5 | 0; let t = Math.imul(a ^ a >>> 15, 1 | a); t = t + Math.imul(t ^ t >>> 7, 61 | t) ^ t; return ((t ^ t >>> 14) >>> 0) / 4294967296; }; }
const norm = s => String(s ?? '').trim().toLowerCase();
const tokens = s => new Set(norm(s).split(/[^a-z0-9]+/).filter(w => w.length > 1));
function similarity(a, b) {
  const A = tokens(a), B = tokens(b); if (!A.size || !B.size) return 0;
  let i = 0; A.forEach(t => { if (B.has(t)) i++; });
  return i / (A.size + B.size - i);
}
function fyBounds(d = new Date()) {
  const y = d.getMonth() >= 3 ? d.getFullYear() : d.getFullYear() - 1;
  return { start: new Date(y, 3, 1), end: new Date(y + 1, 2, 31, 23, 59, 59), label: `FY${y}/${String(y + 1).slice(2)}` };
}

/* ---------- persistence ---------- */
let storageOK = true; // false when the browser blocks or fills storage: the app keeps working in memory
function save() {
  try { localStorage.setItem(STORE_KEY, JSON.stringify(S)); storageOK = true; }
  catch (e) { storageOK = false; }
}
function saveQueue() { try { localStorage.setItem(QUEUE_KEY, JSON.stringify(deviceQueue)); } catch (e) { /* queue stays in memory */ } }
function load() {
  try {
    const raw = localStorage.getItem(STORE_KEY);
    S = raw ? JSON.parse(raw) : null;
    deviceQueue = JSON.parse(localStorage.getItem(QUEUE_KEY) || '[]');
  } catch (e) { S = null; deviceQueue = []; storageOK = false; }
  if (!S) { seed(); save(); }
}
function nextRef(prefix) {
  S.seq[prefix] = (S.seq[prefix] || 0) + 1;
  return `${prefix}-${String(S.seq[prefix]).padStart(6, '0')}`;
}

/* ---------- session & access ---------- */
function me() { return S.users.find(u => u.id === S.session.userId) || S.users[0]; }
function can(perm, user = me()) {
  const r = ROLES[user.role]; if (!r) return false;
  return r.perms.includes('*') || r.perms.includes(perm) || (perm === 'ticket.view' && r.perms.includes('ticket.work'));
}
function inScope(asset, user = me()) {
  const r = ROLES[user.role];
  if (r.scope === 'all') return true;
  if (r.scope === 'dept') return asset.dept === user.dept;
  if (r.scope === 'cc') return (user.ccs || []).includes(asset.costCentre);
  return false;
}
function visibleAssets() { return can('asset.view') ? S.assets.filter(a => inScope(a)) : []; }
function assetById(id) { return S.assets.find(a => a.id === id); }
function lookup(list, id) { return (S[list] || []).find(x => x.id === id); }
const deptName = id => lookup('departments', id)?.name || '—';
const locName = id => lookup('locations', id)?.name || '—';
const ccName = id => { const c = lookup('costCentres', id); return c ? `${c.code} ${c.name}` : '—'; };
const userName = id => lookup('users', id)?.name || id || '—';

/* ---------- audit chain ---------- */
function audit(action, entity, entityId, changes = [], reason = '', source = 'UI') {
  const u = me();
  const prev = S.audit.length ? S.audit[S.audit.length - 1].hash : 'GENESIS';
  const e = {
    seq: S.audit.length + 1, at: nowISO(), userId: u.id, user: u.name, role: ROLES[u.role].name,
    action, entity, entityId, changes, reason, source,
    where: S.session.device || 'browser',
  };
  e.hash = cyrb53(prev + JSON.stringify(e));
  S.audit.push(e);
  return e;
}
function verifyAuditChain() {
  let prev = 'GENESIS';
  for (const e of S.audit) {
    const { hash, ...rest } = e;
    if (cyrb53(prev + JSON.stringify(rest)) !== hash) return { ok: false, brokenAt: e.seq };
    prev = hash;
  }
  return { ok: true, count: S.audit.length };
}
function diff(before, after, fields) {
  return fields.filter(f => String(before[f] ?? '') !== String(after[f] ?? '')).map(f => ({ field: f, from: before[f] ?? '', to: after[f] ?? '' }));
}

/* ---------- notifications ---------- */
function notify(target, text, link = '') {
  // target: userId or 'role:<role>'
  S.notifications.unshift({ id: uid(), target, text, link, at: nowISO(), read: [] });
  if (S.notifications.length > 300) S.notifications.length = 300;
}
function myNotifications() {
  const u = me();
  return S.notifications.filter(n => n.target === u.id || n.target === 'role:' + u.role || n.target === 'all');
}

/* ---------- approvals (asset create, lifecycle, value change, disposal) ---------- */
function requestApproval(kind, assetId, payload, reason) {
  const ap = { id: uid(), ref: nextRef('APR'), kind, assetId, payload, reason, status: 'PENDING', requestedBy: me().id, at: nowISO() };
  S.approvals.push(ap);
  audit('approval.requested', 'asset', assetId, [{ field: kind, from: '', to: JSON.stringify(payload) }], reason);
  notify('role:asset_mgr', `${ap.ref}: ${kind} requested for ${assetById(assetId)?.assetNo}`, '#/approvals');
  notify('role:finance', `${ap.ref}: ${kind} requested for ${assetById(assetId)?.assetNo}`, '#/approvals');
  return ap;
}
function canDecide(requestedBy) { return requestedBy !== me().id; } // segregation of duties
function decideApproval(id, approve, note) {
  const ap = S.approvals.find(a => a.id === id);
  if (!ap || ap.status !== 'PENDING') throw new Error('Approval is no longer pending.');
  if (!can('asset.approve')) throw new Error('You do not have approval rights.');
  if (!canDecide(ap.requestedBy)) throw new Error('Segregation of duties: you cannot approve your own request.');
  const a = assetById(ap.assetId);
  if (!inScope(a)) throw new Error('Asset is outside your authorised scope.');
  ap.status = approve ? 'APPROVED' : 'REJECTED'; ap.decidedBy = me().id; ap.decidedAt = nowISO(); ap.note = note;
  if (approve) {
    if (ap.kind === 'create') {
      a.pending = false;
      audit('asset.create.approved', 'asset', a.id, [{ field: 'pending', from: true, to: false }], note);
    } else if (ap.kind === 'lifecycle') {
      applyLifecycle(a, ap.payload.to, ap.reason, true);
    } else if (ap.kind === 'value') {
      const ch = diff(a, ap.payload, Object.keys(ap.payload));
      Object.assign(a, ap.payload);
      audit('asset.value.changed', 'asset', a.id, ch, ap.reason);
    }
  } else {
    audit('approval.rejected', 'asset', a.id, [{ field: ap.kind, from: JSON.stringify(ap.payload), to: 'rejected' }], note);
    if (ap.kind === 'create') a.rejected = true;
  }
  notify(ap.requestedBy, `${ap.ref} ${ap.status.toLowerCase()} by ${me().name}`, '#/assets/' + a.id);
}
function applyLifecycle(a, to, reason, approved = false) {
  const from = a.status;
  a.status = to;
  a.lifecycle = a.lifecycle || [];
  a.lifecycle.push({ from, to, at: nowISO(), by: me().id, reason, approved });
  audit('asset.lifecycle', 'asset', a.id, [{ field: 'status', from, to }], reason);
}
function requestTransition(a, to, reason) {
  if (!(TRANSITIONS[a.status] || []).includes(to)) throw new Error(`${a.status} → ${to} is not an allowed transition.`);
  if (SENSITIVE_TRANSITIONS.includes(to)) return requestApproval('lifecycle', a.id, { to }, reason);
  applyLifecycle(a, to, reason);
  return null;
}

/* ---------- exceptions ---------- */
function defaultAssignee(type) {
  const role = FINANCE_EXC.includes(type) ? 'finance' : 'asset_mgr';
  return S.users.find(u => u.role === role)?.id;
}
function raiseException({ type, assetId = null, detail, proposed = null, source, key = '', runId = null, projectId = null }) {
  const dupe = S.exceptions.find(x => x.type === type && x.assetId === assetId && x.key === key && x.status !== 'CLOSED');
  if (dupe) return dupe;
  const x = {
    id: uid(), ref: nextRef('EX'), type, assetId, detail, proposed, source, key, runId, projectId,
    status: 'OPEN', assignee: defaultAssignee(type), createdAt: nowISO(), createdBy: me().id, history: [],
  };
  x.history.push({ at: x.createdAt, by: me().id, text: `Raised by ${source}` });
  S.exceptions.push(x);
  audit('exception.raised', 'exception', x.ref, [{ field: 'type', from: '', to: type }], detail, source);
  notify(x.assignee, `${x.ref}: ${EXC_TYPES[type]}`, '#/exceptions/' + x.id);
  return x;
}
function excAction(x, action, payload = {}) {
  const u = me();
  const log = text => x.history.push({ at: nowISO(), by: u.id, text });
  const from = x.status;
  if (action === 'assign') {
    if (!can('exc.work')) throw new Error('No permission to assign exceptions.');
    const prev = x.assignee; x.assignee = payload.userId; log(`Assigned to ${userName(payload.userId)}`);
    audit('exception.assigned', 'exception', x.ref, [{ field: 'assignee', from: userName(prev), to: userName(payload.userId) }], payload.note || '');
    notify(payload.userId, `${x.ref} assigned to you`, '#/exceptions/' + x.id);
    return;
  }
  if (action === 'investigate') {
    if (!can('exc.work')) throw new Error('No permission.');
    x.status = 'INVESTIGATING'; log('Investigation started' + (payload.note ? `: ${payload.note}` : ''));
  } else if (action === 'resolve') {
    if (!can('exc.work')) throw new Error('No permission.');
    if (!payload.note) throw new Error('A resolution note is required.');
    x.status = 'PENDING APPROVAL'; x.resolution = { type: payload.resolution, note: payload.note, by: u.id, at: nowISO() };
    log(`Resolution proposed (${payload.resolution}): ${payload.note}`);
    notify('role:' + (FINANCE_EXC.includes(x.type) ? 'finance' : 'asset_mgr'), `${x.ref} awaits approval`, '#/exceptions/' + x.id);
  } else if (action === 'approve') {
    if (!can('exc.approve')) throw new Error('No permission to approve exceptions.');
    if (x.resolution?.by === u.id) throw new Error('Segregation of duties: the person who proposed the resolution cannot approve it.');
    applyExceptionResolution(x);
    x.status = 'CLOSED'; x.closedAt = nowISO(); x.approvedBy = u.id; log('Resolution approved and applied');
  } else if (action === 'reject') {
    if (!can('exc.approve')) throw new Error('No permission.');
    x.status = 'INVESTIGATING'; log('Resolution rejected: ' + (payload.note || 'no reason given'));
  } else throw new Error('Unknown action');
  audit('exception.' + action, 'exception', x.ref, [{ field: 'status', from, to: x.status }], payload.note || '');
}
function applyExceptionResolution(x) {
  const r = x.resolution; if (!r) return;
  const a = x.assetId ? assetById(x.assetId) : null;
  if (r.type === 'update_register' && a && x.proposed) {
    const { field, value } = x.proposed;
    const from = a[field];
    if (field === 'location') { a.prevLocation = a.location; }
    if (field === 'custodian') { a.prevCustodian = a.custodian; }
    if (field === 'condition') { (a.conditionHistory ||= []).push({ from, to: value, at: nowISO(), source: x.ref }); }
    a[field] = value;
    audit('asset.updated', 'asset', a.id, [{ field, from, to: value }], `Exception ${x.ref} approved`, 'Exception');
  } else if (r.type === 'link_match' && a && x.proposed) {
    a.finRef = x.proposed.value;
    audit('asset.updated', 'asset', a.id, [{ field: 'finRef', from: '', to: x.proposed.value }], `Match confirmed via ${x.ref}`, 'Exception');
  } else if (r.type === 'write_off' && a) {
    applyLifecycle(a, 'DISPOSED', `Write-off approved via ${x.ref}`, true);
  } else if (r.type === 'register_new' && x.proposed?.draft) {
    const d = x.proposed.draft;
    const asset = makeAsset({ ...d, pending: false });
    S.assets.push(asset);
    audit('asset.created', 'asset', asset.id, [{ field: 'assetNo', from: '', to: asset.assetNo }], `Registered from ${x.ref}`, 'Exception');
  }
}

/* ---------- assets ---------- */
function makeAsset(d) {
  return {
    id: uid(), assetNo: d.assetNo, barcode: d.barcode || '', rfid: d.rfid || '', serial: d.serial || '',
    description: d.description || '', category: d.category || '', manufacturer: d.manufacturer || '', model: d.model || '',
    acqDate: d.acqDate || '', acqCost: Number(d.acqCost) || 0, usefulLife: Number(d.usefulLife) || 5,
    glAccount: d.glAccount || '', finRef: d.finRef || '', dept: d.dept || '', costCentre: d.costCentre || '',
    location: d.location || '', subLocation: d.subLocation || '', custodian: d.custodian || '',
    status: d.status || 'REGISTERED', condition: d.condition || 'New', ownership: d.ownership || 'Owned',
    supplier: d.supplier || '', po: d.po || '', invoice: d.invoice || '', warrantyEnd: d.warrantyEnd || '',
    verifStatus: 'NOT VERIFIED', lastVerified: '', notes: d.notes || '', custom: d.custom || {},
    pending: d.pending ?? true, createdAt: nowISO(), lifecycle: [], conditionHistory: [],
  };
}
function bookValue(a, at = new Date()) {
  if (!a.acqDate || !a.acqCost) return 0;
  const years = (at - new Date(a.acqDate)) / (365.25 * 864e5);
  return Math.max(0, Math.round(a.acqCost * (1 - Math.min(1, years / (a.usefulLife || 5)))));
}
const isActive = a => !['DISPOSED', 'PLANNED', 'PROCURED'].includes(a.status) && !a.rejected;

/* ---------- SLA calendar ---------- */
function calendarFor(service) {
  const r = S.config.sla[service];
  const [oh, om] = r.open.split(':').map(Number), [ch, cm] = r.close.split(':').map(Number);
  return { allDay: r.allDay, open: oh * 60 + om, close: ch * 60 + cm, days: r.days, holidays: new Set(S.config.holidays) };
}
const ymd = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
function isWorkday(d, cal) { return cal.days.includes(d.getDay()) && !cal.holidays.has(ymd(d)); }
function atMinute(d, m) { const x = new Date(d); x.setHours(0, 0, 0, 0); x.setMinutes(m); return x; }
function addBusinessMinutes(start, mins, cal) {
  if (cal.allDay) return new Date(+new Date(start) + mins * 6e4);
  let t = new Date(start), left = mins, guard = 0;
  while (left > 0 && guard++ < 2000) {
    const min = t.getHours() * 60 + t.getMinutes();
    if (!isWorkday(t, cal) || min >= cal.close) { t = atMinute(new Date(+t + 864e5), cal.open); continue; }
    if (min < cal.open) t = atMinute(t, cal.open);
    const avail = cal.close - (t.getHours() * 60 + t.getMinutes());
    if (left <= avail) return new Date(+t + left * 6e4);
    left -= avail; t = atMinute(new Date(+t + 864e5), cal.open);
  }
  return t;
}
function businessMinutesBetween(a, b, cal) {
  a = new Date(a); b = new Date(b); if (b <= a) return 0;
  if (cal.allDay) return (b - a) / 6e4;
  let total = 0, t = new Date(a), guard = 0;
  while (t < b && guard++ < 2000) {
    if (isWorkday(t, cal)) {
      const s = Math.max(+t, +atMinute(t, cal.open)), e = Math.min(+b, +atMinute(t, cal.close));
      if (e > s) total += (e - s) / 6e4;
    }
    t = atMinute(new Date(+t + 864e5), 0);
  }
  return total;
}
function slaTargets(t) {
  const row = S.config.sla[t.service].targets[t.priority];
  return { respMin: row.resp * 60, resMin: row.res * 60 };
}
function slaState(t, now = new Date()) {
  const cal = calendarFor(t.service), tg = slaTargets(t);
  const respDue = addBusinessMinutes(t.createdAt, tg.respMin, cal);
  const resDue = addBusinessMinutes(t.createdAt, tg.resMin, cal);
  const respUsed = businessMinutesBetween(t.createdAt, t.respondedAt || now, cal);
  const resUsed = businessMinutesBetween(t.createdAt, t.resolvedAt || now, cal);
  const respMet = respUsed <= tg.respMin, resMet = resUsed <= tg.resMin;
  const done = !!t.resolvedAt;
  const frac = resUsed / tg.resMin;
  const rag = done ? (resMet ? 'g' : 'r') : (frac >= 1 || !respMet && !t.respondedAt ? 'r' : frac >= S.config.slaAmberAt ? 'a' : 'g');
  return { respDue, resDue, respUsed, resUsed, respMet, resMet, done, frac, rag, remainingMin: tg.resMin - resUsed, ...tg };
}
function slaCompliance(tickets) {
  const closed = tickets.filter(t => t.resolvedAt);
  const met = closed.filter(t => slaState(t).resMet).length;
  return { closed: closed.length, met, pct: closed.length ? met / closed.length * 100 : null };
}

/* ---------- tickets ---------- */
const TICKET_FLOW = ['OPEN', 'ASSIGNED', 'IN PROGRESS', 'PENDING INFORMATION', 'ESCALATED', 'RESOLVED', 'USER VALIDATION', 'CLOSED'];
const LINE_ROLE = { 1: 'servicedesk', 2: 'consultant', 3: 'engineer' };
function ticketEvent(t, text, change) {
  t.history.push({ at: nowISO(), by: me().id, text });
  audit('ticket.' + (change?.action || 'updated'), 'ticket', t.ref, change?.changes || [], text);
}
function setTicketStatus(t, to, note) {
  const from = t.status;
  if (from === to) return;
  t.status = to;
  if (!t.respondedAt && ['ASSIGNED', 'IN PROGRESS'].includes(to)) t.respondedAt = nowISO();
  if (to === 'RESOLVED') t.resolvedAt = nowISO();
  if (to === 'IN PROGRESS' && from === 'USER VALIDATION') t.resolvedAt = null; // user rejected the fix: clock resumes
  if (to === 'CLOSED') t.closedAt = nowISO();
  ticketEvent(t, `${from} → ${to}${note ? ': ' + note : ''}`, { action: 'status', changes: [{ field: 'status', from, to }] });
  if (t.requester) notify(t.requester, `${t.ref} is now ${to}`, '#/incidents/' + t.id);
}

/* ---------- verification: device queue + sync engine ---------- */
function projectScope(p) {
  return S.assets.filter(a =>
    !a.pending && !a.rejected && !['PLANNED', 'PROCURED', 'DISPOSED'].includes(a.status) &&
    (!p.depts.length || p.depts.includes(a.dept)) &&
    (!p.locations.length || p.locations.includes(a.location)) &&
    (!p.categories.length || p.categories.includes(a.category)));
}
function findByCode(code) {
  const c = norm(code); if (!c) return null;
  return S.assets.find(a => [a.barcode, a.assetNo, a.rfid, a.serial].some(v => v && norm(v) === c));
}
function enqueueVerification(v) {
  v.qid = uid(); v.queuedAt = nowISO(); v.by = me().id;
  deviceQueue.push(v); saveQueue();
}
function syncQueue() {
  if (!navigator.onLine) return { synced: 0, reason: 'offline' };
  if (S.session.holdSync) return { synced: 0, reason: 'held' };
  let n = 0; const results = [];
  while (deviceQueue.length) {
    const v = deviceQueue[0];
    results.push(processVerification(v));
    deviceQueue.shift(); n++;
  }
  saveQueue(); save();
  return { synced: n, results };
}
function processVerification(v) {
  const p = S.projects.find(x => x.id === v.projectId);
  const rec = { id: uid(), projectId: v.projectId, assetId: v.assetId, code: v.code, method: v.method, location: v.location,
    condition: v.condition, custodian: v.custodian, notes: v.notes, photos: v.photos || [], by: v.by,
    scannedAt: v.scannedAt, syncedAt: nowISO(), discrepancies: [], status: 'VERIFIED' };
  const asOf = { source: `Verification ${p?.name || ''}`.trim(), projectId: v.projectId };
  if (!p || p.status !== 'ACTIVE') { rec.status = 'REJECTED'; rec.discrepancies.push('Project not active at sync time'); S.verifications.push(rec); return rec; }

  if (!v.assetId) {
    rec.status = 'UNKNOWN';
    raiseException({ type: 'UNKNOWN', detail: `Tag "${v.code}" not in register. Found at ${locName(v.location)}: ${v.unknownDesc || 'no description'}`,
      proposed: { draft: { assetNo: v.code.startsWith('AST-') ? v.code : '', barcode: v.code, description: v.unknownDesc, location: v.location, condition: v.condition, custodian: v.custodian } },
      key: norm(v.code), ...asOf });
    S.verifications.push(rec);
    audit('verification.unknown', 'verification', rec.id, [], `Unknown tag ${v.code}`, 'Sync');
    return rec;
  }
  const a = assetById(v.assetId);
  const prior = S.verifications.find(x => x.projectId === v.projectId && x.assetId === v.assetId && ['VERIFIED', 'DISCREPANCY'].includes(x.status));
  if (prior) {
    const same = prior.location === v.location && prior.condition === v.condition && norm(prior.custodian) === norm(v.custodian);
    rec.status = same ? 'DUPLICATE' : 'CONFLICT';
    if (!same) raiseException({ type: 'SYNC_CONFLICT', assetId: a.id,
      detail: `Two verifications disagree. First: ${locName(prior.location)} / ${prior.condition} / ${prior.custodian}. Second: ${locName(v.location)} / ${v.condition} / ${v.custodian}.`, key: v.projectId, ...asOf });
    S.verifications.push(rec);
    audit('verification.' + rec.status.toLowerCase(), 'asset', a.id, [], `Repeat scan of ${a.assetNo}`, 'Sync');
    return rec;
  }
  if (v.location !== a.location) {
    rec.discrepancies.push('Location');
    raiseException({ type: 'LOCATION', assetId: a.id, detail: `Register: ${locName(a.location)}. Found at: ${locName(v.location)}.`, proposed: { field: 'location', value: v.location }, key: v.projectId, ...asOf });
  }
  if (v.custodian && norm(v.custodian) !== norm(a.custodian)) {
    rec.discrepancies.push('Custodian');
    raiseException({ type: 'CUSTODIAN', assetId: a.id, detail: `Register: ${a.custodian || '(none)'}. Found with: ${v.custodian}.`, proposed: { field: 'custodian', value: v.custodian }, key: v.projectId, ...asOf });
  }
  if (v.condition && v.condition !== a.condition) {
    if (BAD_CONDITIONS.includes(v.condition)) {
      rec.discrepancies.push('Condition');
      raiseException({ type: 'CONDITION', assetId: a.id, detail: `Condition observed: ${v.condition} (register: ${a.condition}).`, proposed: { field: 'condition', value: v.condition }, key: v.projectId, ...asOf });
    } else {
      a.conditionHistory.push({ from: a.condition, to: v.condition, at: v.scannedAt, source: 'verification' });
      audit('asset.updated', 'asset', a.id, [{ field: 'condition', from: a.condition, to: v.condition }], 'Observed during verification', 'Verification');
      a.condition = v.condition;
    }
  }
  if (['RETIRED', 'DISPOSED'].includes(a.status)) {
    rec.discrepancies.push('Status');
    raiseException({ type: 'RETIRED_PRESENT', assetId: a.id, detail: `Asset is ${a.status} in the register but was physically found at ${locName(v.location)}.`, key: v.projectId, ...asOf });
  }
  if (rec.discrepancies.length) rec.status = 'DISCREPANCY';
  const before = { verifStatus: a.verifStatus, lastVerified: a.lastVerified };
  a.verifStatus = 'VERIFIED'; a.lastVerified = v.scannedAt;
  const nv = new Date(v.scannedAt); nv.setFullYear(nv.getFullYear() + 1); a.nextVerification = nv.toISOString().slice(0, 10);
  // a missing exception from earlier in this project is resolved by the asset turning up
  S.exceptions.filter(x => x.type === 'MISSING' && x.assetId === a.id && x.status !== 'CLOSED').forEach(x => {
    x.status = 'CLOSED'; x.closedAt = nowISO(); x.history.push({ at: nowISO(), by: me().id, text: 'Auto-closed: asset physically verified' });
    audit('exception.autoclosed', 'exception', x.ref, [{ field: 'status', from: 'OPEN', to: 'CLOSED' }], 'Asset found', 'Sync');
  });
  S.verifications.push(rec);
  audit('asset.verified', 'asset', a.id, diff(before, a, ['verifStatus', 'lastVerified']), rec.discrepancies.length ? 'Discrepancies: ' + rec.discrepancies.join(', ') : 'Verified, no discrepancies', 'Verification');
  return rec;
}
function projectStats(p) {
  const scope = projectScope(p), ids = new Set(scope.map(a => a.id));
  const recs = S.verifications.filter(v => v.projectId === p.id);
  const verified = new Set(recs.filter(v => ['VERIFIED', 'DISCREPANCY'].includes(v.status)).map(v => v.assetId));
  const exc = S.exceptions.filter(x => x.projectId === p.id);
  const c = t => exc.filter(x => x.type === t).length;
  const verifiedInScope = [...verified].filter(id => ids.has(id)).length;
  return {
    total: scope.length, verified: verifiedInScope, notVerified: scope.length - verifiedInScope,
    missing: c('MISSING'), discovered: c('UNKNOWN'), location: c('LOCATION'), custodian: c('CUSTODIAN'), condition: c('CONDITION'),
    duplicate: recs.filter(v => v.status === 'DUPLICATE').length, conflicts: c('SYNC_CONFLICT'), retired: c('RETIRED_PRESENT'),
    pendingRecon: exc.filter(x => x.status !== 'CLOSED').length, reconciled: exc.filter(x => x.status === 'CLOSED').length,
    outOfScope: [...verified].filter(id => !ids.has(id)).length,
    pct: scope.length ? verifiedInScope / scope.length * 100 : 0, recs,
  };
}
function closeProject(p) {
  const st = projectStats(p);
  const verified = new Set(st.recs.filter(v => ['VERIFIED', 'DISCREPANCY'].includes(v.status)).map(v => v.assetId));
  let missing = 0;
  projectScope(p).forEach(a => {
    if (verified.has(a.id)) return;
    const from = a.verifStatus; a.verifStatus = 'MISSING';
    audit('asset.updated', 'asset', a.id, [{ field: 'verifStatus', from, to: 'MISSING' }], `Not found by close of ${p.name}`, 'Verification');
    raiseException({ type: 'MISSING', assetId: a.id, detail: `Not physically found during ${p.name}. Last seen: ${a.lastVerified ? a.lastVerified.slice(0, 10) : 'never verified'} at ${locName(a.location)}.`, key: p.id, source: `Project close: ${p.name}`, projectId: p.id });
    missing++;
  });
  p.status = 'CLOSED'; p.closedAt = nowISO(); p.closedBy = me().id;
  audit('project.closed', 'project', p.id, [{ field: 'status', from: 'ACTIVE', to: 'CLOSED' }], `${missing} assets flagged missing`);
  return missing;
}

/* ---------- import + reconciliation ---------- */
const FIN_FIELDS = [
  { key: 'assetNo', label: 'Asset number', hints: ['asset no', 'asset number', 'assetno', 'asset_no', 'asset id', 'tag'] },
  { key: 'barcode', label: 'Barcode', hints: ['barcode', 'bar code'] },
  { key: 'serial', label: 'Serial number', hints: ['serial', 'serial no', 'serial number', 's/n'] },
  { key: 'description', label: 'Description', hints: ['description', 'desc', 'asset description'] },
  { key: 'glAccount', label: 'GL account', hints: ['gl', 'gl account', 'gl_account', 'ledger'] },
  { key: 'costCentre', label: 'Cost centre code', hints: ['cost centre', 'cost center', 'cc', 'costcentre'] },
  { key: 'acqDate', label: 'Acquisition date', hints: ['acquisition date', 'acq date', 'date acquired', 'purchase date'] },
  { key: 'acqCost', label: 'Acquisition cost', hints: ['cost', 'acquisition cost', 'acq cost', 'historical cost'] },
  { key: 'bookValue', label: 'Carrying value', hints: ['book value', 'carrying value', 'nbv', 'net book value'] },
  { key: 'finRef', label: 'Financial system ref', hints: ['fin ref', 'erp ref', 'erp reference', 'reference', 'document', 'financial ref'] },
];
function parseCSV(text) {
  const rows = []; let row = [], cell = '', q = false;
  for (let i = 0; i < text.length; i++) {
    const ch = text[i];
    if (q) { if (ch === '"') { if (text[i + 1] === '"') { cell += '"'; i++; } else q = false; } else cell += ch; }
    else if (ch === '"') q = true;
    else if (ch === ',') { row.push(cell); cell = ''; }
    else if (ch === '\n' || ch === '\r') { if (ch === '\r' && text[i + 1] === '\n') i++; row.push(cell); rows.push(row); row = []; cell = ''; }
    else cell += ch;
  }
  if (cell !== '' || row.length) { row.push(cell); rows.push(row); }
  return rows.filter(r => r.some(c => c.trim() !== ''));
}
function toCSV(rows) {
  return rows.map(r => r.map(v => {
    let s = String(v ?? '');
    if (/^[=+\-@]/.test(s)) s = "'" + s; // neutralise spreadsheet formula injection
    return /[",\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
  }).join(',')).join('\n');
}
function guessMapping(headers) {
  const m = {};
  FIN_FIELDS.forEach(f => {
    const i = headers.findIndex(h => f.hints.includes(norm(h).replace(/[_]+/g, ' ')) || norm(h) === norm(f.key));
    if (i >= 0) m[f.key] = i;
  });
  return m;
}
function validateImport(headers, data, mapping) {
  const seenNo = new Map(), seenSerial = new Map();
  const ccCodes = new Set(S.costCentres.map(c => c.code));
  return data.map((cells, i) => {
    const r = {}; FIN_FIELDS.forEach(f => { if (mapping[f.key] != null && mapping[f.key] !== '') r[f.key] = String(cells[mapping[f.key]] ?? '').trim(); });
    const errors = [], warnings = [];
    if (!r.assetNo && !r.serial && !r.barcode) errors.push('No identifier (asset number, barcode or serial)');
    if (r.acqCost != null && r.acqCost !== '') { const n = Number(String(r.acqCost).replace(/[R\s,]/g, '')); if (!isFinite(n) || n < 0) errors.push('Cost is not a valid amount'); else r.acqCost = n; } else warnings.push('No cost');
    if (r.bookValue) { const n = Number(String(r.bookValue).replace(/[R\s,]/g, '')); r.bookValue = isFinite(n) ? n : null; }
    if (r.acqDate) { const d = new Date(r.acqDate); if (isNaN(d)) errors.push('Invalid acquisition date'); else r.acqDate = d.toISOString().slice(0, 10); }
    if (r.costCentre && !ccCodes.has(r.costCentre)) warnings.push(`Unknown cost centre ${r.costCentre}`);
    if (r.assetNo) { if (seenNo.has(r.assetNo)) warnings.push(`Duplicate asset number (row ${seenNo.get(r.assetNo)})`); else seenNo.set(r.assetNo, i + 2); }
    if (r.serial) { const k = norm(r.serial); if (seenSerial.has(k)) warnings.push(`Duplicate serial (row ${seenSerial.get(k)})`); else seenSerial.set(k, i + 2); }
    for (const v of Object.values(r)) if (typeof v === 'string' && /<script|javascript:/i.test(v)) errors.push('Rejected: contains script content');
    return { line: i + 2, data: r, errors, warnings, duplicate: warnings.some(w => w.startsWith('Duplicate')) };
  });
}
function commitImport(name, kind, headers, mapping, validated) {
  // all-or-nothing: rows are prepared fully before a single state write
  const rows = validated.filter(v => !v.errors.length).map(v => ({ ...v.data, _line: v.line, _dup: v.duplicate }));
  const imp = { id: uid(), ref: nextRef('IMP'), name, kind, headers, mapping, at: nowISO(), by: me().id,
    total: validated.length, valid: rows.length, invalid: validated.length - rows.length,
    duplicates: validated.filter(v => v.duplicate).length, warnings: validated.filter(v => v.warnings.length).length, rows };
  S.imports.push(imp);
  audit('import.committed', 'import', imp.ref, [{ field: 'rows', from: 0, to: rows.length }], `${name}: ${imp.invalid} invalid rows excluded`);
  return imp;
}
function runReconciliation(importId) {
  const imp = S.imports.find(i => i.id === importId);
  const cfg = S.config.match;
  const assets = S.assets.filter(a => !a.pending && !a.rejected);
  const idx = { assetNo: new Map(), barcode: new Map(), serial: new Map(), rfid: new Map() };
  assets.forEach(a => ['assetNo', 'barcode', 'serial', 'rfid'].forEach(k => { if (a[k]) idx[k].set(norm(a[k]), a); }));
  const ccByCode = Object.fromEntries(S.costCentres.map(c => [c.code, c.id]));
  const run = { id: uid(), ref: nextRef('REC'), importId, at: nowISO(), by: me().id, status: 'OPEN', results: [] };
  const matchedAssetIds = new Set();
  const tol = cfg.valueTolerancePct / 100;

  imp.rows.forEach(row => {
    let asset = null, confidence = 'NO MATCH', basis = '', score = 0;
    for (const k of cfg.primary.filter(p => p.on).map(p => p.key)) {
      if (row[k] && idx[k].has(norm(row[k]))) { asset = idx[k].get(norm(row[k])); basis = k; confidence = k === 'assetNo' ? 'EXACT' : 'HIGH'; score = k === 'assetNo' ? 100 : 90; break; }
    }
    if (!asset && cfg.secondaryOn) {
      let best = null, bestScore = 0;
      assets.forEach(a => {
        if (matchedAssetIds.has(a.id)) return;
        const w = cfg.weights; let s = 0;
        s += similarity(row.description, a.description) * w.description;
        if (row.costCentre && ccByCode[row.costCentre] === a.costCentre) s += w.costCentre;
        if (row.acqDate && row.acqDate === a.acqDate) s += w.acqDate;
        if (row.acqCost && a.acqCost && Math.abs(row.acqCost - a.acqCost) <= a.acqCost * tol) s += w.value;
        if (s > bestScore) { bestScore = s; best = a; }
      });
      if (best && bestScore >= cfg.possibleAt) { asset = best; confidence = 'POSSIBLE'; basis = 'secondary'; score = Math.round(bestScore); }
    }
    const diffs = [];
    if (asset && confidence !== 'POSSIBLE') {
      matchedAssetIds.add(asset.id);
      if (row.acqCost != null && row.acqCost !== '' && Math.abs(row.acqCost - asset.acqCost) > Math.max(1, asset.acqCost * tol)) diffs.push({ field: 'acqCost', fin: row.acqCost, reg: asset.acqCost });
      if (row.costCentre && ccByCode[row.costCentre] && ccByCode[row.costCentre] !== asset.costCentre) diffs.push({ field: 'costCentre', fin: ccByCode[row.costCentre], reg: asset.costCentre });
      if (row.glAccount && asset.glAccount && row.glAccount !== asset.glAccount) diffs.push({ field: 'glAccount', fin: row.glAccount, reg: asset.glAccount });
      if (row.description && similarity(row.description, asset.description) < cfg.descriptionMin) diffs.push({ field: 'description', fin: row.description, reg: asset.description });
      if (diffs.length) confidence = 'MISMATCH';
    }
    run.results.push({ line: row._line, row, assetId: asset?.id || null, confidence, basis, score, diffs });
  });

  const src = `Reconciliation ${run.ref}`;
  run.results.forEach(r => {
    const a = r.assetId ? assetById(r.assetId) : null, label = r.row.assetNo || r.row.serial || r.row.barcode;
    if (r.confidence === 'NO MATCH') raiseException({ type: 'FAR_NOT_IN_REGISTER', detail: `Financial record ${label} (${r.row.description || 'no description'}, R ${r.row.acqCost ?? '?'}) has no matching asset.`, key: norm(label), runId: run.id, source: src });
    if (r.confidence === 'POSSIBLE') raiseException({ type: 'POSSIBLE_MATCH', assetId: a.id, detail: `Financial record ${label} "${r.row.description}" possibly matches ${a.assetNo} "${a.description}" (score ${r.score}).`, proposed: { field: 'finRef', value: label }, key: norm(label), runId: run.id, source: src });
    r.diffs.forEach(d => {
      const type = { acqCost: 'VALUE', costCentre: 'COSTCENTRE', glAccount: 'GL', description: 'DESCRIPTION' }[d.field];
      const fmt = v => d.field === 'costCentre' ? ccName(v) : v;
      raiseException({ type, assetId: a.id, detail: `Financial register: ${fmt(d.fin)}. Asset register: ${fmt(d.reg)}.`, proposed: { field: d.field, value: d.fin }, key: run.id, runId: run.id, source: src });
    });
    if (a && r.confidence !== 'POSSIBLE') {
      if (a.status === 'DISPOSED') raiseException({ type: 'DISPOSED_ACTIVE', assetId: a.id, detail: `${a.assetNo} is DISPOSED but still carried in the financial register.`, key: run.id, runId: run.id, source: src });
      if (a.verifStatus === 'MISSING') raiseException({ type: 'MISSING_ACTIVE', assetId: a.id, detail: `${a.assetNo} was not found physically but remains financially active.`, key: run.id, runId: run.id, source: src });
      if (r.row._dup) raiseException({ type: 'DUP_ASSETNO', assetId: a.id, detail: `Import line ${r.line} repeats an identifier already on another line (asset number or serial ${label}).`, key: run.id, runId: run.id, source: src });
    }
  });
  assets.filter(a => isActive(a) && !matchedAssetIds.has(a.id) && !run.results.some(r => r.assetId === a.id)).forEach(a => {
    run.results.push({ line: null, row: null, assetId: a.id, confidence: 'REGISTER ONLY', basis: '', score: 0, diffs: [] });
    raiseException({ type: 'NOT_IN_FAR', assetId: a.id, detail: `${a.assetNo} (${a.description}) is in the asset register but not in ${imp.name}.`, key: run.id, runId: run.id, source: src });
  });
  S.recons.push(run);
  audit('reconciliation.run', 'reconciliation', run.ref, [], `Against ${imp.ref} ${imp.name}: ${run.results.length} lines`);
  notify('role:finance', `${run.ref} complete: ${S.exceptions.filter(x => x.runId === run.id).length} exceptions`, '#/reconciliation/' + run.id);
  return run;
}
function reconSummary(run) {
  const by = {}; run.results.forEach(r => { by[r.confidence] = (by[r.confidence] || 0) + 1; });
  const exc = S.exceptions.filter(x => x.runId === run.id);
  const imp = S.imports.find(i => i.id === run.importId);
  // GL reconciliation: financial register value vs asset register value, per GL account
  const gl = {};
  imp.rows.forEach(r => { const k = r.glAccount || '(none)'; (gl[k] ||= { fin: 0, reg: 0, finN: 0, regN: 0 }); gl[k].fin += Number(r.acqCost) || 0; gl[k].finN++; });
  S.assets.filter(a => isActive(a) && !a.pending).forEach(a => { const k = a.glAccount || '(none)'; (gl[k] ||= { fin: 0, reg: 0, finN: 0, regN: 0 }); gl[k].reg += a.acqCost; gl[k].regN++; });
  // AFS roll-forward and current-year additions
  const fy = fyBounds();
  const inFY = d => d && new Date(d) >= fy.start && new Date(d) <= fy.end;
  const finAdd = imp.rows.filter(r => inFY(r.acqDate));
  const regAdd = S.assets.filter(a => !a.pending && !a.rejected && inFY(a.acqDate));
  const opening = imp.rows.filter(r => r.acqDate && new Date(r.acqDate) < fy.start).reduce((s, r) => s + (Number(r.acqCost) || 0), 0);
  const disposals = S.assets.filter(a => a.status === 'DISPOSED' && (a.lifecycle || []).some(l => l.to === 'DISPOSED' && inFY(l.at)));
  const regActive = S.assets.filter(a => isActive(a) && !a.pending).reduce((s, a) => s + a.acqCost, 0);
  const finAddIds = new Set(finAdd.map(r => norm(r.assetNo)));
  const regAddIds = new Set(regAdd.map(a => norm(a.assetNo)));
  const sum = (arr, f) => arr.reduce((s, x) => s + (Number(f(x)) || 0), 0);
  const additions = {
    glAdditions: finAdd.length, glValue: sum(finAdd, r => r.acqCost),
    regAdditions: regAdd.length, regValue: sum(regAdd, a => a.acqCost),
    verified: regAdd.filter(a => a.verifStatus === 'VERIFIED').length,
    unverified: regAdd.filter(a => a.verifStatus !== 'VERIFIED').length,
    missingFin: regAdd.filter(a => !finAddIds.has(norm(a.assetNo))).length,
    missingReg: finAdd.filter(r => !regAddIds.has(norm(r.assetNo))).length,
    duplicates: finAdd.filter(r => r._dup).length,
    valueDiff: sum(finAdd, r => r.acqCost) - sum(regAdd, a => a.acqCost),
  };
  const afs = { opening, additions: additions.glValue, disposals: sum(disposals, a => a.acqCost), expected: opening + additions.glValue - sum(disposals, a => a.acqCost), register: regActive };
  return { by, exc, imp, gl, additions, afs, fy };
}

/* ---------- data quality ---------- */
function dataQuality(assets = S.assets.filter(a => !a.rejected)) {
  const mand = ['assetNo', 'barcode', 'serial', 'description', 'category', 'acqDate', 'acqCost', 'costCentre', 'location', 'custodian', 'glAccount'];
  const issues = [];
  let filled = 0;
  assets.forEach(a => mand.forEach(f => { if (a[f] !== '' && a[f] != null && a[f] !== 0) filled++; else issues.push({ asset: a, kind: 'Missing field', detail: f }); }));
  const completeness = assets.length ? filled / (assets.length * mand.length) * 100 : 100;
  const dupCount = (key) => { const m = new Map(); assets.forEach(a => { const k = norm(a[key]); if (k) m.set(k, [...(m.get(k) || []), a]); }); return [...m.values()].filter(v => v.length > 1); };
  const dupSerial = dupCount('serial'), dupNo = dupCount('assetNo'), dupBarcode = dupCount('barcode');
  dupSerial.forEach(g => g.forEach(a => issues.push({ asset: a, kind: 'Duplicate serial', detail: a.serial })));
  dupNo.forEach(g => g.forEach(a => issues.push({ asset: a, kind: 'Duplicate asset number', detail: a.assetNo })));
  dupBarcode.forEach(g => g.forEach(a => issues.push({ asset: a, kind: 'Duplicate barcode', detail: a.barcode })));
  const dupAssets = new Set([...dupSerial, ...dupNo, ...dupBarcode].flat().map(a => a.id));
  const uniqueness = assets.length ? (1 - dupAssets.size / assets.length) * 100 : 100;
  const locIds = new Set(S.locations.map(l => l.id)), ccIds = new Set(S.costCentres.map(c => c.id));
  assets.forEach(a => {
    if (a.location && !locIds.has(a.location)) issues.push({ asset: a, kind: 'Invalid location', detail: a.location });
    if (a.costCentre && !ccIds.has(a.costCentre)) issues.push({ asset: a, kind: 'Invalid cost centre', detail: a.costCentre });
    if (a.assetNo && !/^AST-\d{6}$/.test(a.assetNo)) issues.push({ asset: a, kind: 'Invalid asset number format', detail: a.assetNo });
  });
  const yearAgo = Date.now() - 365 * 864e5;
  const active = assets.filter(isActive);
  const stale = active.filter(a => !a.lastVerified || new Date(a.lastVerified) < yearAgo);
  stale.forEach(a => issues.push({ asset: a, kind: 'Stale (not verified in 12 months)', detail: a.lastVerified ? a.lastVerified.slice(0, 10) : 'never' }));
  const verification = active.length ? (1 - stale.length / active.length) * 100 : 100;
  const verifiedRecs = S.verifications.filter(v => ['VERIFIED', 'DISCREPANCY'].includes(v.status));
  const locationAccuracy = verifiedRecs.length ? verifiedRecs.filter(v => !v.discrepancies.includes('Location')).length / verifiedRecs.length * 100 : null;
  const lastRun = S.recons[S.recons.length - 1];
  const financialMatch = lastRun ? lastRun.results.filter(r => r.confidence === 'EXACT' || r.confidence === 'HIGH').length / lastRun.results.length * 100 : null;
  const parts = [completeness, uniqueness, financialMatch, locationAccuracy, verification].filter(v => v != null);
  return { score: parts.reduce((s, v) => s + v, 0) / parts.length, completeness, uniqueness, financialMatch, locationAccuracy, verification, issues };
}

/* ---------- automation (scheduled checks run on load and every minute while open) ---------- */
function runAutomation() {
  const today = ymd(new Date());
  const ran = S.automation.lastRun || {};
  const out = [];
  // continuous: SLA warnings, once per ticket per threshold
  S.tickets.filter(t => !t.resolvedAt).forEach(t => {
    const s = slaState(t);
    const flag = s.frac >= 1 ? 'breach' : s.frac >= S.config.slaAmberAt ? 'warn' : null;
    if (flag && !(t.slaFlags || []).includes(flag)) {
      (t.slaFlags ||= []).push(flag);
      const msg = flag === 'breach' ? `${t.ref} has BREACHED its resolution SLA` : `${t.ref} is approaching SLA breach`;
      notify(t.assignee || 'role:servicedesk', msg, '#/incidents/' + t.id);
      if (flag === 'breach') notify('role:exec', msg, '#/incidents/' + t.id);
      out.push(msg);
    }
  });
  if (ran.daily !== today) {
    const overdueExc = S.exceptions.filter(x => x.status !== 'CLOSED' && Date.now() - new Date(x.createdAt) > 14 * 864e5).length;
    S.projects.filter(p => p.status === 'ACTIVE').forEach(p => {
      const st = projectStats(p);
      if (p.end && new Date(p.end) < new Date()) notify('role:asset_mgr', `${p.name} passed its end date at ${st.pct.toFixed(0)}% verified`, '#/verification/' + p.id);
    });
    if (overdueExc) notify('role:asset_mgr', `${overdueExc} exceptions open for more than 14 days`, '#/exceptions');
    ran.daily = today; out.push('daily checks');
  }
  S.automation.lastRun = ran;
  return out;
}

/* ---------- seed (sample organisation for the prototype; Admin → Reset clears it) ---------- */
function seed() {
  const R = mulberry32(20261006);
  const pick = arr => arr[Math.floor(R() * arr.length)];
  const now = new Date();
  S = {
    schema: 1, seq: {}, session: { userId: 'u2', device: 'Browser workstation', holdSync: false },
    users: [], departments: [], locations: [], costCentres: [], assets: [], approvals: [], projects: [], verifications: [],
    imports: [], recons: [], exceptions: [], movements: [], tickets: [], changes: [], timesheets: [], reviews: [],
    notifications: [], audit: [], savedReports: [], automation: {},
    config: {
      categories: [
        { name: 'Computer Equipment', gl: '1510', life: 3 }, { name: 'Network Equipment', gl: '1515', life: 5 },
        { name: 'Furniture & Fittings', gl: '1520', life: 10 }, { name: 'Office Equipment', gl: '1530', life: 5 },
        { name: 'Motor Vehicles', gl: '1540', life: 5 }, { name: 'Medical Equipment', gl: '1550', life: 8 },
      ],
      conditions: ['New', 'Excellent', 'Good', 'Fair', 'Poor', 'Damaged', 'Beyond economical repair', 'Obsolete', 'Missing', 'Disposed'],
      customFields: [{ key: 'insurancePolicy', label: 'Insurance policy no.' }],
      holidays: ['2026-01-01', '2026-03-21', '2026-04-03', '2026-04-06', '2026-04-27', '2026-05-01', '2026-06-16', '2026-08-10', '2026-09-24', '2026-12-16', '2026-12-25', '2026-12-26', '2027-01-01'],
      slaAmberAt: 0.75,
      sla: {
        standard: { label: 'Standard Service', allDay: false, open: '08:30', close: '16:30', days: [1, 2, 3, 4, 5], achievement: 90,
          targets: { P1: { resp: 1, res: 2 }, P2: { resp: 2, res: 4 }, P3: { resp: 3, res: 8 }, P4: { resp: 4, res: 12 } } },
        executive: { label: 'Executive Service', allDay: true, open: '00:00', close: '23:59', days: [0, 1, 2, 3, 4, 5, 6], achievement: 98,
          targets: { P1: { resp: 1, res: 2 }, P2: { resp: 1, res: 3 }, P3: { resp: 2, res: 4 }, P4: { resp: 2, res: 4 } } },
      },
      match: {
        primary: [{ key: 'assetNo', on: true }, { key: 'barcode', on: true }, { key: 'serial', on: true }, { key: 'rfid', on: true }],
        secondaryOn: true, weights: { description: 50, costCentre: 20, acqDate: 15, value: 15 }, possibleAt: 55, valueTolerancePct: 1, descriptionMin: 0.25,
      },
      contract: { provider: 'Infodot Managed Services (Pty) Ltd', start: '2026-04-01', end: '2027-03-31', renewal: '2027-01-31', licence: 'Annual licence — unlimited users',
        monthlyHours: 80, quarterlyMeetingHours: 8, escalation: 'L1 Service Desk → L2 Consultant (2h) → L3 Engineer (4h) → Executive sponsor on breach' },
      retention: { auditYears: 7, photosYears: 5, backupsDays: 90 },
    },
  };
  S.users = [
    { id: 'u1', name: 'Thandi Mokoena', role: 'admin', dept: 'd5' },
    { id: 'u2', name: 'Pieter van Wyk', role: 'asset_mgr', dept: 'd1' },
    { id: 'u3', name: 'Nomvula Dlamini', role: 'finance', dept: 'd1' },
    { id: 'u4', name: 'Rajesh Naidoo', role: 'auditor', dept: 'd1' },
    { id: 'u5', name: 'Sipho Khumalo', role: 'verifier', dept: 'd1' },
    { id: 'u13', name: 'Bongani Shezi', role: 'verifier', dept: 'd2' },
    { id: 'u6', name: 'Lerato Mahlangu', role: 'dept_mgr', dept: 'd2' },
    { id: 'u7', name: 'Ayanda Zulu', role: 'cc_mgr', dept: 'd5', ccs: ['cc5'] },
    { id: 'u8', name: 'Karen Botha', role: 'servicedesk', dept: 'd5' },
    { id: 'u9', name: 'Michael Peters', role: 'consultant', dept: '' },
    { id: 'u10', name: 'Zanele Ntuli', role: 'engineer', dept: '' },
    { id: 'u11', name: 'Dr Themba Cele', role: 'exec', dept: 'd6' },
    { id: 'u12', name: 'Fatima Patel', role: 'readonly', dept: 'd3' },
  ];
  S.departments = [
    { id: 'd1', code: 'FIN', name: 'Finance' }, { id: 'd2', code: 'HLT', name: 'Health Services' }, { id: 'd3', code: 'EDU', name: 'Education Support' },
    { id: 'd4', code: 'PWK', name: 'Public Works' }, { id: 'd5', code: 'ICT', name: 'ICT' }, { id: 'd6', code: 'OHD', name: 'Office of the Head of Department' },
  ];
  S.costCentres = S.departments.map((d, i) => ({ id: 'cc' + (i + 1), code: String(4100 + i * 10), name: d.name, dept: d.id }));
  S.locations = [
    { id: 'l1', code: 'HO-A1', name: 'Head Office, Block A, Floor 1' }, { id: 'l2', code: 'HO-A2', name: 'Head Office, Block A, Floor 2' },
    { id: 'l3', code: 'HO-B1', name: 'Head Office, Block B, Floor 1' }, { id: 'l4', code: 'DC-01', name: 'Data Centre' },
    { id: 'l5', code: 'RO-DBN', name: 'Regional Office, Durban' }, { id: 'l6', code: 'RO-PMB', name: 'Regional Office, Pietermaritzburg' },
    { id: 'l7', code: 'WH-PIN', name: 'Warehouse, Pinetown' }, { id: 'l8', code: 'CL-UMZ', name: 'Clinic, Umlazi' },
  ];
  const people = ['Sibusiso Ndlovu', 'Annelie Smit', 'Kagiso Molefe', 'Priya Govender', 'Musa Mthembu', 'Johan Pretorius', 'Nandi Buthelezi', 'Tshepo Sithole', 'Grace Mabuza', 'Ahmed Essop', 'Lindiwe Nkosi', 'David Mokgadi', 'Ruth Chetty', 'Xolani Mkhize'];
  const catalogue = {
    'Computer Equipment': [['Dell', 'Latitude 5440', 'Laptop computer'], ['HP', 'EliteDesk 800 G9', 'Desktop computer'], ['Lenovo', 'ThinkPad T14', 'Laptop computer'], ['Dell', 'P2723D', '27" monitor']],
    'Network Equipment': [['Cisco', 'C9200L-24P', '24-port PoE switch'], ['Fortinet', 'FortiGate 100F', 'Firewall appliance'], ['Ubiquiti', 'U6-Pro', 'Wireless access point']],
    'Furniture & Fittings': [['Krost', 'Exec-1800', 'Executive desk'], ['Krost', 'Ergo-M', 'Ergonomic office chair'], ['Steelcase', 'Cab-4D', '4-drawer filing cabinet']],
    'Office Equipment': [['Konica Minolta', 'bizhub C300i', 'Multifunction printer'], ['Epson', 'EB-992F', 'Projector'], ['Rexel', 'Momentum X415', 'Paper shredder']],
    'Motor Vehicles': [['Toyota', 'Hilux 2.4GD-6', 'Light delivery vehicle'], ['Toyota', 'Corolla Cross 1.8', 'Sedan pool vehicle']],
    'Medical Equipment': [['Philips', 'IntelliVue MX450', 'Patient monitor'], ['Mindray', 'DC-40', 'Ultrasound system'], ['Welch Allyn', 'Connex 6000', 'Vital signs monitor']],
  };
  const costs = { 'Computer Equipment': [9000, 32000], 'Network Equipment': [6000, 85000], 'Furniture & Fittings': [1800, 14000], 'Office Equipment': [4000, 68000], 'Motor Vehicles': [380000, 640000], 'Medical Equipment': [45000, 420000] };
  const deptLoc = { d1: ['l1', 'l2'], d2: ['l8', 'l5', 'l6'], d3: ['l6', 'l3'], d4: ['l7', 'l5'], d5: ['l4', 'l3'], d6: ['l2'] };
  const deptCats = { d1: ['Computer Equipment', 'Furniture & Fittings', 'Office Equipment'], d2: ['Medical Equipment', 'Computer Equipment', 'Furniture & Fittings'], d3: ['Computer Equipment', 'Office Equipment', 'Furniture & Fittings'], d4: ['Motor Vehicles', 'Office Equipment', 'Furniture & Fittings'], d5: ['Network Equipment', 'Computer Equipment'], d6: ['Furniture & Fittings', 'Computer Equipment', 'Motor Vehicles'] };
  for (let i = 1; i <= 160; i++) {
    const d = S.departments[Math.floor(R() * S.departments.length)];
    const catName = pick(deptCats[d.id]); const cat = S.config.categories.find(c => c.name === catName);
    const [mf, model, desc] = pick(catalogue[catName]);
    const [lo, hi] = costs[catName];
    const acq = new Date(2019 + Math.floor(R() * 7), Math.floor(R() * 12), 1 + Math.floor(R() * 27));
    if (i > 148) acq.setTime(new Date(2026, 3 + Math.floor(R() * 5), 2 + Math.floor(R() * 25)).getTime()); // current-year additions
    const no = String(i).padStart(6, '0');
    const a = makeAsset({
      assetNo: 'AST-' + no, barcode: '6009' + no + String(i % 10), rfid: 'E28011700000020' + (0x1A2B3C00 + i).toString(16).toUpperCase().slice(-9),
      serial: (mf.slice(0, 2) + Math.floor(R() * 1e8).toString(36)).toUpperCase(), description: desc, category: catName, manufacturer: mf, model,
      acqDate: acq.toISOString().slice(0, 10), acqCost: Math.round(lo + R() * (hi - lo)), usefulLife: cat.life, glAccount: cat.gl,
      finRef: 'SAP-' + (4500000 + i), dept: d.id, costCentre: 'cc' + d.id.slice(1), location: pick(deptLoc[d.id]), custodian: pick(people),
      status: 'IN SERVICE', condition: pick(['New', 'Excellent', 'Good', 'Good', 'Good', 'Fair', 'Fair', 'Poor']),
      supplier: pick(['Dataworld', 'Office National', 'Bidvest Office', 'Medhold', 'Toyota Fleet']), po: 'PO-' + (26000 + i), invoice: 'INV-' + (91000 + i * 7),
      warrantyEnd: new Date(acq.getFullYear() + 3, acq.getMonth(), acq.getDate()).toISOString().slice(0, 10), pending: false,
    });
    a.createdAt = new Date(acq.getTime() + 864e5 * 10).toISOString();
    if (R() < 0.55) a.lastVerified = new Date(2025, 8 + Math.floor(R() * 3), 1 + Math.floor(R() * 28)).toISOString();
    if (a.lastVerified) a.verifStatus = 'VERIFIED';
    S.assets.push(a);
  }
  // real-world register imperfections the quality engine and reconciliation should find
  S.assets[17].serial = S.assets[16].serial;
  S.assets[41].custodian = ''; S.assets[42].serial = ''; S.assets[77].glAccount = '';
  S.assets[90].status = 'RETIRED'; S.assets[91].status = 'DISPOSED';
  S.assets[91].lifecycle.push({ from: 'RETIRED', to: 'DISPOSED', at: new Date(2026, 5, 12).toISOString(), by: 'u2', reason: 'Auctioned', approved: true });
  S.assets[120].status = 'UNDER MAINTENANCE';

  audit('system.seeded', 'system', 'seed', [{ field: 'assets', from: 0, to: S.assets.length }], 'Prototype sample organisation loaded', 'Seed');

  // an active verification campaign, partially executed through the real sync engine
  const p = { id: 'p1', ref: nextRef('VP'), name: '2026 Annual Asset Verification', start: '2026-09-01', end: '2026-11-30', depts: [], locations: [], categories: [],
    team: ['u5', 'u13'], rules: { requirePhotoForDamage: true, requireCustodian: true }, status: 'ACTIVE', createdBy: 'u2', createdAt: new Date(2026, 7, 25).toISOString() };
  S.projects.push(p);
  audit('project.created', 'project', p.id, [{ field: 'name', from: '', to: p.name }], 'Annual verification', 'Seed');
  const scanSet = S.assets.filter((_, i) => i % 3 !== 0 && i < 150).slice(0, 84);
  scanSet.forEach((a, k) => {
    const when = new Date(2026, 8, 2 + Math.floor(k / 4), 8 + (k % 8), (k * 7) % 60);
    let location = a.location, condition = a.condition, custodian = a.custodian;
    if (k % 13 === 5) location = pick(S.locations).id;
    if (k % 17 === 3) custodian = pick(people);
    if (k % 19 === 7) condition = 'Damaged';
    S.session.userId = k % 2 ? 'u5' : 'u13';
    processVerification({ projectId: p.id, assetId: a.id, code: a.barcode, method: k % 4 ? 'barcode' : 'rfid', location, condition, custodian, notes: '', scannedAt: when.toISOString(), by: S.session.userId });
  });
  processVerification({ projectId: p.id, assetId: null, code: '6009998877661', method: 'barcode', location: 'l5', condition: 'Good', custodian: 'Annelie Smit', unknownDesc: 'HP LaserJet printer, no register tag', scannedAt: new Date(2026, 8, 18, 10, 4).toISOString(), by: 'u5' });
  processVerification({ projectId: p.id, assetId: scanSet[2].id, code: scanSet[2].barcode, method: 'barcode', location: scanSet[2].location, condition: scanSet[2].condition, custodian: scanSet[2].custodian, scannedAt: new Date(2026, 8, 19, 9, 0).toISOString(), by: 'u13' });
  S.session.userId = 'u2';

  // service desk history, timestamps placed inside real business hours so SLA maths is meaningful
  const tk = (o) => { const t = { id: uid(), ref: nextRef('INC'), history: [], attachments: [], linked: [], line: 1, ...o }; t.history.push({ at: t.createdAt, by: t.requester, text: 'Logged' }); S.tickets.push(t); return t; };
  const d = (dd, hh, mm) => new Date(2026, 9, dd, hh, mm).toISOString();
  const s = (m, dd, hh, mm) => new Date(2026, m, dd, hh, mm).toISOString();
  tk({ type: 'Incident', title: 'RFID handheld will not sync verification queue', description: 'Zebra handheld shows sync failure after 40 scans at Umlazi clinic.', priority: 'P2', service: 'standard', category: 'Verification', status: 'CLOSED', requester: 'u13', dept: 'd2', assignee: 'u10', line: 3, createdAt: s(8, 7, 9, 10), respondedAt: s(8, 7, 9, 40), resolvedAt: s(8, 7, 12, 20), closedAt: s(8, 8, 8, 45), rootCause: 'Queue payload above reverse-proxy body limit', resolution: 'Raised limit; sync engine batches 200 records' });
  tk({ type: 'Incident', title: 'Asset register export times out', description: 'Full register Excel export fails after 60s.', priority: 'P3', service: 'standard', category: 'Reporting', status: 'CLOSED', requester: 'u3', dept: 'd1', assignee: 'u9', line: 2, createdAt: s(8, 14, 10, 0), respondedAt: s(8, 14, 11, 30), resolvedAt: s(8, 15, 9, 30), closedAt: s(8, 16, 9, 0), resolution: 'Export moved to background queue' });
  tk({ type: 'Service Request', title: 'New verification officer account', description: 'Create account for Bongani Shezi.', priority: 'P4', service: 'standard', category: 'Access', status: 'CLOSED', requester: 'u2', dept: 'd1', assignee: 'u8', createdAt: s(8, 21, 8, 40), respondedAt: s(8, 21, 9, 0), resolvedAt: s(8, 21, 10, 15), closedAt: s(8, 21, 11, 0), resolution: 'Account created, role Verification Officer' });
  tk({ type: 'Incident', title: 'Executive dashboard not loading for HOD', description: 'Blank screen on governance dashboard.', priority: 'P1', service: 'executive', category: 'Application', status: 'CLOSED', requester: 'u11', dept: 'd6', assignee: 'u10', line: 3, createdAt: s(8, 25, 18, 5), respondedAt: s(8, 25, 18, 40), resolvedAt: s(8, 25, 21, 30), closedAt: s(8, 26, 7, 30), rootCause: 'Expired session token cached by browser', resolution: 'Token refresh fixed' });
  tk({ type: 'Incident', title: 'Barcode labels printing misaligned', description: 'Zebra ZT230 printing labels 3mm off.', priority: 'P3', service: 'standard', category: 'Devices', status: 'IN PROGRESS', requester: 'u5', dept: 'd1', assignee: 'u9', line: 2, createdAt: d(5, 9, 15), respondedAt: d(5, 10, 0) });
  tk({ type: 'Incident', title: 'GL interface import failed overnight', description: 'Scheduled SAP GL extract rejected: unknown cost centre 4190.', priority: 'P2', service: 'standard', category: 'Integration', status: 'ASSIGNED', requester: 'u3', dept: 'd1', assignee: 'u9', line: 2, createdAt: d(6, 8, 35), respondedAt: d(6, 9, 5) });
  tk({ type: 'Incident', title: 'Cannot approve movement request', description: 'Approve button returns permission error for HLT manager.', priority: 'P3', service: 'standard', category: 'Access', status: 'OPEN', requester: 'u6', dept: 'd2', createdAt: new Date(Date.now() - 50 * 6e4).toISOString() });
  tk({ type: 'Problem', title: 'Recurring sync failures on large verification batches', description: 'Linked to repeated handheld sync incidents.', priority: 'P2', service: 'standard', category: 'Verification', status: 'RESOLVED', requester: 'u8', dept: 'd5', assignee: 'u10', line: 3, createdAt: s(8, 8, 9, 0), respondedAt: s(8, 8, 9, 30), resolvedAt: s(8, 9, 11, 0),
    rootCause: 'Unbounded batch size', workaround: 'Sync every 40 scans', permanentFix: 'Batching at 200 records', knownError: true, impact: 'Field teams lose up to 2h/day', preventative: 'Load test sync with 5,000 records each release' });
  S.tickets[S.tickets.length - 1].linked = [S.tickets[0].ref];

  S.timesheets = [
    ['u9', s(9, 1, 8, 30), 4, 'Support', S.tickets[1].ref, 'Export queue implementation'], ['u10', s(9, 1, 9, 0), 6, 'Support', S.tickets[0].ref, 'Sync batching fix'],
    ['u9', s(9, 2, 8, 30), 5, 'Change', 'RFC-000001', 'Matching engine tolerance change'], ['u10', s(9, 5, 8, 30), 3.5, 'Support', S.tickets[5].ref, 'GL interface diagnosis'],
    ['u9', s(9, 5, 13, 0), 2, 'SLA meeting', '', 'Q2 SLA review preparation'], ['u9', s(8, 10, 8, 30), 7, 'Support', '', 'Monthly patching'], ['u10', s(8, 18, 8, 30), 8, 'Maintenance', '', 'Database maintenance window'],
  ].map(([c, st, h, act, ref, desc], i) => ({ id: uid(), ref: nextRef('TS'), consultant: c, date: st.slice(0, 10), start: st.slice(11, 16), hours: h, activity: act, ticketRef: ref, description: desc, status: i === 3 ? 'SUBMITTED' : 'APPROVED', approvedBy: i === 3 ? null : 'u1', submittedAt: st }));

  S.changes.push({ id: uid(), ref: nextRef('RFC'), title: 'Raise reconciliation value tolerance to 1%', requester: 'u3', description: 'Rounding differences between SAP and the register create noise exceptions.', justification: 'Removes ~40 false value exceptions per run.', risk: 'Low', impact: 'Reconciliation results only', plan: 'Update matching config; rerun last reconciliation in UAT.', rollback: 'Restore previous tolerance (0%).', stage: 'UAT', tests: [
    { id: uid(), case: 'R100.40 vs R100.00 does not raise VALUE exception', expected: 'No exception', actual: 'No exception', pass: true, tester: 'u3', at: s(9, 3, 11, 0) },
    { id: uid(), case: 'R120 vs R100 still raises VALUE exception', expected: 'Exception raised', actual: '', pass: null, tester: '', at: '' }], history: [], scheduled: '2026-10-12T18:00', createdAt: s(9, 1, 9, 0) });
  audit('change.created', 'change', 'RFC-000001', [], 'Seed', 'Seed');
}

/* ---------- backup / restore ---------- */
function exportBackup() { return JSON.stringify({ app: 'dot-assets', exportedAt: nowISO(), state: S }, null, 1); }
function restoreBackup(text) {
  const o = JSON.parse(text);
  if (o.app !== 'dot-assets' || !o.state?.assets || !Array.isArray(o.state.audit)) throw new Error('Not a Dot.Assets backup file.');
  const prevS = S; S = o.state;
  const chain = verifyAuditChain();
  if (!chain.ok) { S = prevS; throw new Error(`Backup rejected: audit chain broken at entry ${chain.brokenAt}.`); }
  audit('system.restored', 'system', 'backup', [], `Restored backup exported ${o.exportedAt}`);
  save();
}
