import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const defaultPrivateDirectory = path.join(os.homedir(), '.codex', 'private', 'chuklov-staging-qa');

export class StagingQaAuthenticationError extends Error {}

function privateFile(privateDirectory, filename) {
    const root = path.resolve(privateDirectory);
    const candidate = path.resolve(root, filename);
    if (candidate !== root && !candidate.startsWith(`${root}${path.sep}`)) {
        throw new StagingQaAuthenticationError('staging QA private file is outside the protected directory');
    }

    return candidate;
}

function readJson(filename) {
    return JSON.parse(fs.readFileSync(filename, 'utf8'));
}

export function loadCrmQaConfig(privateDirectory = defaultPrivateDirectory, injectedConfig = null) {
    if (injectedConfig && typeof injectedConfig === 'object') {
        const origin = new URL(injectedConfig.origin).origin;
        const credentials = injectedConfig.credentials;
        const mfa = injectedConfig.mfa;
        if (! credentials?.qa_email || ! credentials?.password || ! mfa?.secret) {
            throw new StagingQaAuthenticationError('configured CRM QA profile is incomplete');
        }

        return {
            origin,
            credentials,
            mfa,
            statePath: typeof injectedConfig.statePath === 'string' ? injectedConfig.statePath : null,
        };
    }

    const profile = readJson(privateFile(privateDirectory, 'profile.json'));
    if (! profile.crm_user_id || ! profile.crm_credentials_file || ! profile.crm_mfa_file || ! profile.crm_browser_state_file) {
        throw new StagingQaAuthenticationError('configured CRM QA profile is incomplete');
    }

    return {
        origin: new URL(profile.origin).origin,
        credentials: readJson(privateFile(privateDirectory, profile.crm_credentials_file)),
        mfa: readJson(privateFile(privateDirectory, profile.crm_mfa_file)),
        statePath: privateFile(privateDirectory, profile.crm_browser_state_file),
    };
}

function decodeBase32(value) {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    const cleaned = String(value).replace(/=+$/g, '').toUpperCase();
    let bits = '';
    for (const character of cleaned) {
        const index = alphabet.indexOf(character);
        if (index < 0) {
            throw new StagingQaAuthenticationError('configured CRM MFA secret is invalid');
        }
        bits += index.toString(2).padStart(5, '0');
    }

    const bytes = [];
    for (let index = 0; index + 8 <= bits.length; index += 8) {
        bytes.push(parseInt(bits.slice(index, index + 8), 2));
    }

    return Buffer.from(bytes);
}

function freshTotp(secret, timestamp = Date.now()) {
    const counter = Math.floor(timestamp / 30000);
    const message = Buffer.alloc(8);
    message.writeBigUInt64BE(BigInt(counter));
    const digest = crypto.createHmac('sha1', decodeBase32(secret)).update(message).digest();
    const offset = digest[digest.length - 1] & 0x0f;
    const binary = digest.readUInt32BE(offset) & 0x7fffffff;

    return String(binary % 1000000).padStart(6, '0');
}

function livewireAuthenticationRequest(request) {
    if (request.method() !== 'POST') {
        return false;
    }

    try {
        const pathname = new URL(request.url()).pathname;
        if (! pathname.startsWith('/livewire')) {
            return false;
        }

        const payload = JSON.parse(request.postData() ?? '{}');

        return (payload.components ?? []).some((component) => (component.calls ?? []).some((call) => call?.method === 'authenticate'));
    } catch {
        return false;
    }
}

function livewireAuthenticationResponseDetails(payload) {
    const components = Array.isArray(payload?.components) ? payload.components : [];
    const validationKeys = [];
    const effectKeys = [];
    let redirect = null;

    for (const component of components) {
        effectKeys.push(...Object.keys(component.effects ?? {}));
        if (typeof component.effects?.redirect === 'string') {
            redirect = component.effects.redirect;
        }

        try {
            const snapshot = JSON.parse(component.snapshot ?? '{}');
            validationKeys.push(...Object.keys(snapshot?.memo?.errors ?? {}));
        } catch {
            continue;
        }
    }

    return {
        effectKeys: [...new Set(effectKeys)].sort(),
        validationKeys: [...new Set(validationKeys)].sort(),
        redirect,
    };
}

