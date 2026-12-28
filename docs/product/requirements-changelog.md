# Requirements Changelog

## 2026-12-17 - D-18 medical questionnaire acceptance source

- Recorded the seven owner-supplied D-18 items from `Итоги приёмки 17.12 — для Ивана.md` in the existing requirements ledger: the nine approved complaint choices, per-complaint pain scores, optional complaint details, immediate repeatable operation/injury rows, protected analysis uploads inside the questionnaire, two versioned legal-consent marks, and the saved-view complaint projection.
- Kept the existing medical catalogue, master-only anamnesis, encrypted/history-preserving storage, protected attachment mechanism, and versioned legal-document evidence as the authoritative boundaries. No medical or legal content was inferred.
- D-18 remains `NOT YET VERIFIED` until the focused PostgreSQL, Chromium, WebKit, and responsive staging checks are recorded in the Draft PR.

## 2026-12-10 - Integration evidence reconciliation

- Reconciled the existing Stage 1 and implemented Stage 2 status language with evidence already recorded for PRs #80-#91.
- Kept `IMPLEMENTED`, `VERIFIED`, `PARTIALLY VERIFIED`, `OWNER ACCEPTED`, and configuration or external blockers distinct; no new product scope or owner acceptance was added.

## 2026-11-14 — Medical Stage 1 canonical requirements

- Added the canonical, source-traceable ledger in `docs/product/requirements/2026-11-14-medical-stage1.md` and `docs/product/requirements/2026-11-14-medical-test-catalog.md`.
- The three 2026-11-16 source documents replace the 2026-11-14 medical snapshot for this Stage 1 delta. The catalog authority now covers 13 form types and 32 tests; confirmed owner decisions, Denis proposals, and open questions remain separated in the existing REQ files. `Этапы реализации CRM Чуклова` continues to define the Stage 1–4 boundaries and later backlog.
- Existing compliant implementation is to be reused after verification; old medical data is retained. No functionality is marked implemented by the presence of this documentation.
- New medical requirements are tracked by stable REQ IDs. Stage 1 is split into delivery packages 1A, 1B, and 1C; Stage 2–4 requirements are preserved as backlog and are not current implementation scope.

## 2026-10-09 — Source-backed family/group visits

- Added the source-backed group-visit behavior without introducing family accounts: one Booking carries `Количество человек` (1–20), staff may extend only that Booking's calendar occupancy through `blocking_ends_at`, existing availability/conflict rules remain authoritative, and the one existing Finance lifecycle is unchanged. Detailed family/dependent access, medical-profile sharing, guardianship, and invitations remain owner/legal decisions.

## 2026-10-08 — Gift certificates

- Added the new Gift Certificate scope without rewriting v2.2 history: a fully paid Commerce purchase issues one same-currency stored-value certificate exactly once; ownership transfer uses a hashed single-use claim link; redemption is an organization-scoped, idempotent append-only Finance settlement against eligible same-currency Booking/Commerce obligations; corrections restore both Finance outstanding and certificate balance. Expiry, refunds, cash-out, cross-currency redemption, and Referral ServiceCredit coupling remain unimplemented.

## 2026-10-09 — CRM gift certificate sales

- Added the Finance CRM `Продать сертификат` flow: an active gift-certificate catalog offering creates the shared pending Commerce purchase and FinancialObligation without Lava, and existing manual settlement methods issue the certificate only after full payment.

## 2026-10-08 — CRM barter manual payment

- Normalized Barter as an explicit manual payment method with a required description of the consideration received. Its monetary valuation reduces the existing FinancialObligation; mixed payment remains multiple ledger entries and payment status remains derived.

## 2026-10-08 — CRM multi-booking creation

- Normalized the CRM batch-creation contract for multiple independent Booking records: shared booking parameters are entered once, selected slots come from the existing authoritative availability path, every slot is revalidated through `CreateBooking`, the batch is all-or-nothing, and per-slot idempotency replays do not create duplicates. MedicalSession bulk creation and new booking/notification engines remain out of scope.

