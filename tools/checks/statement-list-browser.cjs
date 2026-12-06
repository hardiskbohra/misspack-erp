#!/usr/bin/env node
'use strict';
// Render fixtures first using tools/testing/render-statement-list.php.
const { chromium } = require('playwright-core');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const directory = path.resolve(process.argv[2] || path.join(root, '.work/statement-list'));

(async () => {
    const browser = await chromium.launch({
        executablePath: process.env.CHROMIUM_EXECUTABLE_PATH,
        headless: true,
        args: ['--no-sandbox', '--disable-dev-shm-usage', '--disable-gpu'],
    });

    try {
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));

        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.hostname === 'statements.test' && url.pathname === '/cashflows/statements') {
                const query = url.searchParams;
                const variant = query.get('q')
                    ? (query.get('currency') === 'USD' ? 'search' : 'search-all')
                    : query.get('currency') === 'USD'
                        ? (query.get('party_type') === 'client' ? 'client-usd' : 'usd')
                        : query.get('party_type') === 'client'
                            ? 'client'
                            : query.get('party_type') === 'vendor'
                                ? 'vendor'
                                : query.get('period') === 'all' ? 'all' : 'default';
                return route.fulfill({ path: path.join(directory, `${variant}.html`), contentType: 'text/html' });
            }

            const file = path.resolve(root, 'public', `.${decodeURIComponent(url.pathname)}`);
            if (file.startsWith(path.join(root, 'public') + path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()) {
                return route.fulfill({ path: file });
            }
            return route.abort();
        });

        const openFilters = async () => {
            const trigger = page.locator('[data-drawer-open="statementListFiltersDrawer"]');
            await trigger.click();
            const drawer = page.locator('#statementListFiltersDrawer');
            assert.equal(await drawer.isVisible(), true, 'Statement filter drawer opens');
            return drawer;
        };

        const applyFilters = async (predicate) => {
            const drawer = page.locator('#statementListFiltersDrawer');
            await Promise.all([
                page.waitForURL(predicate),
                drawer.getByRole('button', { name: 'Apply filters' }).click(),
            ]);
        };

        for (const width of [1440, 900, 390]) {
            await page.setViewportSize({ width, height: 1000 });
            errors.length = 0;
            await page.goto('http://statements.test/cashflows/statements', { waitUntil: 'networkidle' });
            assert.equal(await page.locator('.cashflow-statements table').first().locator('tbody tr').count(), 4);
            assert.equal(await page.locator('.master-list-chips, .master-list-chip').count(), 0,
                'statement list has no quick-filter chip row');
            await page.screenshot({ path: path.join(directory, `all-currencies-${width}.png`), fullPage: true });

            let drawer = await openFilters();
            assert.equal(await drawer.locator('[name="currency"]').inputValue(), 'all');
            await drawer.locator('[name="period"]').selectOption('all');
            await applyFilters(url => url.searchParams.get('period') === 'all');
            assert.equal(await page.locator('.cashflow-statements table').first().locator('tbody tr').count(), 4);

            drawer = await openFilters();
            await drawer.locator('[name="currency"]').selectOption('USD');
            await applyFilters(url => url.searchParams.get('currency') === 'USD');
            assert.equal(new URL(page.url()).searchParams.get('period'), 'all');
            assert.equal(await page.locator('.cashflow-statements table').first().locator('tbody tr').count(), 1);

            drawer = await openFilters();
            await drawer.locator('[name="party_type"]').selectOption('client');
            await applyFilters(url => url.searchParams.get('party_type') === 'client');
            assert.equal(new URL(page.url()).searchParams.get('currency'), 'USD');
            assert.equal(new URL(page.url()).searchParams.get('period'), 'all');
            assert.equal(await page.locator('.cashflow-statements table').first().locator('tbody tr').count(), 1);

            await page.locator('[name="q"]').fill('Historical');
            await Promise.all([
                page.waitForURL(url => url.searchParams.get('q') === 'Historical'),
                page.locator('[name="q"]').press('Enter'),
            ]);
            const query = new URL(page.url()).searchParams;
            assert.equal(query.get('period'), 'all');
            assert.equal(query.get('currency'), 'USD');
            assert.equal(query.get('party_type'), 'client');
            assert.equal(await page.locator('.master-list-applied-chip').count(), 4,
                'party type, search, currency and all-time period are visible as removable filters');

            await Promise.all([
                page.waitForURL(url => !url.searchParams.has('currency')),
                page.getByRole('link', { name: 'Show all currencies' }).click(),
            ]);
            const afterRemoval = new URL(page.url()).searchParams;
            assert.equal(afterRemoval.get('period'), 'all', 'removing currency preserves All time');
            assert.equal(afterRemoval.get('q'), 'Historical', 'removing currency preserves search');
            assert.equal(afterRemoval.get('party_type'), 'client', 'removing currency preserves party type');
            assert.equal(await page.locator('.cashflow-statements table').first().locator('tbody tr').count(), 3);

            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1),
                `No document overflow at ${width}px`);
            assert.deepEqual(errors, [], 'No uncaught browser JavaScript errors');
            await page.screenshot({ path: path.join(directory, `statements-${width}.png`), fullPage: true });

            drawer = await openFilters();
            assert.equal(await drawer.locator('[name="period"]').inputValue(), 'all');
            await drawer.locator('#statementListDateFrom').fill('2024-01-01');
            assert.equal(await drawer.locator('[name="period"]').inputValue(), 'custom', 'date edits change the preset to Custom');
            await drawer.locator('#statementListDateTo').fill('2026-10-31');
            await page.keyboard.press('Escape');
            assert.equal(await page.locator('#statementListFiltersDrawer-layer').getAttribute('aria-hidden'), 'true');

            console.log(`PASS ${width}px: drawer filters, All time preservation, removable summaries, custom dates and no overflow/JS errors`);
        }
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