function serverClockOffsetMs(response) {
    const date = response?.headers()?.date;
    const serverTimestamp = date ? Date.parse(date) : Number.NaN;

    return Number.isFinite(serverTimestamp) ? serverTimestamp - Date.now() : 0;
}

function wait(milliseconds) {
    return new Promise((resolve) => setTimeout(resolve, milliseconds));
}

async function waitForOneTimeCodeInputReady(page, timeout) {
    const input = page.locator('.fi-one-time-code-input-ctn input').first();

    try {
        await input.waitFor({ state: 'visible', timeout });
        await page.waitForFunction(() => document.querySelector('[x-data*="filamentOneTimeCodeInput"]')?._x_dataStack?.some((value) => Array.isArray(value?.inputs)), null, { timeout });
    } catch {
        throw new StagingQaAuthenticationError('CRM QA MFA input did not initialize');
    }

    return input;
}

function targetUrl(origin, target) {
    const resolved = new URL(target, origin);
    if (resolved.origin !== origin) {
        throw new StagingQaAuthenticationError('staging QA target must stay on the configured staging origin');
    }

    return resolved.toString();
}

export async function isCrmLoginPage(page) {
    const currentUrl = page.url();
    try {
        if (new URL(currentUrl).pathname === '/admin/login') {
            return true;
        }
    } catch {
        return false;
    }

    return await page.locator('input[type="password"]:visible, input[name="password"]:visible').count() > 0;
}

export async function saveCrmQaBrowserState(page, statePath) {
    await page.context().storageState({ path: statePath });
    fs.chmodSync(statePath, 0o600);
}

export async function authenticateCrmQa(page, options = {}) {
    const config = loadCrmQaConfig(options.privateDirectory ?? defaultPrivateDirectory, options.config ?? null);
    const timeout = options.timeout ?? 30000;
    const loginResponse = await page.goto(`${config.origin}/admin/login`, { waitUntil: 'domcontentloaded', timeout });
    const clockOffsetMs = serverClockOffsetMs(loginResponse);
    await page.locator('input[type="email"]').first().fill(config.credentials.qa_email);
    await page.locator('input[type="password"], input[name="password"]').first().fill(config.credentials.password);
    await page.locator('form button[type="submit"]').last().click();

    let otp;
    try {
        otp = await waitForOneTimeCodeInputReady(page, 20000);
    } catch {
        throw new StagingQaAuthenticationError('CRM QA MFA challenge did not appear or initialize');
    }

    const serverNow = () => Date.now() + clockOffsetMs;
    const remaining = 30 - Math.floor((serverNow() / 1000) % 30);
    if (remaining < 8) {
        await wait((remaining + 1) * 1000);
    }

    let authenticationStarted = false;
    const requestListener = (request) => {
        if (livewireAuthenticationRequest(request)) {
            authenticationStarted = true;
        }
    };
    page.on('request', requestListener);

    const authenticationResponse = page.waitForResponse((response) => livewireAuthenticationRequest(response.request()), { timeout });

    try {
        await otp.fill(freshTotp(config.mfa.secret, serverNow()));

        let response = null;
        const earlyResponse = authenticationResponse.then((value) => value);
        const earlyResult = await Promise.race([
            earlyResponse.then((value) => ({ value })),
            wait(1000).then(() => null),
        ]);
        if (earlyResult) {
            response = earlyResult.value;
        } else if (! authenticationStarted) {
            const submit = page.locator('button[type="submit"]:visible').last();
            if (await submit.isEnabled().catch(() => false)) {
                await submit.click();
            }
        }

        response ??= await authenticationResponse;
        const responsePayload = await response.json().catch(() => ({}));
        const responseDetails = livewireAuthenticationResponseDetails(responsePayload);

        const deadline = Date.now() + timeout;
        while (Date.now() < deadline && await isCrmLoginPage(page)) {
            await wait(100);
        }

        if (await isCrmLoginPage(page)) {
            const validation = responseDetails.validationKeys.join(',') || 'none';
            const redirect = responseDetails.redirect ? new URL(responseDetails.redirect, config.origin).pathname : 'none';
            throw new StagingQaAuthenticationError(`CRM QA re-authentication rejected: HTTP ${response.status()}, redirect ${redirect}, validation ${validation}`);
        }
    } catch (error) {
        if (error instanceof StagingQaAuthenticationError) {
            throw error;
        }

        throw new StagingQaAuthenticationError(`CRM QA re-authentication failed: ${error instanceof Error ? error.message : 'unknown error'}`);
    } finally {
        page.off('request', requestListener);
    }

    if (await isCrmLoginPage(page)) {
        throw new StagingQaAuthenticationError('CRM QA re-authentication returned to login');
    }

    const state = await page.context().storageState();
    if (options.saveState !== false) {
        if (! config.statePath) {
            throw new StagingQaAuthenticationError('CRM QA browser state path is not configured');
        }
        await saveCrmQaBrowserState(page, config.statePath);
    }

    return { reauthenticated: true, origin: config.origin, state };
}

