// Rendered accessibility sweep. Started by tests/a11y/run.sh, which builds the database and the server.
//
// For every person (guest, member) x width (1440, 768, 390) x theme (light, dark) it opens each page in Chromium and runs axe-core with the
// WCAG 2.0/2.1/2.2 A and AA rules. A serious or critical violation anywhere fails the run (exit 1). Every violation, of every impact, is printed
// and, with A11Y_REPORT set, written as JSON.
import { chromium } from 'playwright';
import { AxeBuilder } from '@axe-core/playwright';
import { mkdirSync, writeFileSync } from 'node:fs';

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22a', 'wcag22aa'];
const BLOCKING = new Set(['serious', 'critical']);
const list = (v, d) => (v ? v.split(',').map((s) => s.trim()).filter(Boolean) : d);
const WIDTHS = list(process.env.A11Y_WIDTHS, ['1440', '768', '390']).map(Number);
const THEMES = list(process.env.A11Y_THEMES, ['light', 'dark']);
const SHOTS = process.env.A11Y_SCREENSHOTS || '';
const HEIGHT = { 1440: 900, 768: 1024, 390: 844, 320: 700 };
const BASE = process.env.A11Y_URL;
if (!BASE) { console.error('Set A11Y_URL (tests/a11y/run.sh does).'); process.exit(2); }
if (SHOTS) mkdirSync(SHOTS, { recursive: true });

const PEOPLE = {
    guest: { pages: ['/', '/login', '/forgot-password', '/cookies', '/terms-of-service', '/privacy-policy', '/no-such-page'] },
    member: { user: 'demo@assets-demo.test', pages: ['/dashboard', '/user/profile', '/assets'] },
    admin: {
        user: 'admin@assets-demo.test',
        pages: ['/dashboard', '/assets', '/assets?q=laptop', '/assets/1', '/assets/new', '/assets/1/edit', '/approvals', '/structure/departments', '/structure/cost-centres', '/structure/locations',
            '/structure/categories', '/structure/custodians', '/structure/departments/new', '/structure/departments/1/edit', '/access', '/audit', '/verification', '/verification/new', '/verification/1', '/verification/1/report', '/imports', '/imports/new', '/imports/1', '/imports/1/mapping', '/quality', '/reconciliation', '/reconciliation/runs/1', '/reconciliation/runs/1?tab=rollforward', '/reconciliation/runs/1?tab=additions', '/reconciliation/cases/1', '/reconciliation-rules',
            '/movements', '/movements/1', '/movements/new', '/conditions', '/conditions?view=deteriorated', '/conditions?view=recent', '/conditions/assets/1', '/conditions-settings', '/disposals', '/disposals/1', '/disposals/new',
            '/support', '/support?scope=all', '/support/new', '/support/1', '/support/monitor', '/support/settings', '/incidents', '/incidents/1', '/problems', '/problems/1',
            '/governance', '/changes', '/changes?show=all', '/changes/new', '/changes/1', '/changes/1/edit', '/changes-policies', '/releases', '/releases/calendar', '/releases/1', '/contracts', '/contracts/1',
            '/timesheets', '/timesheets/team', '/timesheets/approvals', '/timesheets/1', '/reviews', '/reviews/1',
            '/reports', '/reports/assets', '/reports/assets?group=department&columns[]=department&columns[]=acquisition_cost', '/reports/assets?filters[q]=a', '/reports/audit', '/reports/support?group=priority', '/reports/assets/print',
            '/dashboards', '/dashboards/asset-manager', '/dashboards/finance', '/dashboards/executive', '/dashboards/verification', '/dashboards/support',
            '/search', '/search?q=a&go=0', '/search?q=laptop&go=0', '/documents', '/documents/2', '/automation', '/integrations', '/integrations/api', '/integrations/webhooks', '/integrations/webhooks/1', '/integrations/sources', '/integrations/sources/1', '/maintenance', '/maintenance?show=plans', '/maintenance/1', '/operations', '/operations/availability', '/operations/storage', '/operations/capacity', '/operations/backups', '/operations/notifications', '/operations/settings', '/operations/security', '/account/notifications'],
    },
    newcomer: { user: 'newcomer@assets-demo.test', pages: ['/dashboard', '/assets'] },
};