## 2026-10-08 — Booking notification delivery remediation

- Normalized the confirmed-booking notification contract: after a successful Booking transaction, the existing Scenario Engine processor is queued immediately after commit for CRM, Telegram, and Client delivery; the durable event and idempotent scheduler remain the recovery path, and stale scheduler overlap is bounded and cleared during staging deployment.

## 2026-10-08 — CRM finishing pack owner-acceptance remediation

- Normalized the Pain VAS editing contract: the optional slider exposes a live numeric value, preserves the distinction between `null`, `0`, and `10`, and the session-dynamics projection includes the decrypted numeric value without changing protected storage.
- Normalized schedule-impact presentation: a detected future-booking impact produces a prominent warning, readable affected-booking list, actionable confirmation notification, and explicit acknowledgement; digest, locking, and no-silent-rewrite safety remain unchanged.
- Normalized Telegram test-send diagnostics for the observed media-group caption-position rejection by applying one consistent album setting, mapping the known rejection to a safe actionable code, and using only a safe attempt reference for unknown rejections.

## 2026-10-08 — CRM finishing pack normalization

- Normalized organization-scoped Client Notes as protected CRM data with author/date projection, permission enforcement, and audit metadata that never stores note plaintext.
- Normalized Client blacklist as a typed restriction with required reason, tenant-scoped filtering/status, audited old/new state, and no automatic Booking denial for authorized CRM staff.
- Normalized the Medical Profile projection into separate encrypted `Жалобы`, `Цели`, `Операции`, and `Травмы` fields while retaining legacy combined values without destructive rewriting.
- Normalized session Pain VAS as an encrypted numeric value constrained to 0–10; the existing narrative pain field remains available.
- Normalized the broadcast edit contract so unchanged private media is preserved through save, preview, and test delivery using the existing media architecture.
- Normalized standard CRM create-form wording to `Сохранить` and `Сохранить и создать ещё`, and clarified the default appointment reception address label.

## 2026-10-07 — Phase 1 bounded remediation normalization

- Normalized the owner-accepted CRM identity contract: a Client card shows verified Telegram state, a validated `@username` contact link when available, and the numeric Telegram ID only as secondary fallback.
- Normalized the owner-accepted CRM workflow contract: Booking Client search uses the shared organization-scoped ClientSearch abstraction for full name, phone, Telegram username, and email with rich labels; `Написать клиенту` opens the canonical CRM Messages conversation with the selected Client.
- Superseded the ordinary no-reassignment rule for referrals with an explicit authorized CRM administrator replacement operation. Replacement is append-only evidence with PostgreSQL uniqueness/locking and audit; historical referral rewards and Finance entries remain attached to the old relationship, and future qualification uses the new active relationship.
- Kept the accepted Finance and attachment contracts unchanged while closing their user-visible remediation paths: the Booking payment block uses the existing derived ledger projection, and the Messages attachment browser journey uses the existing private storage/application action.
- Normalized the accepted CRM presentation details for this closeout: the current referrer and replacement warning are visible before editing, source attribution is clearly separate from referral assignment, the Client page exposes `Новый сеанс` as a primary action, scheduling settings separate B2B meetings and post-test consultation, and protected client feedback uses human wording without changing its security boundary.
- Normalized the Booking creation journey: Booking continues to require a canonical Client, while authorized staff can create that Client inline with name plus optional phone/email/source; Telegram is not required, and language/timezone use server-derived defaults.

## 2026-10-03 — Owner-accepted booking, Telegram identity, and scheduling UX corrections

