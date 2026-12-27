/*
 * Dot.Assets interface behaviours. No framework: every behaviour is driven by data attributes in the ds components, through delegated
 * events, so it keeps working after Livewire morphs the page.
 */

const root = document.documentElement;
const $$ = (sel, ctx = document) => Array.from(ctx.querySelectorAll(sel));

/* Password reveal (ds.input with reveal): the button beside the field swaps type="password" and type="text". It keeps the caret, announces its state, and puts the field back on form submit. */
document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-reveal]');
    if (!b) return;
    const input = document.getElementById(b.getAttribute('data-reveal'));
    if (!input) return;
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    b.setAttribute('aria-pressed', show ? 'true' : 'false');
    b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
});

/* Theme (R-52): the choice is dot-ui's. dot-nav.js stores it under "assets-theme" and puts class "dark" and data-theme="light|dark" on <html> (dot-theme-boot.js does the same before first paint); the
   account menu's Light / Dark / System buttons and the icon buttons below ([data-theme-toggle]: the signed-out header, the sign-in pages, the phone menu) all go through DotNav.setTheme(). */
const effectiveTheme = () => {
    if (root.classList.contains('dark')) return 'dark';
    if (root.getAttribute('data-theme') === 'light') return 'light';
    return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
};
const syncThemeButtons = () => $$('[data-theme-toggle]').forEach((b) => b.setAttribute('aria-pressed', effectiveTheme() === 'dark' ? 'true' : 'false'));
document.addEventListener('click', (e) => {
    if (!e.target.closest('[data-theme-toggle]')) return;
    const next = effectiveTheme() === 'dark' ? 'light' : 'dark';
    if (window.DotNav && window.DotNav.setTheme) window.DotNav.setTheme(next);
    else { root.classList.toggle('dark', next === 'dark'); root.setAttribute('data-theme', next); try { localStorage.setItem('assets-theme', next); } catch (err) { /* private mode: for this page only */ } }
    syncThemeButtons();
});
document.addEventListener('dot:theme', syncThemeButtons);
syncThemeButtons();

/* Dialog and drawer (ds.dialog, ds.confirm-dialog, the phone menu): <dialog> + showModal() gives the focus trap, Esc and an inert page. */
document.addEventListener('click', (e) => {
    const open = e.target.closest('[data-dialog-open]');
    if (open) {
        const d = document.getElementById(open.getAttribute('data-dialog-open'));
        if (d && typeof d.showModal === 'function' && !d.open) { d.showModal(); d.dataset.returnTo = ''; d._opener = open; }
        return;
    }
    const close = e.target.closest('[data-dialog-close]');
    if (close) { const d = close.closest('dialog'); if (d) d.close(); return; }
    if (e.target instanceof HTMLDialogElement && e.target.open && !e.target.hasAttribute('data-modal-lock')) {
        const r = e.target.getBoundingClientRect();
        if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) e.target.close();
    }
});
document.addEventListener('close', (e) => { const d = e.target; if (d instanceof HTMLDialogElement && d._opener) d._opener.focus(); }, true);
$$('dialog[data-open-on-load]').forEach((d) => { if (!d.open) d.showModal(); });

/* Dropdown and mega panel (ds.dropdown, the category menu): a button with aria-controls toggles a panel; Esc and an outside click close it. */
function closeDisclosures(except) {
    $$('[data-disclosure][aria-expanded="true"]').forEach((b) => {
        if (b === except) return;
        b.setAttribute('aria-expanded', 'false');
        const p = document.getElementById(b.getAttribute('aria-controls'));
        if (p) p.hidden = true;
    });
}
document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-disclosure]');
    if (!b) { if (!e.target.closest('[data-disclosure-panel]')) closeDisclosures(); return; }
    const p = document.getElementById(b.getAttribute('aria-controls'));
    const open = b.getAttribute('aria-expanded') === 'true';
    closeDisclosures(b);
    b.setAttribute('aria-expanded', open ? 'false' : 'true');
    if (p) { p.hidden = open; if (!open) { const first = p.querySelector('a,button'); if (first && e.detail === 0) first.focus(); } }
});
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        const openBtn = document.querySelector('[data-disclosure][aria-expanded="true"]');
        if (openBtn) { closeDisclosures(); openBtn.focus(); }
    }
    const item = e.target.closest && e.target.closest('[data-disclosure-panel] [role="menuitem"]');
    if (item && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
        const items = $$('[role="menuitem"]', item.closest('[data-disclosure-panel]'));
        const i = items.indexOf(item) + (e.key === 'ArrowDown' ? 1 : -1);
        (items[(i + items.length) % items.length] || item).focus();
        e.preventDefault();
    }
});

