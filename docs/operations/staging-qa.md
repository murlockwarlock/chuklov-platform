# Direct staging QA

Use the existing staging acceptance path before proposing new infrastructure or
asking the owner for credentials. The Mac is an 8 GB thin control plane for
editing, Git, SSH, `git diff --check`, lightweight syntax checks, and focused
browser control against staging. Do not run application/server tests, Docker,
PostgreSQL, Redis, full builds, heavy linters, heavy or parallel browser suites,
or a staging database copy on the Mac. Staging is the primary and, before
production exists, the only product acceptance environment.

## Connection and source identity

Read the ignored `.codex/staging-deploy.md` for the staging URL and remote root.
Load the existing ignored `.env.staging-deploy` inside automation without printing
its contents. Reuse the SSH transport options from `scripts/deploy-staging.sh`.
Never print environment dumps, credentials, browser cookies, or authentication
codes. Keep temporary scripts, screenshots, and evidence outside the repository.

Check the deployed `current/REVISION`, running service image revisions, health,
PostgreSQL, Redis, Horizon, scheduler, Telegram, and private storage. Compare the
deployed revision with the task's authoritative GitHub source. A merge-only SHA
difference without file changes does not require a redeploy. Use the protected
staging deployment flow only when a runtime update is needed and authorized.

## Staging evidence and diagnostics

- Use PostgreSQL for staging acceptance. Check migrations, constraints, transactions, concurrent behavior, locks, JSON, dates/time zones, and idempotency where the change touches them.
- Exercise real CRM, Portal, and Mini App controls, including both sides of the flow: staff action -> client result -> client action -> staff result.
- For every implemented mechanism, configure the available approved values or safe, human-readable demonstration values on staging through CRM. Verify `create -> change -> save -> reload -> reopen -> use` with PostgreSQL, then check errors, empty state, 0/1/many records, authorization, versions, and the supported lifecycle.
- Do not treat an empty catalog or settings form as acceptance. Leave useful demonstration settings on staging when they clarify the product; safely clean up temporary test clients, sessions, results, and other verification records after the check while preserving required history and audit evidence.
- Significant operations and errors must be diagnosable in staging logs by safe context: time, organization, action, result, correlation ID, queue/job, and external call. Never expose passwords, tokens, cookies, medical text/files, payment data, or other protected values in logs, screenshots, reports, or queue payloads.
- Do not call providers directly as acceptance evidence. Keep provider references and error classifications safe and correlate them through the application runtime.
- Do not call a capability `VERIFIED` without evidence from the exact deployed SHA under test.

## Focused browser control from Mac

For a bounded acceptance journey, reuse the existing Playwright scripts,
Node environment, and Chromium/WebKit binaries from the local QA artifacts.
Launch `chromium` or `webkit` sequentially against the real staging URL; do not
start a local application, database, or mock server. Before the journey, verify
the staging `current/REVISION` matches the SHA under test. Use one browser and
one worker at a time, close pages/contexts/browsers after each journey, and
keep screenshots and evidence outside the repository. Check actual user
controls, rendered screenshots, responsive widths, and the resulting staging
state. Move large matrices, parallel runs, and heavy browser suites to an
approved remote runner.

### One-shot remote Playwright container

When a requested WebKit or browser run must not execute on the Mac, use the
existing staging Docker host as a disposable runner. There is no persistent
runner to discover: the container is created for one journey and removed with
`--rm`. This procedure was exercised for PR #97 on 2026-12-15 with
`mcr.microsoft.com/playwright:v1.62.1-noble`; the Mac only opened the SSH
control connection.

Keep the scenario runner and screenshots outside the repository. Copy only the
runner script to a temporary path on the staging host, then stream its JSON
input through SSH into the container:

```bash
set -a
source /path/to/.env.staging-deploy
set +a

private_input_command_that_reads_the_existing_QA_profile_without_printing_secrets \
  | scripts/staging-qa-remote-playwright.sh \
      /private/path/to/runner.mjs \
      /private/path/to/evidence/
```

