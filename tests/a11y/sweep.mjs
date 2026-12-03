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
const HEIGHT = { 1440: 900, 768: 1024, 390: 844 };
const BASE = process.env.A11Y_URL;
if (!BASE) { console.error('Set A11Y_URL (tests/a11y/run.sh does).'); process.exit(2); }
if (SHOTS) mkdirSync(SHOTS, { recursive: true });

const PEOPLE = {
    guest: { pages: ['/', '/login', '/forgot-password', '/cookies', '/terms-of-service', '/privacy-policy', '/no-such-page'] },
    member: { user: 'demo@assets-demo.test', pages: ['/dashboard', '/user/profile', '/teams/create', '/assets'] },
    admin: {
        user: 'admin@assets-demo.test',
        pages: ['/dashboard', '/assets', '/assets?q=laptop', '/assets/1', '/assets/new', '/assets/1/edit', '/approvals', '/structure/departments', '/structure/cost-centres', '/structure/locations',
            '/structure/categories', '/structure/custodians', '/structure/departments/new', '/structure/departments/1/edit', '/access', '/audit', '/imports', '/imports/new', '/imports/1', '/imports/1/mapping', '/quality'],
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
await browser.close();

if (process.env.A11Y_REPORT) writeFileSync(process.env.A11Y_REPORT, JSON.stringify({ states, results }, null, 2));
const blocking = results.filter((r) => BLOCKING.has(r.impact));
for (const r of results) console.log(`${BLOCKING.has(r.impact) ? 'FAIL' : 'note'}  ${r.who} ${r.width}px ${r.theme} ${r.path}: ${r.id} (${r.impact}, ${r.nodes}) ${r.help}`);
console.log(`\n${states} states checked, ${blocking.length} blocking violation(s), ${results.length - blocking.length} other.`);
process.exit(blocking.length ? 1 : 0);