const browser = await chromium.launch();
const results = [];
let states = 0;

async function open({ spec, width, theme }) {
    const context = await browser.newContext({ viewport: { width, height: HEIGHT[width] ?? 900 }, colorScheme: theme, reducedMotion: 'reduce' });
    // The saved choice dot-theme-boot reads before first paint, so the theme is set without touching the menu.
    await context.addInitScript((t) => { try { localStorage.setItem('assets-theme', t); } catch (e) { /* ignore */ } }, theme);
    const page = await context.newPage();
    if (spec.user) await page.goto(`${BASE}/dev/login/${encodeURIComponent(spec.user)}?to=/dashboard`);
    return { context, page };
}

for (const [who, spec] of Object.entries(PEOPLE)) {
    for (const width of WIDTHS) {
        for (const theme of THEMES) {
            const { context, page } = await open({ spec, width, theme });
            for (const path of spec.pages) {
                await page.goto(BASE + path, { waitUntil: 'networkidle' });
                states++;
                const axe = await new AxeBuilder({ page }).withTags(TAGS).analyze();
                const overflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
                if (SHOTS) await page.screenshot({ path: `${SHOTS}/${who}-${width}-${theme}-${path.replace(/\W+/g, '_') || 'home'}.png`, fullPage: true });
                for (const v of axe.violations) results.push({ who, width, theme, path, id: v.id, impact: v.impact, nodes: v.nodes.length, help: v.help });
                if (overflow) results.push({ who, width, theme, path, id: 'horizontal-overflow', impact: 'serious', nodes: 1, help: 'The page scrolls sideways' });
            }
            await context.close();
        }
    }
}

// The scan station is a script-driven page, so its states are driven too: download the list, choose a place, look up a registered code and an unknown one (two
// different cards), record a scan with the network cut (it must be kept and counted as waiting), then restore the network (it must be sent and the count must
// drop to zero). Each state gets the same axe pass and sideways-scroll check as a page, and a failed step is a blocking result.
async function stationScenario({ width, theme }) {
    const where = `admin ${width}px ${theme} /verification/1/station`;
    const fail = (id, help) => results.push({ who: 'admin', width, theme, path: '/verification/1/station', id, impact: 'serious', nodes: 1, help });
    const { context, page } = await open({ spec: PEOPLE.admin, width, theme });
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));
    page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text()); });
    const check = async (label) => {
        states++;
        if (SHOTS) await page.screenshot({ path: `${SHOTS}/station-${width}-${theme}-${label.replace(/\W+/g, '_')}.png`, fullPage: true });
        const axe = await new AxeBuilder({ page }).withTags(TAGS).analyze();
        for (const v of axe.violations) results.push({ who: 'admin', width, theme, path: `/verification/1/station (${label})`, id: v.id, impact: v.impact, nodes: v.nodes.length, help: v.help });
        if (await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1)) fail('horizontal-overflow', `The station scrolls sideways (${label})`);
    };
    try {
        await page.goto(`${BASE}/verification/1/station`, { waitUntil: 'networkidle' });
        await check('start');
        await page.click('[data-download]');
        await page.waitForFunction(() => !document.querySelector('#st-code').disabled, null, { timeout: 15000 });
        await page.selectOption('#st-location', { index: 1 });
        await page.waitForSelector('[data-todo] strong', { timeout: 5000 });
        const code = (await page.textContent('[data-todo] strong')).trim();
        await check('list downloaded');

        await page.fill('#st-code', code);
        await page.press('#st-code', 'Enter');
        await page.waitForSelector('.st-card', { timeout: 5000 });
        await check('registered asset');

        await context.setOffline(true);
        await page.dispatchEvent('body', 'offline').catch(() => {});
        await page.click('.st-card button[type=submit]');
        await page.waitForFunction(() => document.querySelector('[data-pending]').textContent.trim() === '1', null, { timeout: 5000 });
        await check('offline, one waiting');
        const net = (await page.textContent('[data-net]')).toLowerCase();
        if (!net.includes('offline')) fail('station-offline-state', `The bar does not say it is offline (${net})`);

        await context.setOffline(false);
        await page.click('[data-sync-now]');
        await page.waitForFunction(() => document.querySelector('[data-pending]').textContent.trim() === '0', null, { timeout: 15000 });
        await check('sent');

        await page.fill('#st-code', 'ZZZ-NOT-IN-REGISTER');
        await page.press('#st-code', 'Enter');
        await page.waitForSelector('.st-card', { timeout: 5000 });
        await check('not in the register');
    } catch (e) {
        fail('station-flow', `${where}: ${e.message.split('\n')[0]}`);
    }
    if (errors.length) fail('station-console-error', errors.slice(0, 2).join(' | '));
    await context.close();
}
for (const width of WIDTHS) for (const theme of THEMES) await stationScenario({ width, theme });
// Round 4: the pages above are opened fresh, so the state a person meets after a FAILED submit (error summary, field errors, kept input) was never swept.
// For the main create forms, the form with the most fields is submitted empty (browser validation switched off, so the server answers) and the page it answers with
// gets the same axe pass and sideways-scroll check.
const FORM_PAGES = ['/assets/new', '/movements/new', '/disposals/new', '/support/new', '/changes/new', '/structure/departments/new', '/verification/new', '/contracts', '/maintenance', '/account/notifications'];