/* Tabs (ds.tabs): roving tabindex, arrow keys, panels shown by aria-selected. */
document.addEventListener('click', (e) => {
    const tab = e.target.closest('[role="tab"]');
    if (!tab) return;
    selectTab(tab);
});
document.addEventListener('keydown', (e) => {
    const tab = e.target.closest && e.target.closest('[role="tab"]');
    if (!tab || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return;
    const tabs = $$('[role="tab"]', tab.closest('[role="tablist"]'));
    let i = tabs.indexOf(tab);
    if (e.key === 'ArrowRight') i = (i + 1) % tabs.length;
    if (e.key === 'ArrowLeft') i = (i - 1 + tabs.length) % tabs.length;
    if (e.key === 'Home') i = 0;
    if (e.key === 'End') i = tabs.length - 1;
    selectTab(tabs[i]); tabs[i].focus(); e.preventDefault();
});
function selectTab(tab) {
    const list = tab.closest('[role="tablist"]');
    $$('[role="tab"]', list).forEach((t) => {
        const on = t === tab;
        t.setAttribute('aria-selected', on ? 'true' : 'false');
        t.tabIndex = on ? 0 : -1;
        const p = document.getElementById(t.getAttribute('aria-controls'));
        if (p) p.hidden = !on;
    });
}
// Panels start visible so nothing is lost without script; with script, only the selected tab's panel shows.
$$('[role="tablist"]').forEach((list) => { const on = $$('[role="tab"]', list).find((t) => t.getAttribute('aria-selected') === 'true'); if (on) selectTab(on); });

/* Toasts (ds.toasts): flash messages dismiss themselves after 6 seconds unless they are errors. */
function dismissToast(t) { t.classList.add('is-leaving'); setTimeout(() => t.remove(), 160); }
$$('.ds-toast[data-autodismiss]').forEach((t) => setTimeout(() => dismissToast(t), 6000));
document.addEventListener('click', (e) => { const c = e.target.closest('[data-toast-close]'); if (c) dismissToast(c.closest('.ds-toast')); });
window.assetsToast = (message, tone = 'pos') => {
    const host = document.querySelector('.ds-toasts'); if (!host) return;
    const t = document.createElement('div'); t.className = 'ds-toast' + (tone === 'crit' ? ' ds-toast--crit' : ''); t.setAttribute('role', tone === 'crit' ? 'alert' : 'status');
    const span = document.createElement('span'); span.textContent = message; t.append(span);
    host.append(t); if (tone !== 'crit') setTimeout(() => dismissToast(t), 6000);
};

/* Auto-submit (ds.sort-select) and double-submit lock (every form with a data-ds-lock button). */
document.addEventListener('change', (e) => { const el = e.target.closest && e.target.closest('[data-autosubmit]'); if (el && el.form) el.form.requestSubmit(); });
document.addEventListener('submit', (e) => {
    const f = e.target; if (!(f instanceof HTMLFormElement) || f.dataset.submitted) return;
    const btn = f.querySelector('[data-ds-lock]'); if (!btn) return;
    f.dataset.submitted = '1'; setTimeout(() => { delete f.dataset.submitted; }, 4000);
});

/* Alert dismiss (ds.alert with dismissible). */
document.addEventListener('click', (e) => { const c = e.target.closest('[data-alert-close]'); if (c) c.closest('.ds-alert')?.remove(); });

/* Confirm before a destructive form (data-confirm="Say what will happen"). Pages built on the kit use ds.confirm-dialog instead; this keeps the older forms working under a strict CSP. */
document.addEventListener('submit', (e) => {
    const f = e.target;
    if (f instanceof HTMLFormElement && f.dataset.confirm && !window.confirm(f.dataset.confirm)) { e.preventDefault(); e.stopImmediatePropagation(); }
}, true);

/* Import progress (P2): a page with data-poll-url asks for the batch's state every two seconds while it is checking or importing, shows the row count, and reloads once the state changes. */
(() => {
    const page = document.querySelector('[data-poll-url]');
    if (!page || !window.fetch) return;
    const url = page.getAttribute('data-poll-url');
    const was = page.getAttribute('data-poll-status');
    const done = page.querySelector('[data-poll-done]');
    const phase = page.querySelector('[data-poll-phase]');
    const tick = () => {
        fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then((r) => (r.ok ? r.json() : Promise.reject(r.status)))
            .then((s) => {
                if (s.status !== was) { window.location.reload(); return; }
                if (done) done.textContent = Number(s.done).toLocaleString('en-ZA');
                if (phase && s.phase) phase.textContent = s.phase;
                setTimeout(tick, 2000);
            })
            .catch(() => setTimeout(tick, 5000));
    };
    setTimeout(tick, 2000);
})();

/* After a refused submit the form page comes back (a redirect) with its problems on it. Put focus on the first problem, so a keyboard or screen-reader user starts there and
   not on the top of the page (round 3 review): the first field marked invalid, else the first error alert in the page. A page reached any other way keeps its own focus. */
(function () {
    const nav = (performance.getEntriesByType && performance.getEntriesByType('navigation')[0]) || null;
    if (!nav || !(nav.redirectCount > 0)) return;
    const active = document.activeElement;
    if (active && active !== document.body && active !== document.documentElement) return;
    const target = document.querySelector('main [aria-invalid="true"]') || document.querySelector('main .ds-alert--crit[role="alert"]');
    if (!target) return;
    if (!target.matches('input,select,textarea,button,a')) target.setAttribute('tabindex', '-1');
    target.focus();
})();

/* The scan station (P3) is a separate chunk, fetched only on its own page. */
if (document.querySelector('[data-station]')) import('./station.js');