export async function ensureCrmQaAuthenticated(page, options = {}) {
    const config = loadCrmQaConfig(options.privateDirectory ?? defaultPrivateDirectory, options.config ?? null);
    const target = options.targetUrl === undefined ? undefined : targetUrl(config.origin, options.targetUrl);

    if (target && page.url() !== target && !(await isCrmLoginPage(page))) {
        await page.goto(target, { waitUntil: 'commit', timeout: options.timeout ?? 30000 });
    }
    if (!(await isCrmLoginPage(page))) {
        return { reauthenticated: false, origin: config.origin };
    }

    const result = await authenticateCrmQa(page, options);
    if (target) {
        await page.goto(target, { waitUntil: 'commit', timeout: options.timeout ?? 30000 });
        if (await isCrmLoginPage(page)) {
            throw new StagingQaAuthenticationError('CRM QA target still requires authentication after re-authentication');
        }
    }

    return result;
}

export async function withCrmQaAuthentication(page, action, options = {}) {
    const retries = options.retries ?? 1;
    if (options.mutating === true && typeof options.isCompleted !== 'function') {
        throw new StagingQaAuthenticationError('CRM QA mutating steps require an idempotent completion check');
    }

    await ensureCrmQaAuthenticated(page, options);
    try {
        const result = await action();
        if (await isCrmLoginPage(page)) {
            throw new StagingQaAuthenticationError('CRM QA session expired during the step');
        }

        return result;
    } catch (error) {
        const loginPage = await isCrmLoginPage(page);
        if (!(error instanceof StagingQaAuthenticationError) && !loginPage) {
            throw error;
        }
        if (retries < 1) {
            throw error;
        }

        if (typeof options.isCompleted === 'function' && await options.isCompleted()) {
            return typeof options.resultAfterCompletion === 'function'
                ? options.resultAfterCompletion()
                : { completed: true };
        }

        await ensureCrmQaAuthenticated(page, options);
        const resume = options.resume ?? action;
        return resume();
    }
}

export function loadPortalQaConfig(privateDirectory = defaultPrivateDirectory, injectedConfig = null) {
    if (injectedConfig && typeof injectedConfig === 'object') {
        const origin = new URL(injectedConfig.origin).origin;
        const clientId = Number(injectedConfig.clientId);
        if (! Number.isInteger(clientId) || clientId < 1) {
            throw new StagingQaAuthenticationError('configured Portal QA client is invalid');
        }

        return {
            origin,
            clientId,
            statePath: typeof injectedConfig.statePath === 'string' ? injectedConfig.statePath : null,
        };
    }

    const profile = readJson(privateFile(privateDirectory, 'profile.json'));
    if (! profile.portal_client_id || ! profile.portal_browser_state_file) {
        throw new StagingQaAuthenticationError('configured Portal QA profile is incomplete');
    }

    const clientId = Number(profile.portal_client_id);
    if (! Number.isInteger(clientId) || clientId < 1) {
        throw new StagingQaAuthenticationError('configured Portal QA client is invalid');
    }

    return {
        origin: new URL(profile.origin).origin,
        clientId,
        statePath: privateFile(privateDirectory, profile.portal_browser_state_file),
    };
}

function portalTargetUrl(origin, target) {
    const resolved = new URL(target, origin);
    if (resolved.origin !== origin) {
        throw new StagingQaAuthenticationError('Portal QA target must stay on the configured staging origin');
    }

    return resolved.toString();
}