- Telegram booking confirmation resolves the callback Booking inside the current organization and matches its Specialist to the verified staff User after `ManageScheduling` authorization. Stale event-version, status, supported-format, locking, and idempotency guards remain in force; one CRM User may still serve multiple Specialists.
- Telegram staff `/start` routes are mutually exclusive. Verified external Telegram ID remains the identity authority; a validated current username is optional presentation metadata. Expired, already-connected, conflicting, and inactive-membership links receive human-readable responses only where persisted state distinguishes them.
- Specialist detail shows verified Telegram status and a safe `@username` profile link when available, without making numeric Telegram IDs primary staff information. CRM Booking required fields use human Russian copy. Portal Home changes its booking action only when the existing upcoming-Booking projection is present.
- Work Schedule keeps the existing exception model while naming its direct actions `Не работает` and `Вернуть по графику`, exposing custom-window editing as `Изменить рабочее время`, and showing the approved regular-schedule explanation. Scheduling Configuration labels clarify B2B duration and the consultation offered after test results.
- Staging 502 evidence points to nginx reaching a temporarily absent single app listener during forced container recreation; the request did not reach Laravel or PostgreSQL. The current deployment abstraction has no alternate candidate listener and atomic upstream switch, so deployment continuity requires a separate owner decision; no Booking creation code was changed for that incident.

## 2026-10-02 — Owner-confirmed Client Companion failure and takeover separation

- Added `REQ-AI-009` to separate execution failures, specialist requests, staff takeover, and AI pause. Retryable technical failures use the same inbound input with a new durable execution attempt; explicit requests keep AI active until staff deliberately takes over; Telegram and Portal share the authoritative Application actions.
- This normalizes the accepted remediation without rewriting historical source requirements.

## 2026-09-26 — Organization Base Currency for ordinary referral ServiceCredit

- Confirmed that ordinary Client ServiceCredit has one authoritative accounting currency: the organization's configured Base Currency. No client-specific accounting currency or parallel wallet is introduced.
- ServiceCredit earning normalizes fixed and percentage rewards through the existing organization FX configuration and stores immutable conversion evidence. Portal and CRM redemption accept the obligation settlement currency, calculate the base-currency debit through the configured rate and rounding mode, and retain the applied snapshot.
- Restoring a referral-credit payment returns the historical base-currency debit. PartnerCash, Partner payout currencies, and the existing Finance reconciliation authority remain unchanged; missing FX fails closed.

## 2026-09-26 — superseding owner decision for ordinary referrals and Partner assignment

- Superseded the earlier self-enrollment behavior: only authorized CRM staff may assign or reactivate a Partner. Portal, Telegram, and Mini App clients no longer receive a Partner activation CTA or endpoint.
- Confirmed that every ordinary Client has a stable referral identity/link and can earn one-level internal service credit for direct referrals. That credit is redeemable through the existing Finance obligation/payment flow for eligible goods, services, and bookings; ordinary Clients cannot request monetary payout.
- Preserved the separate Partner monetary reward and manual payout workflow. Historical service credit does not become withdrawable cash when CRM later assigns the Client as a Partner; multi-level referral/MLM remains unimplemented.

## 2026-09-09 — REQ-SEC-007 privileged access hardening

- Implemented the minimum production boundary for privileged staff/admin access: required Filament app-based MFA with recoverable codes, encrypted and audited MFA lifecycle changes, current-session invalidation, explicit logout-all-sessions, and active organization-membership enforcement.
- Kept ordinary client passwordless authentication separate. `REQ-SEC-007` is `CANDIDATE` pending the cumulative staging/browser owner-acceptance cycle; production remains closed.

## 2026-09-05 — REQ-REFERRAL-003 partner enrollment, campaign links, and partner cabinet

- Recorded the latest owner-confirmed Phase 1 partner operating model: a Partner is an existing organization-scoped Client with an auditable active/inactive enrollment, direct CRM activation, direct client self-enrollment, and a first-class CRM Partners workspace.
- Added multiple named campaign links with human-facing channel presets (Telegram, Instagram, YouTube, WhatsApp, Сайт, Другое), safe transition evidence, preserved first-touch attribution, per-link provenance/statistics, and historical readability after deactivation. Campaign links extend the existing ClientReferralIdentity and ReferralRelationship authorities rather than creating parallel identity or relationship systems.
- Confirmed Portal and Telegram Mini App partner cabinets expose registrations, authoritative Finance paid-client counts, conversions, per-currency reward balances, and manual payout lifecycle. Approved promotional copy and banners are not yet authoritative and remain deferred.
- Added `REQ-REFERRAL-003` as `CANDIDATE`; required PostgreSQL, hosted CI, browser, staging, review, and owner-acceptance gates remain open.

