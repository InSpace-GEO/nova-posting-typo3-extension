// Non-admin "setup user" (granted the NOVA modules, DB mount on the news folder only).
// Also seed "siteb-editor" (OTHER_SITE_USER_UID, default 11): a non-admin whose DB mount is the second site's root.
// Checks what it can do, and that forged requests outside its access are refused.
// Run: docker run ... node setup-user.mjs   (see run.sh). Needs the setup user + second site seeded.
import net from 'node:net';
import { chromium } from 'playwright';
const PORT = Number(process.env.TYPO3_PORT ?? 8080);
const BASE = `http://localhost:${PORT}`;
const OTHER_SITE_NEWS = process.env.OTHER_SITE_NEWS ?? '2';
net.createServer((c) => { const u = net.connect(80, process.env.TYPO3_HOST ?? 'typo3'); c.pipe(u); u.pipe(c); u.on('error', () => c.destroy()); c.on('error', () => u.destroy()); }).listen(PORT);
let failures = 0;
const check = (name, ok, detail = '') => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ' — ' + detail : ''}`); if (!ok) failures++; };
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
page.on('pageerror', (e) => console.log('PAGEERROR', e.message));
await page.goto(`${BASE}/typo3/`);
await page.fill('#t3-username', process.env.TYPO3_USER ?? 'setup');
await page.fill('#t3-password', process.env.TYPO3_PASS ?? 'Setup-Poc-2026!');
await Promise.all([page.waitForLoadState('networkidle'), page.click('#t3-login-submit')]);
const settle = async (ms = 1200) => { await page.waitForTimeout(ms); await page.waitForLoadState('networkidle'); };
const app = page.frameLocator('iframe[name="list_frame"]');
const flash = async () => (await app.locator('.alert, .callout, typo3-notification-message').allInnerTexts().catch(() => [])).join(' | ') + ' ' + (await page.locator('typo3-notification-message').allInnerTexts().catch(() => [])).join(' | ');
const body = async () => app.locator('body').innerText();
// The list frame URL (with TYPO3's route token) for a module.
const moduleUrl = async (id) => { await page.goto(`${BASE}/typo3/module/nova/${id}`); await settle(); return page.frame({ name: 'list_frame' }).url(); };

// 1. Module menu
await settle();
const menu = await page.locator('[data-modulemenu-identifier]').evaluateAll((els) => els.map((e) => e.getAttribute('data-modulemenu-identifier')));
check('menu shows NOVA Layouts', menu.includes('nova_layouts'), menu.filter((m) => m.startsWith('nova')).join(','));
check('menu shows NOVA connection', menu.includes('nova_connection'));

// 2. Layouts: destination lists only the own site
const layoutsUrl = await moduleUrl('layouts');
await app.locator('text=Start a layout').click(); await settle();
const siteOptions = await app.locator('select[name=site] option, input[name=site]').evaluateAll((els) => els.map((e) => e.value));
check('destination offers only own site', siteOptions.length >= 1 && !siteOptions.includes('siteb'), siteOptions.join(','));
await app.locator('input[name=destination][value=news]').check();
await app.locator('button:has-text("Continue")').click(); await settle();
const design = await body();
check('design lists own news', design.includes('Fensterreinigung'));
check('design hides other site news', !design.includes('Secret Site B'));

// 3. Forged: example from the other site
const useHref = await app.locator('tr:has-text("Zweiter Artikel") >> text=Use this design').getAttribute('href');
const forgedExample = new URL(useHref, BASE); forgedExample.searchParams.set('example', OTHER_SITE_NEWS);
await page.frame({ name: 'list_frame' }).goto(forgedExample.href); await settle();
let text = await body();
check('forged example refused', text.includes('Choose an example from this site') && !text.includes('Secret Site B'), text.slice(0, 160).replace(/\s+/g, ' '));
// 4. Forged: other site
const forgedSite = new URL(useHref, BASE); forgedSite.searchParams.set('site', 'siteb');
await page.frame({ name: 'list_frame' }).goto(forgedSite.href); await settle();
text = await body();
check('forged site refused', text.includes('You do not have access to this TYPO3 site'));

// 5. Real flow: own example, forged storage_pid on save, then sync
await page.frame({ name: 'list_frame' }).goto(new URL(useHref, BASE).href); await settle(3000);
await app.locator('form:has(button:has-text("Save layout"))').evaluate((f) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = 'storage_pid'; i.value = '8'; f.appendChild(i); });
await app.locator('button:has-text("Save layout")').click(); await settle(2000);
text = await body();
check('setup user saves layout', /Saved locally as revision/.test(text + await flash()));
await app.locator('button:has-text("Sync as")').click(); await settle(2500);
text = await body();
check('setup user syncs layout', /Synchronized revision/.test(text + await flash()), (await flash()).slice(0, 160));

// 6. Connection screen
await moduleUrl('connection');
text = await body();
check('connection shows own site', text.includes('main'));
check('connection hides other site', !text.includes('siteb'));
const users = await app.locator('select[name=posting_be_user] option').evaluateAll((els) => els.map((e) => e.textContent.trim()));
check('posting user list has no admin', !users.some((u) => /admin/.test(u)), users.join(','));
check('posting user list has not the own account', !users.some((u) => u.startsWith(process.env.TYPO3_USER ?? 'setup')), users.join(','));
// "nova" is mounted on the site root: offered only when the setup user's own DB mounts include it (EXPECT_NOVA=0: mounted lower).
const expectNova = process.env.EXPECT_NOVA !== '0';
check(expectNova ? 'posting user inside own mounts offered' : 'posting user mounted above own mounts not offered',
  users.some((u) => u.startsWith('nova')) === expectNova, users.join(','));
// Forged: own account as posting user
await app.locator('select[name=posting_be_user]').evaluate((s, uid) => { const o = document.createElement('option'); o.value = uid; o.textContent = 'self'; s.appendChild(o); s.value = uid; }, process.env.OWN_UID ?? '10');
await app.locator('button:has-text("Save NOVA connection")').click(); await settle(2000);
check('own account as posting user refused', (await body()).includes('not an admin'));
await moduleUrl('connection');
// Forged admin posting user
await app.locator('select[name=posting_be_user]').evaluate((s) => { const o = document.createElement('option'); o.value = '1'; o.textContent = 'forged'; s.appendChild(o); s.value = '1'; });
await app.locator('button:has-text("Save NOVA connection")').click(); await settle(2000);
text = await body();
check('admin posting user refused', text.includes('not an admin'));
// A user whose page access lies in a site the setup user can't use: not offered, and refused when forged
check('posting user list has no user of another site', !users.some((u) => u.startsWith('siteb-editor')), users.join(','));
await moduleUrl('connection');
await app.locator('select[name=posting_be_user]').evaluate((s, uid) => { const o = document.createElement('option'); o.value = uid; o.textContent = 'forged'; s.appendChild(o); s.value = uid; }, process.env.OTHER_SITE_USER_UID ?? '11');
await app.locator('button:has-text("Save NOVA connection")').click(); await settle(2000);
check('posting user of another site refused', (await body()).includes('DB mounts inside your own'));
// The form needs a posting user from the list, so the saves below only run when one is offered.
if (expectNova) {
await moduleUrl('connection');
// URL change with blank secrets
await app.locator('input[name=base_url]').fill('https://evil.example.com');
await app.locator('button:has-text("Save NOVA connection")').click(); await settle(2000);
text = await body();
check('URL change without secrets refused', text.includes('enter the API token and webhook signing secret again'));
// Normal save still works
await moduleUrl('connection');
await app.locator('button:has-text("Save NOVA connection")').click(); await settle(2000);
text = await body();
check('unchanged save works', text.includes('Connection saved'));
}

await browser.close();
console.log(failures ? `${failures} FAILED` : 'ALL PASSED');
process.exit(failures ? 1 : 0);