export async function isPortalLoginPage(page) {
    if (await page.locator('#portal-email:visible').count() > 0) {
        return true;
    }

    try {
        const pathname = new URL(page.url()).pathname;
        if (pathname.startsWith('/portal/') && pathname !== '/portal/services') {
            const navigation = page.locator('.portal-bottom-nav:visible').first();
            const emailInput = page.locator('#portal-email:visible').first();
            const codeInput = page.locator('#portal-email-code:visible').first();

            try {
                await Promise.race([
                    navigation.waitFor({ state: 'visible', timeout: 10000 }),
                    emailInput.waitFor({ state: 'visible', timeout: 10000 }),
                    codeInput.waitFor({ state: 'visible', timeout: 10000 }),
                ]);
            } catch {}

            if (await emailInput.count() > 0 || await codeInput.count() > 0) {
                return true;
            }

            return await page.locator('.portal-bottom-nav:visible').count() === 0;
        }
        return pathname === '/' && await page.locator('.portal-bottom-nav:visible').count() === 0;
    } catch {
        return false;
    }
}

export async function savePortalQaBrowserState(page, statePath) {
    await page.context().storageState({ path: statePath });
    fs.chmodSync(statePath, 0o600);
}

async function portalCodeInput(page, timeout) {
    const input = page.locator('#portal-email-code:visible').first();

    try {
        await input.waitFor({ state: 'visible', timeout });
    } catch {
        throw new StagingQaAuthenticationError('Portal QA email code input did not appear');
    }

    return input;
}

function assertMailpitTransport(transport) {
    if (! transport || typeof transport.listMessageIds !== 'function' || typeof transport.readCode !== 'function') {
        throw new StagingQaAuthenticationError('Portal QA Mailpit transport is not configured');
    }
}

async function completePortalEmailAuthentication(page, options = {}) {
    const timeout = options.timeout ?? 30000;
    const email = options.email;
    const resolveIdentityId = options.resolveIdentityId;
    const mailpit = options.mailpit;
    assertMailpitTransport(mailpit);

    if (typeof resolveIdentityId !== 'function') {
        throw new StagingQaAuthenticationError('Portal QA identity resolver is required');
    }

    if (typeof email !== 'string' || email.trim() === '') {
        throw new StagingQaAuthenticationError('Portal QA email identity is not configured');
    }

    const existingIdentityId = await resolveIdentityId(email);
    if (options.allowNewIdentity === true) {
        if (existingIdentityId !== null && existingIdentityId !== undefined) {
            throw new StagingQaAuthenticationError('Portal QA provisioning email already has an identity');
        }
    } else if (Number(existingIdentityId) !== Number(options.expectedClientId)) {
        throw new StagingQaAuthenticationError('Portal QA email resolved to an unexpected configured identity');
    }

    const existingIds = new Set(await mailpit.listMessageIds());
    await page.goto(options.origin, { waitUntil: 'domcontentloaded', timeout });
    const emailInput = page.locator('#portal-email:visible').first();
    await emailInput.waitFor({ state: 'visible', timeout });
    await emailInput.fill(email);

    const requestResponse = page.waitForResponse((response) => response.request().method() === 'POST'
        && new URL(response.url()).pathname === '/portal/auth/email/request', { timeout });
    await page.locator('form').filter({ has: page.locator('#portal-email') }).locator('button[type="submit"]').click();
    const requested = await requestResponse;
    if (requested.status() >= 400) {
        throw new StagingQaAuthenticationError(`Portal QA email code request failed: HTTP ${requested.status()}`);
    }

    const codeInput = await portalCodeInput(page, timeout);
    const message = await mailpit.readCode({ email, excludedIds: existingIds });
    if (! message || typeof message.code !== 'string' || ! /^\d{6}$/.test(message.code)) {
        throw new StagingQaAuthenticationError('Portal QA Mailpit returned an invalid verification code');
    }

    await codeInput.fill(message.code);
    const verifyResponse = page.waitForResponse((response) => response.request().method() === 'POST'
        && new URL(response.url()).pathname === '/portal/auth/email/verify', { timeout });
    await page.locator('form').filter({ has: page.locator('#portal-email-code') }).locator('button[type="submit"]').click();
    const verified = await verifyResponse;
    if (verified.status() >= 400) {
        throw new StagingQaAuthenticationError(`Portal QA email verification failed: HTTP ${verified.status()}`);
    }

    await page.locator('#portal-email').waitFor({ state: 'detached', timeout });
    await page.locator('.portal-bottom-nav:visible').waitFor({ state: 'visible', timeout });
    const identityId = await resolveIdentityId(email);
    if (! Number.isInteger(Number(identityId)) || Number(identityId) < 1) {
        throw new StagingQaAuthenticationError('Portal QA email verification did not resolve a client identity');
    }
    if (options.allowNewIdentity !== true && Number(identityId) !== Number(options.expectedClientId)) {
        throw new StagingQaAuthenticationError('Portal QA email resolved to an unexpected client identity');
    }

    if (typeof options.confirmIdentity === 'function') {
        await options.confirmIdentity({ page, clientId: Number(identityId) });
    }

    if (options.saveState !== false) {
        if (! options.statePath) {
            throw new StagingQaAuthenticationError('Portal QA browser state path is not configured');
        }
        await savePortalQaBrowserState(page, options.statePath);
    }

    return { reauthenticated: true, origin: options.origin, clientId: Number(identityId) };
}