## 2026-09-05 — REQ-REFERRAL-002 reward accounting and manual partner payouts

- Resolved OQ-007 for the bounded Phase 1 referral reward foundation: rewards are organization-scoped, disabled by default, versioned, and configured for first/every authoritative Finance settlement with fixed or percentage calculation using integer minor units and explicit currency.
- Added append-only earned/reversed reward history and manual partner payout requests with per-currency reservations, auditable lifecycle transitions, and staff confirmation of external payment. Balances remain derived and currencies are never aggregated.
- Confirmed that only an authoritative ReferralRelationship and authoritative Finance settlement evidence qualify; organic source text, identity similarity, and marketing attribution alone never qualify. Redemption, expiry, automated provider payouts, MLM, and cross-tenant behavior remain out of scope.
- Added `REQ-REFERRAL-002`. Implementation remains a candidate pending PostgreSQL, hosted CI, staging, and owner acceptance.
## 2026-09-06 — Recovered appendix source reconciliation

- Reconciled recovered Appendix 1 as the onboarding/WebApp source and Appendix 2 as the Agent 1–4 prompt/role source in `docs/product/source-pack/`.
- Kept OQ-015 and the dependent 9 systems/MSQ definition work blocked because the recovered appendices do not contain the questionnaire bodies or scoring. No REQ-SURVEY-002 content was inferred or fabricated.
- This source reconciliation does not supersede the newer authenticated Portal, booking, location, timezone, legal, attachment, or AI safety requirements.

## 2026-09-04 — Phase 1 booking locations, viewer timezones, and specialist actions

- Extended the accepted scheduling contract into a single candidate slice for canonical UTC booking instants, independent client/specialist-viewer/physical-location timezones, client and specialist IANA preference provenance, multiple organization-scoped working locations, location-day rules, booking location/destination snapshots, and full HomeVisit occupied intervals.
- Added the specialist-facing CRM/Telegram timezone and action contract: specialist-local notification rendering, exact organization-scoped Booking deep links, authorized/idempotent quick confirmation for Requested Office/Online bookings, and review-only HomeVisit actions.
- Versioned the Telegram confirmation callback with the booking event version so a stale notification cannot confirm a later requested booking; the existing `ConfirmBooking` action remains the only status transition path.
- The previous single-office wording in OQ-012 is superseded. No payment-provider, Zoom-provider, route-optimization, M12, M16, or production scope is added.

## 2026-08-30 — REQ-ATTACHMENT-001 product-contract correction

- Clarified that the client Technical Specification requires private, validated medical attachments to become available to authorized same-organization staff after upload; it does not require malware quarantine or a scanner-backed cleared state.
- Removed the internally-added scanner/quarantine prerequisite from the active requirement while preserving private storage, signed access, tenant authorization, safe filename/path handling, MIME/content/extension/size validation, and audit evidence.

## 2026-08-27 — REQ-B2B-001 remediation candidate status

- Kept `REQ-B2B-001` in the truthful pre-acceptance `CANDIDATE` state after the independent M11D review returned `BLOCKED`; independent re-review, PostgreSQL verification, hosted CI, staging verification, and owner acceptance remain pending.
- Clarified that B2B sales-call duration is an organization-scoped CRM setting with no source-backed implicit duration. The source-backed B2B flow is not the later M12 paid 15-minute mentoring offer.
- Recorded the bounded remediation for documented Zoom agenda correlation, fail-closed unknown-create reconciliation, durable provider fencing/deadlines, shared scheduling availability, stale-ready suppression, preserved Scenario/Integration values, and typed specialist-answer authority. No requirement scope or M12 status changed.

