import fs from 'node:fs';
import { chromium } from 'playwright-core';
import { ensureCrmQaAuthenticated, isCrmLoginPage, StagingQaAuthenticationError } from '/tmp/staging-qa-auth.mjs';

const input = JSON.parse(fs.readFileSync(0, 'utf8'));
const browser = await chromium.launch({ headless: true });
let context;

try {
    context = await browser.newContext({
        storageState: input.state ?? undefined,
    });
    const page = await context.newPage();
    const result = await ensureCrmQaAuthenticated(page, {
        config: {
            origin: input.origin,
            credentials: input.credentials,
            mfa: input.mfa,
        },
        targetUrl: '/admin',
        timeout: 30000,
        saveState: false,
    });
    const adminResponse = await page.goto(new URL('/admin', input.origin).toString(), {
        waitUntil: 'domcontentloaded',
        timeout: 30000,
    });
    const adminStatus = adminResponse?.status() ?? 0;
    const assetPaths = [
        '/js/filament/filament/app.js',
        '/js/filament/schemas/schemas.js',
        '/js/filament/support/support.js',
        '/js/filament/actions/actions.js',
        '/js/filament/notifications/notifications.js',
        '/css/filament/filament/app.css',
    ];
    const assetStatuses = {};
    for (const assetPath of assetPaths) {
        const response = await page.request.get(new URL(assetPath, input.origin).toString());
        assetStatuses[assetPath] = response.status();
    }
    const loginPage = await isCrmLoginPage(page);
    const path = new URL(page.url()).pathname;
    const unavailableAssets = Object.entries(assetStatuses)
        .filter(([, status]) => status !== 200)
        .map(([assetPath]) => assetPath);
    if (loginPage || path === '/admin/login' || adminStatus !== 200 || path !== '/admin') {
        throw new StagingQaAuthenticationError(`CRM QA preflight did not reach the authenticated admin page: HTTP ${adminStatus}, path ${path}`);
    }
    if (unavailableAssets.length > 0) {
        throw new StagingQaAuthenticationError(`Filament assets unavailable: ${unavailableAssets.join(', ')}`);
    }
    const state = await context.storageState();
    fs.writeFileSync('/out/state.json', JSON.stringify(state));
    fs.chmodSync('/out/state.json', 0o600);
    fs.writeFileSync('/out/preflight.json', JSON.stringify({
        reauthenticated: result.reauthenticated === true,
        loginPage,
        path,
        assetStatuses,
    }));
} finally {
    await context?.close();
    await browser.close();
}