export async function authenticatePortalQa(page, options = {}) {
    const config = loadPortalQaConfig(options.privateDirectory ?? defaultPrivateDirectory, options.config ?? null);
    const resolveEmail = options.resolveEmail;
    if (typeof resolveEmail !== 'function') {
        throw new StagingQaAuthenticationError('Portal QA email resolver is required');
    }

    const email = await resolveEmail(config.clientId);

    return completePortalEmailAuthentication(page, {
        ...options,
        origin: config.origin,
        email,
        expectedClientId: config.clientId,
        statePath: config.statePath,
    });
}

export async function provisionPortalQa(page, options = {}) {
    const config = loadPortalQaConfig(options.privateDirectory ?? defaultPrivateDirectory, options.config ?? null);
    const email = options.email;
    if (typeof email !== 'string' || email.trim() === '') {
        throw new StagingQaAuthenticationError('Portal QA provisioning email is required');
    }
    if (typeof options.qaEmailDomain === 'string'
        && email.toLowerCase().split('@').at(-1) !== options.qaEmailDomain.toLowerCase()) {
        throw new StagingQaAuthenticationError('Portal QA provisioning email is outside the configured QA domain');
    }

    const result = await completePortalEmailAuthentication(page, {
        ...options,
        origin: config.origin,
        email,
        allowNewIdentity: true,
        statePath: options.statePath ?? config.statePath,
    });

    return { provisioned: true, ...result };
}

export async function ensurePortalQaAuthenticated(page, options = {}) {
    const config = loadPortalQaConfig(options.privateDirectory ?? defaultPrivateDirectory, options.config ?? null);
    const target = options.targetUrl === undefined ? undefined : portalTargetUrl(config.origin, options.targetUrl);

    if (target && page.url() !== target && !(await isPortalLoginPage(page))) {
        await page.goto(target, { waitUntil: 'commit', timeout: options.timeout ?? 30000 });
    }

    if (! (await isPortalLoginPage(page))) {
        return { reauthenticated: false, origin: config.origin, clientId: config.clientId };
    }

    const result = await authenticatePortalQa(page, options);
    if (target) {
        await page.goto(target, { waitUntil: 'commit', timeout: options.timeout ?? 30000 });
        if (await isPortalLoginPage(page)) {
            throw new StagingQaAuthenticationError('Portal QA target still requires authentication after re-authentication');
        }
    }

    return result;
}

export async function withPortalQaAuthentication(page, action, options = {}) {
    const retries = options.retries ?? 1;
    if (options.mutating === true && typeof options.isCompleted !== 'function') {
        throw new StagingQaAuthenticationError('Portal QA mutating steps require an idempotent completion check');
    }

    await ensurePortalQaAuthenticated(page, options);
    try {
        const result = await action();
        if (await isPortalLoginPage(page)) {
            throw new StagingQaAuthenticationError('Portal QA session expired during the step');
        }

        return result;
    } catch (error) {
        const loginPage = await isPortalLoginPage(page);
        if (!(error instanceof StagingQaAuthenticationError) && !loginPage) {
            throw error;
        }
        if (retries < 1) {
            throw error;
        }

        if (typeof options.isCompleted === 'function' && await options.isCompleted()) {
            return typeof options.resultAfterCompletion === 'function'
                ? options.resultAfterCompletion()
                : { completed: true };
        }

        await ensurePortalQaAuthenticated(page, options);
        const resume = options.resume ?? action;
        return resume();
    }
}
