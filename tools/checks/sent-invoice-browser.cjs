/* Browser regression with fictional invoices on a disposable loopback instance. */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('playwright-core');
const base = new URL(process.env.SENT_INVOICE_BROWSER_BASE_URL || 'http://127.0.0.1:8165');
if (!['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname)) throw new Error('Use a disposable loopback server only.');
for (const key of ['SENT_INVOICE_BROWSER_PASSWORD', 'CHROMIUM_EXECUTABLE_PATH']) if (!process.env[key]) throw new Error(`Missing ${key}`);
const fixture = JSON.parse(fs.readFileSync('.work/sent-invoice-browser-fixture.json', 'utf8'));
const url = path => new URL(path, base).href;
async function visit(page, path) {
    const response = await page.goto(url(path), { waitUntil: 'domcontentloaded' });
    assert(response && response.ok(), `${path}: HTTP ${response?.status()}`);
}
async function login(page) {
    await visit(page, '/login');
    await page.locator('[name="email"]').fill('sent-invoice-browser@example.test');
    await page.locator('[name="password"]').fill(process.env.SENT_INVOICE_BROWSER_PASSWORD);
    await Promise.all([page.waitForURL(current => !current.pathname.startsWith('/login')),
        page.locator('[type="submit"]').click()]);
}
async function openDelete(page, id) {
    await page.locator('.record-head-actions .master-dropdown-toggle').click();
    await page.locator(`form[action$="/sales-invoices/${id}"] button.danger`).click();
    const dialog = page.getByRole('dialog');
    await dialog.waitFor();
    return dialog;
}
async function fits(page, selector, width) {
    assert(await page.locator(selector).first().evaluate(el => {
        const rect = el.getBoundingClientRect();
        return rect.left >= -1 && rect.right <= innerWidth + 1;
    }), `${selector} fits at ${width}px`);
}
async function main() {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH, headless: true,
        args: ['--no-sandbox', '--disable-dev-shm-usage'] });
    const errors = [];
    try {
        const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
        const page = await context.newPage();
        page.on('pageerror', error => errors.push(error.message));
        await login(page);
        for (const width of [1440, 768, 390, 320]) {
            await page.setViewportSize({ width, height: 900 });
            const row = fixture[String(width)];
            await visit(page, `/sales-invoices/${row.id}`);
            assert(await page.locator('.record-head-actions').getByRole('link', { name: 'Edit', exact: true }).isVisible());
            const firstDialog = await openDelete(page, row.id);
            assert.match(await firstDialog.innerText(), /ERP offsets, not bank refunds/i);
            await firstDialog.getByRole('button', { name: 'Cancel', exact: true }).click();
            await visit(page, `/sales-invoices/${row.id}/edit`);
            assert.match(await page.locator('[role="note"]').innerText(), /copies already sent are not recalled/i);
            await fits(page, '#paymentReassignmentRate', width);
            assert.equal(Number(await page.locator('[name="items[0][id]"]').inputValue()), row.item_id);
            await page.locator('#invoiceNumber').fill(`${row.number}-EDITED`);
            await page.locator('#invoiceCurrency').selectOption('USD');
            await page.locator('[name="items[0][unit_price]"]').fill('2');
            await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                page.getByRole('button', { name: 'Update Invoice' }).click()]);
            assert.match(await page.locator('.master-alert.error').first().innerText(), /new currency equal one unit|new-currency units|reassignment rate/i);
            await page.getByRole('dialog').getByRole('button', { name: 'OK', exact: true }).click();
            assert.equal(Number(await page.locator('[name="items[0][id]"]').inputValue()), row.item_id);
            await page.locator('#paymentReassignmentRate').fill('0.01');
            const invalid = await page.locator('form.master-form').evaluate(form => [...form.elements].filter(el => el.willValidate && !el.validity.valid).map(el => ({ name: el.name, value: el.value, message: el.validationMessage, step: el.step })));
            assert.deepEqual(invalid, [], `Form constraints: ${JSON.stringify(invalid)}`);
            await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                page.getByRole('button', { name: 'Update Invoice' }).click()]);
            assert.equal(new URL(page.url()).pathname, `/sales-invoices/${row.id}`,
                await page.locator('.master-alert.error').allTextContents());
            assert.match(await page.locator('body').innerText(), new RegExp(`${row.number}-EDITED`));
            assert.match(await page.locator('body').innerText(), /BROWSER-CN-/);
            assert.match(await page.locator('body').innerText(), /applied as \$0\.10/i);
            const dialog = await openDelete(page, row.id);
            assert.match(await dialog.innerText(), /ERP offsets, not bank refunds/i);
            await Promise.all([page.waitForURL(current => current.pathname === '/sales-invoices'),
                dialog.getByRole('button', { name: 'Yes', exact: true }).click()]);
            assert.match(await page.locator('body').innerText(), /ERP adjustments, not bank refunds/i);
            const removed = await page.goto(url(`/sales-invoices/${row.id}`), { waitUntil: 'domcontentloaded' });
            assert.equal(removed.status(), 404);
            console.log(`PASS ${width}px: sent edit, FX validation, stable line, delete and ERP-only warning`);
        }
        await page.setViewportSize({ width: 390, height: 900 });
        await visit(page, `/sales-invoices/${fixture.conversion.cash}`);
        const conversionDialog = await openDelete(page, fixture.conversion.cash);
        assert.match(await conversionDialog.innerText(), /original PI regains.*receipts/i);
        assert.match(await conversionDialog.innerText(), /Bank balances will not change/i);
        await Promise.all([page.waitForURL(current => current.pathname === `/sales-invoices/${fixture.conversion.pi}`),
            conversionDialog.getByRole('button', { name: 'Yes', exact: true }).click()]);
        assert.match(await page.locator('body').innerText(), /Cash Invoice deleted and conversion reversed/i);
        await visit(page, `/sales-invoices/${fixture.registered}`);
        assert.match(await page.locator('#eInvoiceCard').innerText(), /Record portal cancellation/i);
        let dialog = await openDelete(page, fixture.registered);
        await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
            dialog.getByRole('button', { name: 'Yes', exact: true }).click()]);
        assert.match(await page.locator('body').innerText(), /active or unconfirmed GST registration/i);
        await visit(page, `/sales-invoices/${fixture.unconfirmed}`);
        assert.match(await page.locator('#eInvoiceCard').innerText(), /Registration outcome unconfirmed/i);
        await page.getByText('Record a no-IRN portal check').click();
        assert.match(await page.locator('#eInvoiceCard').innerText(), /does not contact the portal or cancel an IRN/i);
        await fits(page, '#irnLookupReference', 390);
        await visit(page, `/sales-invoices/${fixture.inflight}`);
        assert.match(await page.locator('#eInvoiceCard').innerText(), /has not recorded its gateway call finishing/i);
        assert.equal(await page.getByText('Record a no-IRN portal check').count(), 0);
        assert.equal(await page.getByRole('button', { name: 'Record registration' }).count(), 0);
        assert.deepEqual(errors, [], 'No uncaught browser JavaScript errors');
        await context.close();
        console.log('PASS conversion reversal, registered IRN guard and in-flight/unconfirmed outcome guidance');
        const nojs = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 390, height: 900 } });
        const nojsPage = await nojs.newPage();
        await login(nojsPage);
        await visit(nojsPage, `/sales-invoices/${fixture.unconfirmed}`);
        await nojsPage.getByText('Record a no-IRN portal check').click();
        assert(await nojsPage.locator('#irnLookupReference').isVisible());
        await nojs.close();
        console.log('PASS 390px no-JavaScript access to portal reconciliation guidance');
    } finally { await browser.close(); }
}
main().catch(error => { console.error(error); process.exitCode = 1; });