The helper copies the runner to a temporary remote path, runs the disposable
container, copies `/out` back, and removes both remote paths even on failure.
The private input is a pipe, not a command argument, and must not be written to
the remote filesystem or logs. The runner must use the existing QA identity,
try its saved browser state first, detect `/admin/login` as an auth failure,
perform the ordinary password plus fresh enrolled TOTP login when needed, and
resume the interrupted idempotent step from visible state. It must close the
browser and context in `finally`. Use one browser and one worker for a focused
journey. Verify the deployed `current/REVISION` before starting and keep the
container one-shot; do not register a new account, bypass MFA, or create a
persistent remote service.

## Existing identities and browser access

Use the `chuklov-staging-qa` skill and the private profile under
`$HOME/.codex/private/chuklov-staging-qa/`. Read only allowlisted
non-secret profile fields. Load referenced credentials and browser states inside
automation, never into tool output. CRM QA uses the existing QA staff identity
referenced by the private QA profile. Try its genuine saved browser state first;
when expired, use the ordinary login form, saved QA password, and fresh enrolled
TOTP. Preserve reusable browser state after successful login. Never use the owner
account, create another staff account,
rotate credentials, disable MFA, or inject server-side sessions as browser proof.

Do not create new QA accounts or infrastructure unless the existing path cannot
exercise the requested capability and the owner authorizes the exception.

### Auth-aware staging runner

All staging browser journeys must use `scripts/staging-qa-auth.mjs` for auth
preflight and step recovery. CRM and Portal use separate profile entries,
browser-state files, identities, and tenant checks. Telegram state is separate
again and is never accepted as CRM or Portal proof.

The helper reads the existing private profile, password, enrolled TOTP secret,
Portal client id, and browser states from
`$HOME/.codex/private/chuklov-staging-qa/`; it never accepts credentials or OTP
values in command arguments and never prints them. It verifies the normal
authenticated CRM destination, detects `/admin/login` as an authentication
failure rather than an empty CRM page, performs the ordinary password plus
fresh-TOTP login for the QA staff identity referenced by the private profile,
and saves the refreshed browser state with mode `0600`. Portal recovery uses the
ordinary email form, requests a fresh code, reads only the new message for the
configured QA client from staging Mailpit, enters the code through the form,
checks the resulting identity against `portal_client_id`, and saves the Portal
state with mode `0600`. The Mailpit transport belongs to the existing staging
runner; the helper does not contain credentials or a second mail service.

Use the saved state first, then wrap each bounded journey step so an expired
session is re-authenticated and the interrupted step resumes:

```js
import {
    ensureCrmQaAuthenticated,
    ensurePortalQaAuthenticated,
    withCrmQaAuthentication,
    withPortalQaAuthentication,
} from './staging-qa-auth.mjs';

await ensureCrmQaAuthenticated(page, { targetUrl: stagingEditUrl });
await withCrmQaAuthentication(page, () => performIdempotentStep(), {
    targetUrl: stagingEditUrl,
    resume: () => resumeStepFromVisibleState(),
});

await ensurePortalQaAuthenticated(portalPage, {
    targetUrl: '/portal/services',
    resolveEmail: resolvePortalQaEmail,
    resolveIdentityId: resolvePortalIdentityId,
    mailpit,
});
await withPortalQaAuthentication(portalPage, () => performPortalStep(), {
    targetUrl: '/portal/services',
    resolveEmail: resolvePortalQaEmail,
    resolveIdentityId: resolvePortalIdentityId,
    mailpit,
    resume: () => resumePortalStepFromVisibleState(),
});
```