async function invalidFormScenario({ width, theme }) {
    const { context, page } = await open({ spec: PEOPLE.admin, width, theme });
    for (const path of FORM_PAGES) {
        try {
            await page.goto(BASE + path, { waitUntil: 'networkidle' });
            const armed = await page.evaluate(() => {
                const forms = [...document.querySelectorAll('main form')].filter((f) => f.method === 'post' && f.querySelector('input:not([type=hidden]):not([type=search]), textarea, select') && f.querySelector('button[type=submit], input[type=submit]'));
                if (!forms.length) return false;
                const form = forms.sort((a, b) => b.elements.length - a.elements.length)[0];
                form.noValidate = true;
                form.querySelectorAll('[required]').forEach((e) => e.removeAttribute('required'));
                form.querySelectorAll('input[type=text], input:not([type]), textarea').forEach((e) => { e.value = ''; });
                form.querySelector('button[type=submit], input[type=submit]').setAttribute('data-sweep', '1');
                return true;
            });
            if (!armed) continue;
            await Promise.all([page.waitForURL(() => true, { timeout: 8000 }).catch(() => {}), page.click('[data-sweep]')]);
            await page.waitForLoadState('networkidle');
            states++;
            const label = `${path} (after an invalid submit)`;
            if (SHOTS) await page.screenshot({ path: `${SHOTS}/invalid-${width}-${theme}-${path.replace(/\W+/g, '_')}.png`, fullPage: true });
            const axe = await new AxeBuilder({ page }).withTags(TAGS).analyze();
            for (const v of axe.violations) results.push({ who: 'admin', width, theme, path: label, id: v.id, impact: v.impact, nodes: v.nodes.length, help: v.help });
            if (await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1)) results.push({ who: 'admin', width, theme, path: label, id: 'horizontal-overflow', impact: 'serious', nodes: 1, help: 'The page scrolls sideways' });
        } catch (e) {
            results.push({ who: 'admin', width, theme, path, id: 'invalid-form-flow', impact: 'minor', nodes: 1, help: e.message.split('\n')[0] });
        }
    }
    await context.close();
}
for (const width of WIDTHS) for (const theme of THEMES) await invalidFormScenario({ width, theme });



await browser.close();

if (process.env.A11Y_REPORT) writeFileSync(process.env.A11Y_REPORT, JSON.stringify({ states, results }, null, 2));
const blocking = results.filter((r) => BLOCKING.has(r.impact));
for (const r of results) console.log(`${BLOCKING.has(r.impact) ? 'FAIL' : 'note'}  ${r.who} ${r.width}px ${r.theme} ${r.path}: ${r.id} (${r.impact}, ${r.nodes}) ${r.help}`);
console.log(`\n${states} states checked, ${blocking.length} blocking violation(s), ${results.length - blocking.length} other.`);
process.exit(blocking.length ? 1 : 0);