## 2026-08-27 — REQ-B2B-001 M11D implementation candidate

- Added `REQ-B2B-001` for the source-backed Phase 1 B2B acquisition slice: explicit self-declared massage/bodywork specialist segmentation, the managed bot-sales CTA, one durable organization-scoped lead form, a Zoom sales-call request, and bounded CRM lead handling.
- The requirement explicitly excludes Phase 2 white-label, SaaS, tenant provisioning, subscription, billing, and bot-token behavior. B2B sales calls remain outside Booking and Finance while their scheduled intervals use the shared Specialist occupancy authority.
- The implementation candidate includes a provider-neutral video boundary with a Zoom Server-to-Server OAuth adapter, durable provider synchronization, and shared Telegram/Portal Application actions. PostgreSQL-specific integration and concurrency coverage exists but is not run locally because the configured PostgreSQL server is unavailable.

## 2026-08-27 — REQ-CRM-002 accepted and merged

- Recorded the accepted M11C implementation for `REQ-CRM-002`: read-only organization-scoped CRM analytics dashboard projections, shared period filter, least-privilege widgets, source-record reconciliation coverage, and explicit historical/operational metric definitions are merged into main at `978eca9b86cb88f9a5b02b66cc28fe2d8b60026f`.
- Reserved the explicit `Не указан` source bucket so low-count unattributed clients cannot be folded into `Другие`; `Другие` contains only overflow known sources and the source result remains bounded.
- Follow-up remediation keeps authoritative known-versus-unknown attribution identity separate from display text; a known literal source `Не указан` is presented as `Источник: Не указан` while the reserved unknown bucket remains `Не указан`.
- Final source-identity remediation keeps structural semantic kind/value separate from presentation labels for referral, direct, UTM, unknown, and generated overflow buckets; collision-safe namespaces preserve unique user-visible labels without changing normalized attribution authority.
- No requirement scope was expanded. M11A/M11B semantics, OQ-007, OQ-015, and M12 remain unchanged.

## 2026-08-24 — Owner-confirmed product-neutral referrals

- Updated `REQ-REFERRAL-001`: one durable organization-scoped referrer Client → referred Client relationship may be established automatically through a referral link or manually by authorized CRM staff, with bounded provenance, audit, first-touch protection, and no silent reassignment.
- Confirmed that the relationship is reusable across current paid practitioner/healer services and future paid bot subscriptions, courses, and bot sales; it does not belong to Booking, Service, Finance, subscription, course, or bot commerce.
- Clarified that M11A records neutral commercial/finance evidence separately from future conversion qualification and reward accounting. OQ-007 remains OPEN for product/program qualification and all reward economics and lifecycle rules.

## 2026-08-16 - M8 survey source provenance blocker

- Verified that the approved local v2.2 specification and changelog require “9 systems” and MSQ but do not contain their full questions, answer options, scoring, thresholds, tags, or result text; the changelog says the long questionnaires were moved to separate documents that are not present locally.
- Added OQ-015. Generic engine, deterministic report, repeat comparison, Scenario, CRM, Portal, tenant, and privacy work can proceed, but REQ-SURVEY-002 and M8 completion remain blocked until source-backed definition material is supplied. No medical questionnaire content is inferred or fabricated.

## 2026-08-16 - Owner-confirmed M10 AI product and architecture contract

- Added `REQ-AI-008` to define M10 as a controlled organization-scoped AI platform rather than a single provider/model integration. Ordinary supported agents, prompts, provider/model selection, context policies, safe tools, operational limits, and release controls must be manageable from authorized CRM surfaces within typed application-defined boundaries.
- Expanded `docs/architecture/ai.md` as the normative M10 contract for provider capabilities and credentials, immutable configuration provenance, prompt import/export and variables, bounded inspectable context, RAG/tool/output safety, durable runs and step traces, retry/idempotency/failover, usage/cost/budgets, playground/evaluations, monitoring/errors, human review, medical privacy, retention, streaming, replay, permissions, and completion criteria.
- M10 remains `NOT_STARTED`. This clarification adds no AI production code, provider calls, migrations, CRM resources, or M7 scope/status changes.

