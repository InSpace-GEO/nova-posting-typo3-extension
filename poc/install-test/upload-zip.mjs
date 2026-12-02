// Client step for classic mode: Admin Tools → Extensions → Upload Extension (.zip).
// Run in the Playwright image on the compose network:  node upload-zip.mjs <zip path>
import net from 'node:net';
import { chromium } from 'playwright';
const PORT = Number(process.env.TYPO3_PORT ?? 8113);
const BASE = `http://localhost:${PORT}`;
net.createServer((c) => { const u = net.connect(80, process.env.TYPO3_HOST ?? 'c13'); c.pipe(u); u.pipe(c); u.on('error', () => c.destroy()); c.on('error', () => u.destroy()); }).listen(PORT);
const zip = process.argv[2];
const shot = async (name) => { await page.screenshot({ path: `/work/shots/${name}.png`, fullPage: true }); console.log('shot', name); };
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
page.on('pageerror', (e) => console.log('PAGEERROR', e.message));
await page.goto(`${BASE}/typo3/`);
await page.fill('#t3-username', 'admin');
await page.fill('#t3-password', 'Nova-Poc-2026!');
await Promise.all([page.waitForLoadState('networkidle'), page.click('#t3-login-submit')]);
await page.goto(`${BASE}/typo3/module/tools/extensionmanager`); await page.waitForLoadState('networkidle');
// Admin Tools ask to confirm the password once per session ("sudo mode"), like for a real admin.
const sudo = page.locator('typo3-backend-modal, .modal').filter({ hasText: /verify with user password/i });
if (await sudo.count()) {
  await sudo.locator('input[type=password]').fill('Nova-Poc-2026!');
  await sudo.locator('button[name=verify]').click();
  await page.waitForTimeout(3000);
}
const app = page.frameLocator('iframe[name="list_frame"]');
await shot('c01-extension-manager');
await app.locator('a, button').filter({ hasText: /upload extension/i }).first().click();
await page.waitForTimeout(800);
await app.locator('input[type=file]').setInputFiles(zip);
// Updating an installed extension: tick "Overwrite" if TYPO3 offers it.
const overwrite = app.locator('form:has(input[type=file]) input[type=checkbox]');
if (await overwrite.count()) { await overwrite.first().check(); console.log('overwrite: checked'); }
await shot('c02-upload-form');
await app.locator('form:has(input[type=file]) [type=submit], form:has(input[type=file]) button').first().click();
await page.waitForTimeout(6000);
await shot('c03-after-upload');
const text = await app.locator('body').innerText();
console.log('RESULT', (text.match(/[^\n]*(nova_publishing|NOVA Publishing|uploaded|installed|activated|updated|already|error|failed)[^\n]*/gi) || []).slice(0, 8).join(' | '));
await browser.close();
process.exit(0);
