// Preview check: open the backend on a host other than the site base (127.0.0.1 vs localhost).
// Run: docker run --rm --network nova-typo3-poc_default -v "$PWD/poc/e2e":/e2e -w /e2e mcr.microsoft.com/playwright:v1.55.1-noble node preview.mjs [host]
import net from 'node:net';
import { chromium } from 'playwright';
net.createServer((c) => { const u = net.connect(80, 'typo3'); c.pipe(u); u.pipe(c); u.on('error', () => c.destroy()); c.on('error', () => u.destroy()); }).listen(8080);
const host = process.argv[2] ?? '127.0.0.1';
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
page.on('console', (m) => { if (/Content Security Policy|Refused/i.test(m.text())) console.log('CSP:', m.text().slice(0, 160)); });
await page.goto(`http://${host}:8080/typo3/`);
await page.fill('#t3-username', 'admin'); await page.fill('#t3-password', 'Nova-Poc-2026!');
await Promise.all([page.waitForLoadState('networkidle'), page.click('#t3-login-submit')]);
const app = page.frameLocator('iframe[name="list_frame"]');
const settle = async (ms = 1500) => { await page.waitForTimeout(ms); await page.waitForLoadState('networkidle'); };
await page.goto(`http://${host}:8080/typo3/module/nova/layouts`); await settle();
await app.locator('text=Start a layout').click(); await settle();
await app.locator('button:has-text("Continue")').click(); await settle();
await app.locator('tr:has-text("Fensterreinigung") >> text=Preview').click(); await settle(2500);
const designFrame = page.frame({ name: 'nova-design-preview' });
console.log('step 2 preview h1:', await designFrame?.locator('h1').first().textContent().catch(() => 'NOT LOADED'));
await page.screenshot({ path: `/e2e/shots/p1-design-preview-${host}.png` });
await app.locator('tr:has-text("Fensterreinigung") >> text=Use this design').click(); await settle(4000);
const rulesFrame = page.frames().find((f) => f.url().includes('/blog/artikel/'));
console.log('step 3 preview url:', rulesFrame?.url(), '| h1:', await rulesFrame?.locator('h1').first().textContent().catch(() => 'NOT LOADED'));
console.log('notice:', (await app.locator('[data-nova-preview-note]').isVisible()) ? await app.locator('[data-nova-preview-note]').innerText() : '(none)');
await page.screenshot({ path: `/e2e/shots/p2-rules-preview-${host}.png` });
await browser.close(); process.exit(0);