## 2026-08-15 — M6 finance / multi-currency acceptance traceability

- Implemented `REQ-CURRENCY-001`–`REQ-CURRENCY-003`: financial records retain explicit base, display, payment, and settlement currency roles; organization settings control supported currencies, manual conversion, deterministic rounding, and force-single-currency behavior; fixed supported Service prices take precedence over conversion; and applied rate/rounding snapshots remain historical.
- Implemented `REQ-PAYMENT-001`–`REQ-PAYMENT-003`: Money uses exact integer minor units and centralized currency precision; obligations and an append-only auditable ledger derive balance/status; authorized CRM staff can record full, partial, and corrected manual payments with typed methods, timestamps, actor, notes, and private receipt metadata.
- Implemented `REQ-PAYMENT-004`: priced completed bookings create idempotent obligations, outstanding receivables reconcile to ledger entries, CRM and Client Portal expose organization/client-scoped debt, and debt reminders use the existing Scenario Engine with a rechecked outstanding-debt condition.
- Implemented `REQ-PAYMENT-005`: the provider-neutral `PaymentGateway` boundary proves server-calculated amounts, trusted normalized settlement evidence, provider-event verification/deduplication, idempotency, and reconciliation through a deterministic fake adapter only.
- Independent remediation re-review returned GO FOR M6 CLOSEOUT. `REQ-CURRENCY-001`–`REQ-CURRENCY-003` and `REQ-PAYMENT-001`–`REQ-PAYMENT-005` are accepted for M6. `REQ-PAYMENT-006` and OQ-005 remain future/open for M13; no real payment provider, checkout, provider signature algorithm, or refund API was added.

## 2026-08-15 — M5B scenario-family implementation traceability

- Implemented `REQ-NOTIFY-001`–`REQ-NOTIFY-007` on the accepted M5A engine: CRM-configured delays and bounded repeats, typed `booking.completed`/`onboarding.started` rules, immutable action snapshots, idempotent sequence materialization and delivery, RU/EN version-pinned templates, consent-aware onboarding re-engagement boundaries, configured no-next-booking retention evaluation, and organization-scoped internal member/role recipients with verified-channel revalidation.
- Seeded organization-safe editable RU/EN post-session +24h, +48h, and conditional +72h rules without overwriting owner changes. The exact business meaning of the conditional +72h guard remains OQ-014; survey/test and AI behavior remain future work.
- Clarified that retention considers only future `REQUESTED` and `CONFIRMED` bookings within the configured window; onboarding re-engagement consumes the existing internal progress record and does not restore the removed client-facing wizard.

## 2026-08-14 — Owner-confirmed authenticated Client Portal IA

- Superseded the visible four-stage onboarding presentation in REQ-PORTAL-003 with an internal versioned progress record; authenticated clients enter the useful Portal immediately and the legacy onboarding route is not a product destination.
- Confirmed REQ-PORTAL-004 progressive profiling behavior: optional fields do not globally gate Portal access, action-specific data is collected just in time, and attribution/technical fields are derived or hidden.
- Confirmed a CHUKLOV-first authenticated shell, persistent RU/EN client locale selection, desktop navigation, Mini App/mobile bottom navigation, direct Profile access, and authentication UI disappearing after success.
- Confirmed that existing immutable/versioned consent semantics remain unchanged; absent an explicit global legal gate, published consents are presented directly in Profile rather than as a generic onboarding step.

## 2026-08-14 — Owner-confirmed Phase 1 specialist selection

- Confirmed that the current client booking journey has one bookable specialist, Евгений Чуклов, so the Portal preselects that specialist and does not ask the client to make a redundant choice.
- Confirmed that the specialist selector remains available when a service later has multiple eligible specialists; the domain assignment and authorization rules remain unchanged.

## 2026-08-14 — Owner-confirmed calendar booking interaction

