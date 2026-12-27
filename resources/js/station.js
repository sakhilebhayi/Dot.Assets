/*
 * The scan station (P3). Loaded only on its page. Everything a verifier does is written to this device first (IndexedDB) and sent when the server can be
 * reached, so a lost connection never loses a scan. The server decides what a code is and whether the scan counts; this file only keeps, sends and shows.
 * Text from the register is always set with textContent, never as HTML.
 */
import { backoffSeconds, buildIndex, buildItem, lookup, normaliseCode, placeAndChildren, sortVerdicts, todoList } from './station-core.js';

const root = document.querySelector('[data-station]');

if (root) start(root);

function start(root) {
    const project = Number(root.dataset.project);
    const syncUrl = root.dataset.syncUrl;
    const manifestUrl = root.dataset.manifestUrl;
    const photoBase = root.dataset.photoUrl;
    const batch = Math.min(50, Number(root.dataset.maxItems) || 50);
    const $ = (sel) => root.querySelector(sel);
    const state = { index: new Map(), assets: [], locations: [], custodians: [], scanned: new Set(), flushing: false, failures: 0, timer: null, current: null, cameraStop: null, serial: null };

    const els = {
        net: $('[data-net]'), pending: $('[data-pending]'), last: $('[data-last-sync]'), syncNow: $('[data-sync-now]'), alert: $('[data-sync-alert]'),
        manifestState: $('[data-manifest-state]'), manifestProgress: $('[data-manifest-progress]'), download: $('[data-download]'),
        department: $('#st-department'), location: $('#st-location'), form: $('[data-scan-form]'), code: $('#st-code'), lookup: $('[data-lookup]'),
        camera: $('[data-camera]'), cameraBox: $('[data-camera-box]'), video: $('[data-camera-video]'), cameraStop: $('[data-camera-stop]'), serial: $('[data-serial]'), note: $('[data-device-note]'),
        result: $('[data-result]'), todo: $('[data-todo]'), todoNote: $('[data-todo-note]'), rejected: $('[data-rejected]'), queueNote: $('[data-queue-note]'),
        conditions: $('[data-conditions]'),
    };

    const device = (() => {
        try {
            let id = localStorage.getItem('assets.station.device');
            if (!id) {
                id = 'dev-' + Math.random().toString(36).slice(2, 10) + Date.now().toString(36);
                localStorage.setItem('assets.station.device', id);
            }
            return id;
        } catch {
            return 'dev-private-' + Math.random().toString(36).slice(2, 10);
        }
    })();

    /* ---------- small helpers ---------- */
    const h = (tag, attrs = {}, ...kids) => {
        const el = document.createElement(tag);
        for (const [k, v] of Object.entries(attrs)) {
            if (v === false || v === null || v === undefined) continue;
            if (k === 'class') el.className = v;
            else if (k === 'text') el.textContent = v;
            else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
            else el.setAttribute(k, v === true ? '' : v);
        }
        for (const kid of kids.flat()) if (kid !== null && kid !== undefined && kid !== false) el.append(kid.nodeType ? kid : document.createTextNode(String(kid)));
        return el;
    };
    const say = (text, tone = 'info') => {
        els.alert.replaceChildren(h('div', { class: 'ds-alert ds-alert--' + tone, role: tone === 'crit' ? 'alert' : 'status' }, h('div', { class: 'ds-alert__body' }, h('div', { text }))));
    };
    const clearSay = () => els.alert.replaceChildren();
    const time = (d) => new Date(d).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    const xsrf = () => decodeURIComponent((document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN=')) ?? '').slice(11));

    /* ---------- the store on this device ---------- */
    const db = openDb();
    function openDb() {
        return new Promise((resolve, reject) => {
            if (!('indexedDB' in window)) return reject(new Error('This browser cannot keep scans on the device.'));
            const req = indexedDB.open('dot-assets-station', 1);
            req.onupgradeneeded = () => {
                const d = req.result;
                d.createObjectStore('assets', { keyPath: 'k' }).createIndex('project', 'project');
                d.createObjectStore('meta', { keyPath: 'k' });
                d.createObjectStore('queue', { keyPath: 'key' }).createIndex('project', 'project');
                d.createObjectStore('photos', { keyPath: 'id', autoIncrement: true }).createIndex('recordKey', 'recordKey');
            };
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => reject(req.error);
        });
    }
    const tx = async (stores, mode, fn) => {
        const d = await db;
        return new Promise((resolve, reject) => {
            const t = d.transaction(stores, mode);
            let out;
            Promise.resolve(fn(...[].concat(stores).map((s) => t.objectStore(s)))).then((v) => (out = v), reject);
            t.oncomplete = () => resolve(out);
            t.onerror = () => reject(t.error);
            t.onabort = () => reject(t.error);
        });
    };
    const reqP = (r) => new Promise((resolve, reject) => ((r.onsuccess = () => resolve(r.result)), (r.onerror = () => reject(r.error))));
    const getAll = (store, index, key) => tx(store, 'readonly', (s) => reqP(index ? s.index(index).getAll(key) : s.getAll()));

    /* ---------- the downloaded list ---------- */
    async function loadManifest() {
        const meta = await tx('meta', 'readonly', (s) => reqP(s.get('manifest:' + project)));
        if (!meta) return false;
        const rows = await getAll('assets', 'project', project);
        state.assets = rows.map((r) => r.a);
        state.index = buildIndex(state.assets);
        state.locations = meta.locations ?? [];
        state.custodians = meta.custodians ?? [];
        els.manifestState.textContent = `${state.assets.length.toLocaleString()} ${state.assets.length === 1 ? 'asset is' : 'assets are'} on this device (downloaded ${new Date(meta.at).toLocaleString()}). Download again to pick up changes in the register.`;
        return true;
    }

    async function download() {
        if (!navigator.onLine) return say('You need a connection to download the list.', 'cau');
        els.download.disabled = true;
        els.manifestProgress.hidden = false;
        els.manifestProgress.value = 0;
        const stamp = Date.now();
        let after = 0;
        let total = 0;
        let got = 0;
        let extras = {};
        try {
            for (;;) {
                const res = await fetch(manifestUrl + '?after=' + after, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!res.ok) throw new Error(res.status === 401 || res.status === 419 ? 'Your sign-in has expired. Sign in again, then download.' : res.status === 403 || res.status === 404 ? 'This project is not running for you.' : 'The server could not send the list.');
                const page = await res.json();
                if (after === 0) {
                    total = page.total;
                    extras = { locations: page.locations, custodians: page.custodians };
                }
                await tx('assets', 'readwrite', (s) => page.assets.forEach((a) => s.put({ k: project + ':' + a.id, project, v: stamp, a })));
                got += page.assets.length;
                els.manifestProgress.value = total ? Math.min(100, Math.round((100 * got) / total)) : 100;
                if (page.next === null) break;
                after = page.next;
            }
            await tx(['assets', 'meta'], 'readwrite', async (assets, meta) => {
                const old = await reqP(assets.index('project').getAll(project));
                old.filter((r) => r.v !== stamp).forEach((r) => assets.delete(r.k));
                meta.put({ k: 'manifest:' + project, at: Date.now(), count: got, ...extras });
            });
            await loadManifest();
            clearSay();
            enableScanning();
            renderTodo();
        } catch (e) {
            say(e.message || 'The download stopped. What was on this device before is unchanged; try again.', 'crit');
        } finally {
            els.download.disabled = false;
            els.manifestProgress.hidden = true;
        }
    }

    /* ---------- sending ---------- */
    async function pendingItems() {
        return (await getAll('queue', 'project', project)).filter((q) => q.status === 'pending').sort((a, b) => a.createdAt - b.createdAt);
    }

    async function refreshCounts() {
        const all = await getAll('queue', 'project', project);
        const pending = all.filter((q) => q.status === 'pending').length;
        els.pending.textContent = String(pending);
        const rejected = all.filter((q) => q.status === 'rejected');
        els.rejected.replaceChildren(
            ...rejected.map((q) =>
                h('li', { class: 'vf-item' },
                    h('div', { class: 'vf-item__head' }, h('strong', { text: q.item.code }), h('span', { class: 'ds-badge ds-badge--crit', text: 'Not counted' })),
                    h('p', { text: q.message }),
                    h('p', { class: 'rg-sub', text: 'Scanned ' + new Date(q.item.verified_at).toLocaleString() + (q.item.notes ? '. Note: ' + q.item.notes : '') + '. Kept here; tell your supervisor.' }),
                ),
            ),
        );
        els.queueNote.textContent = pending ? `${pending} scan${pending === 1 ? ' is' : 's are'} on this device and will be sent when the server can be reached.` : rejected.length ? 'Everything else has been sent. These scans were not counted:' : 'Nothing is waiting.';
        state.scanned = new Set(all.filter((q) => q.status !== 'rejected' && q.item.asset_id).map((q) => q.item.asset_id));
        return pending;
    }

    async function flush() {
        if (state.flushing) return;
        state.flushing = true;
        clearTimeout(state.timer);
        try {
            for (;;) {
                const items = (await pendingItems()).slice(0, batch);
                if (items.length === 0) break;
                if (!navigator.onLine) throw new Error('offline');
                const res = await fetch(syncUrl, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify({ device, items: items.map(({ item: { asset_id: _kept, ...sent } }) => sent) }),
                });
                if (res.status === 401 || res.status === 419) {
                    say('Your sign-in has expired. Nothing is lost: sign in again and the scans on this device will be sent.', 'cau');
                    throw new Error('auth');
                }
                if (res.status === 403) {
                    say('This project is not open to you any more. Your scans are kept on this device.', 'crit');
                    throw new Error('forbidden');
                }
                if (!res.ok) throw new Error('server');
                const body = await res.json();
                const sorted = sortVerdicts(body.results);
                const byKey = new Map(body.results.map((r) => [r.key, r]));
                await tx('queue', 'readwrite', async (s) => {
                    for (const q of items) {
                        const r = byKey.get(q.item.key);
                        if (!r) continue;
                        if (sorted.done.includes(q.item.key)) s.put({ ...q, status: 'done', recordId: r.record_id, doneAt: Date.now() });
                        else if (sorted.rejected.some((x) => x.key === q.item.key)) s.put({ ...q, status: 'rejected', message: r.message });
                    }
                });
                if (sorted.retry.length === items.length) throw new Error('server');
                state.failures = 0;
                els.last.textContent = 'Last sent ' + time(body.at);
                clearSay();
            }
            await sendPhotos();
        } catch (e) {
            if (e.message !== 'auth' && e.message !== 'forbidden') {
                state.failures += 1;
                if (e.message !== 'offline') say('The server could not be reached. Your scans are kept on this device and will be sent again.', 'cau');
                state.timer = setTimeout(flush, backoffSeconds(state.failures) * 1000);
            }
        } finally {
            state.flushing = false;
            await refreshCounts();
            renderTodo();
        }
    }

    async function sendPhotos() {
        const photos = await getAll('photos');
        for (const p of photos) {
            const q = await tx('queue', 'readonly', (s) => reqP(s.get(p.recordKey)));
            if (!q || !q.recordId) continue;
            const form = new FormData();
            form.append('photo', p.blob, 'photo.jpg');
            const res = await fetch(`${photoBase}/${q.recordId}/photos`, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() }, body: form });
            if (res.ok || res.status === 422) await tx('photos', 'readwrite', (s) => s.delete(p.id));
            else break;
        }
    }

    /* ---------- recording a scan ---------- */
    const placeId = () => (els.location.value ? Number(els.location.value) : null);
    const enableScanning = () => {
        const ready = state.assets.length > 0;
        els.code.disabled = !ready;
        els.lookup.disabled = !ready;
        els.code.placeholder = ready ? '' : 'Download the list first';
        if (ready) els.code.focus({ preventScroll: true });
    };

    async function enqueue(item, assetId, photos, matched = null) {
        await tx(['queue', 'photos'], 'readwrite', (q, p) => {
            q.put({ key: item.key, project, item: { ...item, asset_id: assetId }, status: 'pending', createdAt: Date.now() });
            for (const blob of photos) p.add({ recordKey: item.key, blob });
        });
        // asset_id is not sent: the server looks the code up itself. It is kept only so this device can tell what it has scanned.
        els.result.replaceChildren(h('div', { class: 'ds-alert ds-alert--pos', role: 'status' }, h('div', { class: 'ds-alert__body' }, h('div', { text: `Kept on this device: ${matched ? `${matched.n} (${matched.d}), scanned as ${item.code}` : item.code}. ${navigator.onLine ? 'Sending it now.' : 'It will be sent when you have a signal.'}` }))));
        await refreshCounts();
        renderTodo();
        els.code.value = '';
        els.code.focus({ preventScroll: true });
        flush();
    }

    function conditionSelect(id, selected) {
        const select = h('select', { class: 'ds-select st-input', id, name: id });
        select.append(...Array.from(els.conditions.content.querySelectorAll('option')).map((o) => h('option', { value: o.value, text: o.textContent, selected: o.value === selected })));
        return h('div', { class: 'ds-select-wrap' }, select);
    }
    const field = (label, control, hint) => h('div', { class: 'ds-field' }, h('label', { class: 'ds-field__label', for: control.querySelector?.('select, input, textarea')?.id || control.id }, label), control, hint ? h('p', { class: 'ds-field__hint', text: hint }) : null);

    function locationSelect(id, selectedId) {
        const select = h('select', { class: 'ds-select st-input', id, name: id });
        select.append(...Array.from(els.location.options).filter((o) => o.value).map((o) => h('option', { value: o.value, text: o.textContent, selected: Number(o.value) === selectedId })));
        return h('div', { class: 'ds-select-wrap' }, select);
    }

    function showCard(code) {
        const matches = lookup(state.index, code);
        els.result.replaceChildren();
        if (!placeId()) return say('Choose where you are first (step 2), so the scan is recorded in the right place.', 'cau');
        if (matches.length > 1) return els.result.append(h('div', { class: 'ds-alert ds-alert--cau', role: 'alert' }, h('div', { class: 'ds-alert__body' }, h('div', { text: `The code ${code} belongs to ${matches.length} assets: ${matches.map((a) => a.n).join(', ')}. Check the labels; nothing was recorded.` }))));
        clearSay();
        const asset = matches[0] ?? null;
        const already = asset && state.scanned.has(asset.id);
        const photos = [];
        const photoInput = h('input', { class: 'ds-input st-input', id: 'st-photos', type: 'file', accept: 'image/*', capture: 'environment', multiple: true });
        const notes = h('textarea', { class: 'ds-textarea st-input', id: 'st-notes', rows: '2', maxlength: '500' });
        const where = locationSelect('st-found', placeId());
        const cond = conditionSelect('st-condition', asset?.k ?? 'good');
        const custodians = h('select', { class: 'ds-select st-input', id: 'st-custodian' }, h('option', { value: '', text: 'Choose who has it' }), state.custodians.map((c) => h('option', { value: c.id, text: c.name })));
        const same = h('input', { type: 'radio', name: 'st-who', value: 'same', id: 'st-who-same', checked: true });
        const other = h('input', { type: 'radio', name: 'st-who', value: 'other', id: 'st-who-other' });
        const mine = asset?.c ? (state.custodians.find((c) => c.id === asset.c)?.name ?? 'the person on record') : 'nobody on record';
        const form = h('form', { class: 'st-card', onsubmit: async (e) => {
            e.preventDefault();
            const chosen = custodians.value;
            if (asset && other.checked && !chosen) return say('Choose who has the asset, or pick "same person".', 'cau');
            const item = buildItem({
                project, code, outcome: asset ? 'present' : 'unregistered', locationId: where.querySelector('select').value, condition: cond.querySelector('select').value,
                custodianConfirmed: asset ? !other.checked : null, custodianId: other.checked ? chosen : null, notes: notes.value, asset,
            });
            await enqueue(item, asset?.id ?? null, Array.from(photoInput.files), asset);
        } },
            h('h3', { text: asset ? `${asset.n}: ${asset.d}` : `${code} is not in the register` }),
            h('p', { class: 'rg-sub', text: asset ? `On record in ${state.locations.find((l) => l.id === asset.l)?.path ?? 'no place'}, condition ${asset.k}.` : 'It will be recorded as found, and a supervisor will decide what to do about it.' }),
            already ? h('div', { class: 'ds-alert ds-alert--cau', role: 'status' }, h('div', { class: 'ds-alert__body' }, h('div', { text: 'You have already scanned this one in this project. Recording it again replaces that result.' }))) : null,
            field('Found in', where),
            field('Condition', cond),
            asset ? h('fieldset', { class: 'st-who' }, h('legend', { text: 'Who has it?' }),
                h('label', { class: 'ds-choice', for: 'st-who-same' }, same, h('span', { class: 'ds-choice__text' }, h('span', { class: 'ds-choice__label', text: 'Still ' + mine }))),
                h('label', { class: 'ds-choice', for: 'st-who-other' }, other, h('span', { class: 'ds-choice__text' }, h('span', { class: 'ds-choice__label', text: 'Someone else' }))),
                field('Who', custodians)) : null,
            field('Note (optional)', notes),
            field('Photographs (optional)', photoInput, 'Up to four. They are sent when there is a signal.'),
            h('div', { class: 'rg-actions' },
                h('button', { class: 'ds-btn ds-btn--primary ds-btn--md', type: 'submit', text: asset ? 'Record it' : 'Record as found' }),
                h('button', { class: 'ds-btn ds-btn--quiet ds-btn--md', type: 'button', text: 'Cancel', onclick: () => { els.result.replaceChildren(); els.code.focus(); } }),
            ),
        );
        els.result.append(form);
        form.scrollIntoView({ block: 'nearest' });
        els.result.focus({ preventScroll: true });
    }

    function handleCode(raw) {
        const code = normaliseCode(raw);
        if (!code) return;
        showCard(code);
    }

    /* ---------- the checklist ---------- */
    function renderTodo() {
        const place = placeId();
        if (!state.assets.length) return;
        if (!place) {
            els.todo.replaceChildren();
            els.todoNote.textContent = 'Choose a location to see what should be there.';
            return;
        }
        const list = todoList(state.assets, { placeIds: placeAndChildren(state.locations, place), departmentId: els.department.value || null, scanned: state.scanned });
        els.todoNote.textContent = list.length ? `${list.length.toLocaleString()} still to find here${list.length > 100 ? ' (the first 100 are shown)' : ''}.` : 'Everything on record for this place has been scanned.';
        els.todo.replaceChildren(...list.slice(0, 100).map((a) => {
            // The button says which asset it is about, to a screen reader as well as to the eye (EA round 2).
            const ask = h('button', { class: 'ds-btn ds-btn--quiet ds-btn--sm', type: 'button', text: 'Not found', 'aria-label': `Not found: ${a.n}, ${a.d}` });
            ask.addEventListener('click', async () => {
                if (!ask.dataset.sure) {
                    ask.dataset.sure = '1';
                    ask.textContent = 'Confirm: not found';
                    ask.setAttribute('aria-label', `Confirm not found: ${a.n}, ${a.d}`);
                    return;
                }
                await enqueue(buildItem({ project, code: a.n, outcome: 'not_found', locationId: place, asset: a }), a.id, [], a);
            });
            return h('li', { class: 'st-todo__row' }, h('span', {}, h('strong', { text: a.n }), ' ', a.d), ask);
        }));
    }

    /* ---------- devices: camera and serial reader ---------- */
    async function startCamera() {
        if (!('BarcodeDetector' in window) || !navigator.mediaDevices?.getUserMedia) return;
        try {
            const stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
            const detector = new window.BarcodeDetector();
            els.video.srcObject = stream;
            await els.video.play();
            els.cameraBox.hidden = false;
            let last = '';
            let lastAt = 0;
            const timer = setInterval(async () => {
                try {
                    const found = await detector.detect(els.video);
                    const value = found[0]?.rawValue;
                    if (value && (value !== last || Date.now() - lastAt > 2500)) {
                        last = value;
                        lastAt = Date.now();
                        handleCode(value);
                    }
                } catch { /* a frame that cannot be read is skipped */ }
            }, 300);
            state.cameraStop = () => { clearInterval(timer); stream.getTracks().forEach((t) => t.stop()); els.cameraBox.hidden = true; state.cameraStop = null; };
        } catch {
            say('The camera could not be opened. Check that this site may use it, or type the code instead.', 'cau');
        }
    }

    async function connectSerial() {
        try {
            const port = await navigator.serial.requestPort();
            await port.open({ baudRate: 9600 });
            state.serial = port;
            els.note.textContent = 'RFID reader connected. Each tag it reads is looked up like a typed code.';
            const reader = port.readable.pipeThrough(new TextDecoderStream()).getReader();
            let buffer = '';
            for (;;) {
                const { value, done } = await reader.read();
                if (done) break;
                buffer += value;
                const lines = buffer.split(/[\r\n]+/);
                buffer = lines.pop() ?? '';
                lines.forEach(handleCode);
            }
        } catch {
            els.note.textContent = 'The reader was not connected. Typed and camera scans still work.';
        }
    }

    /* ---------- wiring ---------- */
    const online = () => { els.net.textContent = navigator.onLine ? 'Online' : 'Offline: scans are kept on this device'; els.net.dataset.online = navigator.onLine ? 'yes' : 'no'; };
    window.addEventListener('online', () => { online(); flush(); });
    window.addEventListener('offline', online);
    els.syncNow.addEventListener('click', () => { state.failures = 0; flush(); });
    els.download.addEventListener('click', download);
    els.form.addEventListener('submit', (e) => { e.preventDefault(); handleCode(els.code.value); });
    els.location.addEventListener('change', () => { try { sessionStorage.setItem('assets.station.place.' + project, els.location.value); } catch { /* optional */ } renderTodo(); });
    els.department.addEventListener('change', renderTodo);
    els.cameraStop.addEventListener('click', () => state.cameraStop?.());
    els.camera.addEventListener('click', startCamera);
    els.serial.addEventListener('click', connectSerial);
    if ('BarcodeDetector' in window && navigator.mediaDevices?.getUserMedia) els.camera.hidden = false;
    if ('serial' in navigator) els.serial.hidden = false;
    if (els.camera.hidden && els.serial.hidden) els.note.textContent = 'This browser cannot use the camera or a serial reader. A barcode or RFID reader that types (most do) works as it is.';

    online();
    try {
        const saved = sessionStorage.getItem('assets.station.place.' + project);
        if (saved && els.location.querySelector(`option[value="${saved}"]`)) els.location.value = saved;
    } catch { /* optional */ }

    if ('serviceWorker' in navigator) navigator.serviceWorker.register('/station-sw.js', { scope: '/verification/' }).catch(() => {});

    db.then(async () => {
        const have = await loadManifest();
        if (have) enableScanning();
        await refreshCounts();
        renderTodo();
        if ((await pendingItems()).length) flush();
    }).catch((e) => say(e.message || 'This browser cannot keep scans on the device, so the station cannot run here.', 'crit'));
}
