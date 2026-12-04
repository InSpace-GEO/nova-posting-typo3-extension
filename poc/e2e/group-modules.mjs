// Admin view: are the NOVA modules offered in Backend user groups → Modules? Prints the NOVA checkbox values.
import net from 'node:net';
import { chromium } from 'playwright';
const PORT = Number(process.env.TYPO3_PORT ?? 8080);
const BASE = `http://localhost:${PORT}`;
net.createServer((c) => { const u = net.connect(80, process.env.TYPO3_HOST ?? 'typo3'); c.pipe(u); u.pipe(c); u.on('error', () => c.destroy()); c.on('error', () => u.destroy()); }).listen(PORT);
setTimeout(() => { console.log('TIMEOUT'); process.exit(2); }, 90000);
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
await page.goto(`${BASE}/typo3/`);
await page.fill('#t3-username', 'admin');
await page.fill('#t3-password', 'Nova-Poc-2026!');
await Promise.all([page.waitForLoadState('networkidle'), page.click('#t3-login-submit')]);
await page.goto(`${BASE}/typo3/module/${process.env.LIST_PATH ?? 'web/list'}?id=0&table=be_groups`); await page.waitForTimeout(2000);
const app = page.frameLocator('iframe[name="list_frame"]');
const frame = page.frame({ name: 'list_frame' });
const hrefs = await frame.locator('a[href*="record/edit"]').evaluateAll((els) => els.map((e) => e.href));
const edit = hrefs.find((h) => decodeURIComponent(h).includes('[be_groups][10]')) ?? hrefs.find((h) => decodeURIComponent(h).includes('be_groups'));
if (!edit) { console.log('no edit link; links:', hrefs.length); process.exit(1); }
await frame.goto(edit); await page.waitForTimeout(3000);
const values = await app.locator('input[type=checkbox][name*="groupMods"], input[type=checkbox][value^="nova"]').evaluateAll((els) => els.map((e) => `${e.value}${e.checked ? '(on)' : ''}`).filter((v) => v.startsWith('nova')));
console.log('NOVA module checkboxes:', values.join(', ') || 'NONE');
await page.screenshot({ path: '/e2e/shots/group-modules.png', fullPage: true });
await browser.close();
process.exit(0);