- Confirmed that REQ-BOOKING-002 client availability is presented as a focused service/specialist/format/calendar/time/confirmation journey rather than a single form with a multi-day slot dump.
- Confirmed that date range bounds remain an internal availability query detail; ordinary clients see a month calendar, unavailable dates are disabled, and only the selected date's start times are rendered.
- Confirmed that booking creation continues to use the authoritative server slot and existing UTC/IANA, assignment, conflict, idempotency, and organization-scope guarantees.

## 2026-08-14 — Owner-confirmed booking visual remediation

- Confirmed that the client booking surface must materially follow the approved CHUKLOV reference: a calm contained wizard, readable responsive stepper, service rows, format chips, calendar/time card composition, and clean confirmation rather than a backend-shaped form.
- Confirmed that mobile and Telegram Mini App clipping, collapsed weekday/date grids, horizontal overflow, and unreadable time walls are blocking defects; the same selected-day-only availability behavior applies at narrow widths.
- Confirmed that a single bookable Евгений Чуклов is server-selected and omitted from the intermediate choice/context UI, while the selected specialist remains visible as confirmation information and a future multi-specialist service can expose a real choice step.

## 2026-08-14 — Owner-confirmed Telegram web authentication

- Amended REQ-PORTAL-005 and REQ-SEC-004 so ordinary web offers Telegram and passwordless email as independent authentication methods.
- Confirmed a short-lived, single-use, browser-bound Telegram deep-link handshake using authentic bot evidence; verified identities resolve an existing organization-scoped Client or create one without matching by display name or username.
- Retained verified fresh non-replayed initData for Mini App authentication and session regeneration after every successful authentication method.

## 2026-08-14 — Telegram Mini App automatic authentication

- Clarified REQ-PORTAL-002 so a Mini App with valid Telegram initData submits verified authentication once on entry, without a second manual login button.
- Confirmed that failures expose a localized retry action and never trust frontend identity fields or automatically authenticate an ordinary browser.

## 2026-08-13 — M4 final narrow remediation

- Verified the REQ-SCHEDULING-001 schedule-impact acknowledgement boundary in Filament, including staff-visible affected-booking previews, retained digests, changed-set rejection, quick Specialist deactivation, and exception deletion.
- Verified REQ-TIMEZONE-002 display-local date handling across DST midnight transitions and synchronized current client timezone preference on Portal reschedule surfaces without rewriting historical booking metadata.
- Verified REQ-BOOKING-010 retry-safe creation key rotation: missing keys remain rejected, same-intent retries retain their key, and accepted distinct intents receive a fresh key.

## 2026-08-13 — M4 independent-review remediation

- Amended REQ-TIMEZONE-002, REQ-BOOKING-007, REQ-BOOKING-009, REQ-BOOKING-010, and REQ-SCHEDULING-001 with verified stale-command protection, required durable creation idempotency, current-preference display semantics, safe CRM history projections, and bound schedule-impact acknowledgement.
- Verified the amendments with adverse Unit/Feature coverage, PostgreSQL process-level reschedule and same-key creation races, BookingEvent DELETE immutability coverage, full quality/CI gates, and shared Portal desktop/mobile E2E coverage.

## 2026-08-13 — M4C owner decisions and implementation traceability

- Resolved OQ-002 with an organization-configurable cancellation/reschedule cutoff, initial Phase 1 default 1440 minutes, staff reasoned override, pending HOME_VISIT withdrawal, stable booking identity/calendar UID on reschedule, and no M4 payment/refund consequences.
- Resolved OQ-010 with explicit future-booking impact calculation, CRM warning/acknowledgement, durable booking preservation, derived scheduling-attention visibility, and audited acknowledgement.
- Resolved OQ-011 with dedicated typed terminal NO_SHOW status and staff/time authorization; rejected requests remain separate.
- Resolved OQ-012 with one organization-level Phase 1 office context and booking-specific HOME_VISIT destination data; no speculative Location aggregate or multi-site capacity.
- Updated REQ-TIMEZONE-001/002, REQ-BOOKING-001/003/004/005/006/007/011, and REQ-SCHEDULING-001 to record the accepted M4 lifecycle, timezone, payment-handoff, schedule-impact, and location boundaries.