Every runner must call the matching `ensure*` function before its first step and
wrap every bounded step with the matching `with*` function. The `resume`
callback must inspect the visible state and continue from the last completed
action. For a mutating step, pass `mutating: true` and an `isCompleted` check;
the helper checks the result before re-authentication or retry, so a completed
save, payment, message, or destructive operation is not duplicated. A failed
MFA or email-code challenge remains a blocked access condition and must be
reported. The runner must not create an account, bypass login, or weaken MFA.

Portal Mailpit lookup must exclude message ids captured before the request and
match the configured QA recipient exactly. Keep the email and code in process
memory only. Do not copy Portal browser state into CRM or Telegram profiles.

If the configured Portal profile has no approved verified email identity, perform
the one-time provisioning flow through the same helper's `provisionPortalQa`
entry point. Use one synthetic address from the configured staging QA domain,
confirm it through the ordinary Portal form and Mailpit, then save only the
returned client id and the protected Portal state path in the private profile.
Do not create a CRM client first: the Portal email flow owns creation of the
email identity. After provisioning, reuse that client id for every re-auth and
never create another synthetic client on session expiry.

The minimum auth-recovery matrix runs sequentially in both Chromium and WebKit:

1. valid saved session and identity confirmation;
2. expired or redirected session;
3. a context without cookies;
4. expiry during an idempotent scenario step;
5. successful continuation from the visible interrupted state.

Telegram journeys use only the separately approved QA account and the normal
Telegram authorization flow. If an external manual confirmation is required,
mark only Telegram-specific scenarios as blocked and continue CRM and Portal
work.

Before a browser journey, run the normal QA preflight with an evidence directory
outside the repository:

```bash
scripts/staging-qa-auth-preflight.sh /path/outside/repository/qa-auth-preflight
```

The preflight transfers the existing private QA profile and browser state only
through the disposable remote runner, uses the ordinary password plus enrolled
TOTP flow when the saved session is expired, requires an HTTP 200 authenticated
`/admin` page, checks all required Filament assets, and writes only redacted
status plus refreshed state to the private local profile. It does not print
credentials, cookies, or MFA codes.

For passwordless Portal acceptance, use the existing QA Client and its
configured staging email identity. Request a code through the Portal UI, retrieve
only that recipient's fresh message from staging Mailpit through SSH, and enter
the code in the same browser. Keep codes in automation memory and reuse the
saved Portal session during the journey. CRM QA authorization does not authorize
Portal or Telegram accounts.

## Acceptance and cleanup

Exercise important flows as `open → action → second action → result → reload →
return`, using the actual user controls. Wait for asynchronous UI changes and
completed saves before editing new repeater rows or reloading. HTTP status, DOM
presence, database rows, and mocks alone are not browser acceptance.

Real AI-provider evidence requires execution through the application runtime and
matching run/provider provenance. Never call a provider directly as a substitute.
Snapshot shared AI/settings before changes, restore test-only changes in cleanup,
and retain failed attempts and historical evidence. Safe fictional values are
allowed for field, validation, storage, and lifecycle checks, but must never be
presented as real client information or medical results. Do not invent medical
norms, diagnoses, scoring, formulas, recommendations, medical text, legal copy,
prices, or provider choices as business rules.

Keep technical fixtures out of the ordinary operational state. Use human-readable
illustrative records where helpful; ordinary CRM names must not contain `QA`,
`synthetic`, `fixture`, `test`, raw IDs, or invented medical/financial facts.
Temporary verification records may be cleaned up safely after verifying exact
identity, task provenance, dependencies, active jobs, and recoverable scope;
preserve required business and audit history and do not destroy necessary QA
access or data. For a synthetic Portal Client, use the CRM staging reset
lifecycle if safe. Staging permits necessary schema and record changes, but
before any potentially destructive action resolve the exact target and create a
recoverable backup.
Never reset the acceptance database or run `migrate:fresh`, `db:wipe`, or
`TRUNCATE` against staging.

If the direct path fails, diagnose the missing local binary, saved profile,
connection, or server response first. Report the exact unavailable capability;
do not replace it with new CI workflows, new accounts, or session bypasses.
