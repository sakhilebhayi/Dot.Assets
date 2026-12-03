/*
 * The scan station's logic that needs no browser: how a code is read, how it is found in the downloaded list, what a result looks like when it is
 * queued, and how the server's verdicts are sorted. Kept apart from station.js so `node --test tests/js` can check it.
 */

/** A scanner may add a prefix, a suffix, a newline or stray control characters: drop them, keep the code as printed. */
export function normaliseCode(raw) {
    return String(raw ?? '')
        .replace(/[\u0000-\u001f\u007f]/g, '')
        .replace(/\s+/g, ' ')
        .trim()
        .slice(0, 120);
}

/** code (lower case) -> assets that carry it as asset number, barcode or RFID tag. */
export function buildIndex(assets) {
    const index = new Map();
    const add = (code, asset) => {
        if (!code) return;
        const key = String(code).toLowerCase();
        const list = index.get(key) ?? [];
        if (!list.includes(asset)) list.push(asset);
        index.set(key, list);
    };
    for (const asset of assets) {
        add(asset.n, asset);
        add(asset.b, asset);
        add(asset.r, asset);
    }
    return index;
}

export function lookup(index, code) {
    return index.get(normaliseCode(code).toLowerCase()) ?? [];
}

/** A key the server can use to recognise a replay: 32 hex characters, made on the device. */
export function newKey(random = globalThis.crypto) {
    if (random && typeof random.randomUUID === 'function') return random.randomUUID().replaceAll('-', '');
    const bytes = new Uint8Array(16);
    if (random && typeof random.getRandomValues === 'function') random.getRandomValues(bytes);
    else for (let i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256);
    return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}

/**
 * One scan result as it is queued and sent. `baseline` is what the downloaded list said about the asset, so the server can tell when the register moved on
 * since (and raise a discrepancy instead of trusting either side).
 */
export function buildItem({ project, code, outcome, locationId = null, condition = null, custodianConfirmed = null, custodianId = null, notes = '', asset = null, now = new Date(), key = newKey() }) {
    return {
        key,
        project_id: project,
        code: normaliseCode(code),
        outcome,
        location_id: locationId ? Number(locationId) : null,
        condition: condition || null,
        custodian_confirmed: custodianConfirmed,
        custodian_id: custodianId ? Number(custodianId) : null,
        notes: String(notes ?? '').trim().slice(0, 500) || null,
        verified_at: now.toISOString(),
        baseline: asset ? { location_id: asset.l ?? null, custodian_id: asset.c ?? null, condition: asset.k ?? null } : null,
    };
}

/** Seconds to wait before the next try after `attempt` failures in a row: 2, 4, 8 ... capped at a minute. */
export function backoffSeconds(attempt) {
    return Math.min(60, 2 ** Math.max(1, attempt));
}

/** Reasons that mean "try again later" rather than "this scan is wrong". */
const TRY_AGAIN = new Set(['server_error']);

/**
 * Sort the server's verdicts by key. Recorded and duplicate are done (the server has it); a rejection that is only a hiccup stays queued; any other
 * rejection is kept, visible, with its reason, and never thrown away.
 *
 * @returns {{done: string[], retry: string[], rejected: {key: string, error: string|null, message: string}[]}}
 */
export function sortVerdicts(results) {
    const out = { done: [], retry: [], rejected: [] };
    for (const r of results ?? []) {
        if (r.status === 'recorded' || r.status === 'duplicate') out.done.push(r.key);
        else if (TRY_AGAIN.has(r.error)) out.retry.push(r.key);
        else out.rejected.push({ key: r.key, error: r.error ?? null, message: r.message ?? 'The server did not accept this scan.' });
    }
    return out;
}

/** Assets that should be at the chosen place and have not been scanned yet in this project. */
export function todoList(assets, { placeIds, departmentId = null, scanned = new Set() }) {
    return assets.filter((a) => placeIds.has(a.l) && (!departmentId || String(a.p) === String(departmentId)) && !scanned.has(a.id));
}

/** The chosen place and everything inside it, from the downloaded list of places. */
export function placeAndChildren(locations, rootId) {
    const ids = new Set();
    if (!rootId) return ids;
    ids.add(Number(rootId));
    let grew = true;
    while (grew) {
        grew = false;
        for (const l of locations) {
            if (l.parent && ids.has(l.parent) && !ids.has(l.id)) {
                ids.add(l.id);
                grew = true;
            }
        }
    }
    return ids;
}