## 2026-08-13 — Owner-review backlog normalization

- Added Phase 1/M4 requirements for idempotent booking creation, schedule-mutation safety, and explicit operational booking outcomes; linked unresolved schedule-conflict, `NO_SHOW`, and location-model decisions to OQ-010 through OQ-012.
- Added future CRM/security/data requirements for controlled client merge, staff MFA/session revocation, historical retention semantics, client data lifecycle, and support impersonation controls.
- Added future communication-preference requirements, clarified the attachment malware-scanning/quarantine production boundary, and extended AI governance requirements for classified-data policy, bounded usage/cost, safe provider failure, and preserved provenance.
- Added OQ-013 for jurisdiction-specific client data lifecycle rules. M4 implementation status and active plans remain unchanged.

## 2026-08-13 — M4B owner decision and implementation traceability

- Resolved OQ-009 as an explicit organization-scoped many-to-many Specialist-Service assignment. Assignments are required for availability and booking creation, managed by authorized CRM staff, tenant-safe, and removable without changing historical bookings.
- Clarified REQ-BOOKING-002/003: unassigned pairs have no client availability; HOME_VISIT `PENDING_REVIEW` is non-blocking and approval must recheck the preferred interval transactionally before it becomes blocking.

## 2026-08-12 — M3 owner clarification

- Added `REQ-SPECIALIST-001`: one organization-owned Specialist/Practitioner entity with display/full name, active state, optional same-organization staff User link, optional IANA timezone, audited management, and no implied schedule or service assignment.
- Added `REQ-NOTIFY-007` for future organization-configured internal notification recipients and verified delivery-channel selection by event type; implementation remains in Milestone 5.
- Added `REQ-MEDICAL-SEC-001` for a future application encryption boundary supporting organization-scoped key resolution and key rotation; implementation remains in Milestone 7.
- Added OQ-009 to defer any specialist-to-service relationship decision to Milestone 4 scheduling.
- Clarified that specialist staff links are proven by active same-organization `OrganizationMembership` rows; legacy `users.organization_id` is not an authorization or membership source.

## 2026-08-13 — M3 implementation traceability

- Marked `REQ-CRM-001`, `REQ-CLIENT-003`, `REQ-SPECIALIST-001`, `REQ-SERVICE-002`, `REQ-PRODUCT-001`, and `REQ-CHANNEL-004` implemented after the organization-scoped CRM, catalog, specialist, restriction, and managed-content slices were added with focused and PostgreSQL coverage.

## 2026-08-12 — M2 owner decisions

- Resolved OQ-001 as passwordless ordinary-browser email authentication with short-lived single-use bounded verification codes, Laravel session regeneration, provider-neutral delivery, and no reusable passwords or SMS OTP.
- Resolved OQ-006 as versioned organization-scoped legal documents and exact published-version consent evidence. Legal wording remains managed content; Phase 1 is platform-controlled and an organization cannot self-enable organization-managed wording.
- Added M2 traceability for verified email/Telegram identity boundaries, future provider-neutral email communication readiness, canonical timezone-aware instants/IANA timezone context, and centralized portal date/time presentation.

## 2026-08-12 — Normalized baseline

- Created stable executable `REQ-*` records from client v2.2, the client changelog, owner-confirmed decisions, non-superseded historical confirmations, and architecture constraints.
- Preserved historical details for progressive profiling, configurable cancellation cutoff, managed static content, broadcasts, abandoned-flow re-engagement, multi-test/stagnation behavior, booking block, home-visit payment choice, and feature readiness.
- Explicitly excluded superseded technical suggestions such as Laravel 12, `master_id` tenancy, Celery, mandatory Phase 1 S3, combined booking/payment status, raw DICOM, and premature microservices.
- Recorded unresolved product behavior in `open-questions.md` without guessing.
