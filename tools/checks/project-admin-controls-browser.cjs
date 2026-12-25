/* Real interactions against the guarded disposable project fixture. */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('playwright-core');
const base = new URL(process.env.PROJECT_ADMIN_BROWSER_BASE_URL || 'http://127.0.0.1:8144');
if (!['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname)) throw new Error('Use a disposable loopback server only.');
for (const key of ['PROJECT_ADMIN_BROWSER_EMAIL', 'PROJECT_ADMIN_BROWSER_PASSWORD', 'CHROMIUM_EXECUTABLE_PATH']) {
    if (!process.env[key]) throw new Error(`Missing ${key}`);
}
const { project_id: id } = JSON.parse(fs.readFileSync('.work/project-admin-controls-fixture.json', 'utf8'));
const url = path => new URL(path, base).href;
const overview = `/projects/${id}?tab=overview`;
const payments = `/projects/${id}?tab=payments`;
async function navigate(page, path) {
    const response = await page.goto(url(path), { waitUntil: 'domcontentloaded' });
    assert(response && response.ok(), `Expected ${path} to load successfully, got ${response?.status()}`);
}
async function submit(page, button) {
    await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), button.click()]);
    assert.equal(await page.getByText('Validation Error', { exact: true }).count(), 0, 'No validation modal should appear');
}
async function login(page, email) {
    await navigate(page, '/login');
    await page.locator('[name="email"]').fill(email);
    await page.locator('[name="password"]').fill(process.env.PROJECT_ADMIN_BROWSER_PASSWORD);
    await Promise.all([page.waitForURL(current => !current.pathname.startsWith('/login')), page.locator('[type="submit"]').click()]);
}
async function assertFits(page, selectors, width) {
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `No page-wide overflow at ${width}px`);
    for (const selector of selectors) {
        const rect = await page.locator(selector).first().evaluate(node => {
            const r = node.getBoundingClientRect(); return { left: r.left, right: r.right, height: r.height, width: r.width };
        });
        assert(rect.left >= -1 && rect.right <= width + 1 && rect.width > 30 && rect.height >= 40,
            `${selector} must be an unclipped touch target at ${width}px: ${JSON.stringify(rect)}`);
    }
}
async function ensureOpen(details) {
    if (!await details.evaluate(node => node.open)) await details.locator(':scope > summary').click();
}
async function main() {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH, headless: true,
        args: ['--no-sandbox', '--disable-dev-shm-usage'] });
    const errors = [];
    try {
        const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
        const page = await context.newPage();
        page.on('pageerror', error => errors.push(error.message));
        await login(page, process.env.PROJECT_ADMIN_BROWSER_EMAIL);
        await navigate(page, overview);
        const admin = page.locator('#project-admin-controls');
        await page.getByRole('button', { name: 'Admin controls' }).click();
        assert(await admin.isVisible());
        await admin.locator('#project-admin-status').selectOption('on_hold');
        await admin.locator('#project-admin-progress').fill('73');
        await admin.locator('#project-admin-reason').fill('Administrator reviewed the execution status.');
        await submit(page, admin.getByRole('button', { name: 'Save changes' }));
        assert.equal(await admin.isVisible(), false, 'The modal closes after saving.');
        assert.match(await page.locator('.project-record-progress-value').innerText(), /73%.*Administrator-set/);
        assert.match(await page.locator('#project-progress-heading').locator('..').innerText(), /Administrator-set/);
        await navigate(page, '/projects');
        assert.match(await page.locator('tr').filter({ hasText: 'BROWSER-PROJECT-CONTROL' }).innerText(), /73%/);

        for (const width of [1440, 390, 320]) {
            await page.setViewportSize({ width, height: 900 });
            await navigate(page, overview);
            assert.doesNotMatch(await page.locator('body').innerText(), /Financial closure/);
            await page.getByRole('button', { name: 'Admin controls' }).click();
            assert(await admin.isVisible());
            assert.match(await admin.innerText(), /73%/);
            await assertFits(page, ['#project-admin-progress', '#project-admin-reason', '.project-admin-state-form .master-modal-footer .master-btn'], width);
            await page.screenshot({ path: `.work/project-admin-overview-${width}.png`, fullPage: true });
            await admin.getByRole('button', { name: 'Cancel' }).click();

            await navigate(page, payments);
            const paymentsClosure = page.locator('.project-financial-closure');
            assert(await paymentsClosure.isVisible());
            const closeDetails = paymentsClosure.locator('details').filter({ hasText: 'Close with outstanding balances' }).first();
            await ensureOpen(closeDetails);
            await assertFits(page, ['#financial-outstanding-reason', '.project-financial-closure form button'], width);
            console.log(`PASS ${width}px: concise admin modal, Payments closure and touch geometry`);
        }
        await page.setViewportSize({ width: 1440, height: 900 });
        await navigate(page, payments);
        const financialClosure = page.locator('.project-financial-closure');
        const closeDetails = financialClosure.locator('details').filter({ hasText: 'Close with outstanding balances' }).first();
        await ensureOpen(closeDetails);
        await page.locator('#financial-outstanding-reason').fill('Outstanding work and the invoice remain with the accounts team.');
        await closeDetails.locator('[name="risk_acknowledgement"]').check();
        await submit(page, closeDetails.getByRole('button', { name: 'Confirm closure with outstanding balances' }));
        assert.match(await page.locator('.project-record-header').innerText(), /Closed with Outstanding Financials/i);
        assert.match(await page.locator('body').innerText(), /125\.57/);
        await page.screenshot({ path: '.work/project-admin-manually-closed.png', fullPage: true });

        // Published project state is visible to the client; the audit reason is private.
        const portal = await browser.newContext({ viewport: { width: 390, height: 900 } });
        try {
            const clientPage = await portal.newPage();
            clientPage.on('pageerror', error => errors.push(error.message));
            await navigate(clientPage, '/client-portal/login');
            await clientPage.locator('[name="login"]').fill('project-browser-client');
            await clientPage.locator('[name="password"]').fill(process.env.PROJECT_ADMIN_BROWSER_PASSWORD);
            await Promise.all([clientPage.waitForURL(current => !current.pathname.endsWith('/login')), clientPage.locator('[type="submit"]').click()]);
            await navigate(clientPage, '/client-portal/projects');
            assert.match(await clientPage.locator('.cp-project-card').innerText(), /73%/);
            assert.match(await clientPage.locator('.cp-project-card').innerText(), /Closed with Outstanding Financials/i);
            await navigate(clientPage, `/client-portal/projects/${id}`);
            assert.match(await clientPage.locator('body').innerText(), /73%/);
            assert.doesNotMatch(await clientPage.locator('body').innerText(), /Outstanding work and the invoice remain with the accounts team/);
            console.log('PASS portal: published progress and status, private reason stays private');
        } finally { await portal.close(); }

        await navigate(page, payments);
        const reopenDetails = page.locator('.project-financial-closure details').filter({ hasText: 'Reopen project' }).first();
        await ensureOpen(reopenDetails);
        await page.locator('#financial-reopen-reason').fill('The project needs follow-up work.');
        await submit(page, reopenDetails.getByRole('button', { name: 'Confirm reopen with audit record' }));
        assert.doesNotMatch(await page.locator('.project-record-header').innerText(), /Closed with Outstanding Financials/i);
        assert.match(await page.locator('.project-record-progress-value').innerText(), /73%/);
        await navigate(page, `/projects/${id}?tab=logs`);
        assert.match(await page.locator('body').innerText(), /Administrator changed project state/);
        assert.match(await page.locator('body').innerText(), /Project closed with outstanding financials/);
        assert.match(await page.locator('body').innerText(), /Project closure reopened/);
        console.log('PASS closure: preserved balance, reopen and internal audit history');

        const limited = await browser.newContext({ viewport: { width: 390, height: 900 } });
        try {
            const limitedPage = await limited.newPage();
            await login(limitedPage, 'limited-project-browser@example.test');
            await navigate(limitedPage, overview);
            assert.equal(await limitedPage.locator('#project-admin-controls').count(), 0);
            await navigate(limitedPage, payments);
            assert.equal(await limitedPage.locator('#project-admin-controls').count(), 0);
            assert.equal(await limitedPage.getByRole('button', { name: 'Admin controls' }).count(), 0);
            console.log('PASS limited operator: no administrator controls');
        } finally { await limited.close(); }
        assert.deepEqual(errors, [], 'No uncaught browser JavaScript errors');
    } finally { await browser.close(); }
}
main().catch(error => { console.error(error); process.exit(1); });
