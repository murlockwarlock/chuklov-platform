# Stage 1 operations, access, and handoff

This note is an operational handoff for the 05.12.2026 Stage 1 work. It is
evidence for the current staging candidate, not a replacement for the source
requirements or the owner document.

## Backup facts and restore probe

Before catalog and currency changes, staging backups were created on
2026-12-09:

| Artifact | Path on staging | SHA-256 | Result |
|---|---|---|---|
| PostgreSQL custom dump | `/opt/chuklov-staging/shared/backups/manual-stage1-preflight-20261209T093032Z.dump` | `09ccd99c1299d4ccd12415cbac098e7b8e5bfaef94d342ffb02d35155f2aaf7a` | `pg_restore -l` PASS |
| Uploaded-file archive | `/opt/chuklov-staging/shared/backups/manual-stage1-preflight-20261209T093032Z-storage.tar` | `f337a64a13da962ff21e418157e093eec7949c55e876d7047a33a0434b4c53b0` | `tar -tf` PASS |

Both files were mode `0600`. The dump contains PostgreSQL data; the archive
contains the shared application storage mounted at `/app/storage`.

An isolated restore probe was executed from the same artifacts. A temporary
database `stage1_restore_probe_20261209` restored 186 public tables,
4 organizations, and 191 medical test definitions. A separate temporary
storage directory restored 280 files totaling 17,319,212 bytes. The probe did
not replace the shared database, start a provider call, send a message, or
touch payment state. The temporary database and directory were removed by the
probe cleanup. Result: `PASS` for archive readability, PostgreSQL restore,
medical data readability, and file extraction.

The backup directory currently contains approximately 1,408 archives (about
3.25 GB), with observed dates from 2026-08-13 through 2026-11-18. No
application backup timer or cron schedule was found; the unrelated host
`dpkg-db-backup.timer` is not an application backup control. Retention,
off-host replication, and automated success alerting are therefore
`NOT CONFIGURED` until the owner chooses an operational policy. The presence
of an archive alone is not treated as restore evidence.

## Access map (no credentials)

| Area | Where it is managed | Current evidence |
|---|---|---|
| Staging server | SSH deployment configuration kept outside the repository; application root `/opt/chuklov-staging` | SSH access used for health, logs, backup and restore checks |
| Repository and Draft PR | GitHub `murlockwarlock/chuklov-platform`, branch `fix/stage1-05-12-2026` | PR #91 remains Draft |
| PostgreSQL | `postgres` service in the staging Compose project; database role and password are in the ignored staging environment | PostgreSQL 18 service healthy; isolated restore PASS |
| Redis, Horizon, scheduler | `redis`, `horizon`, and `scheduler` services in the same Compose project | Services healthy on the candidate |
| Telegram bot | Nutgram `telegram` service and its ignored staging environment | Service healthy; real Telegram client launch was not available in this control plane |
| Uploaded files | `/opt/chuklov-staging/shared/storage`, mounted read/write as `/app/storage` | Archive and isolated extraction PASS |
| CRM QA | Owner-provided private QA profile with normal login and MFA; browser state is outside the repository | CRM login and repeat browser checks PASS; secrets are not recorded here |
| Portal client QA | Separate owner-approved client profile | Current saved state returned 401; Portal acceptance is `NOT VERIFIED` |
| Zoom and Lava | Existing integration settings and provider accounts in the ignored staging environment/CRM | No credentials copied here; no new gateway was introduced for USDT |

The repository, staging environment, browser profiles, provider accounts,
tokens, passwords, MFA seeds, encryption keys, and `.env` contents are not
duplicated in this document.

## CRM guide for Denis and Evgeniy

### Orientation and roles

The left CRM navigation is grouped by the work it controls. **Clients** holds
the client card, questionnaire and protected files. **Sessions** opens a
client's medical sessions and the structured protocol. **Medical catalog**
contains tests, subtasks, rows, shared causes and their links. **Services**
contains service text, category, duration, format, price, media and payment
policy. **Specialists** contains the existing specialist cards and staff-only
contact fields. **Bookings** and **Work schedule** control slots and records.
**Settings** contains organization-level options such as categories and
currencies.

Administrators with the relevant organization permission can configure these
areas. A practitioner can work with assigned clients and sessions but cannot
change organization settings or view another organization. Clients receive
public service and specialist presentation only; specialist phone, e-mail,
Telegram and Instagram/contact fields are server-authorized staff data and are
not part of the client projection or API.

### Tests and catalog

Open **Medical catalog** and choose a test to edit its title, set, type,
active/default state, order, rows and allowed causes. Use the existing shared
cause directory; do not create a second directory. The 05.12 main order is
`1 → 5 → 6 → 2 → 3 → 4 → 7 → 9 → 36`. Test 25 is the specialized
biomechanics test with its fifteen documented rows, Test 36 is the
0–1000 energy-potential test, and the former 32 is inactive in the current
catalog while historical selections remain readable.

The catalog import accepts the template in
[`docs/templates/medical-cause-tags-import.csv`](../templates/medical-cause-tags-import.csv).
Required column: `Название причины`. Optional columns are `Группа`, `Активна`
and `Порядок`; `Привязки` is optional and uses
`test/subtest/row`, with several bindings separated by `|`. The importer
validates every test, subtest and row and reports the source row in an error.
Repeated names update the existing organization-scoped cause without
deactivating causes omitted from a later file. A binding updates the existing
test-cause link; it does not create a parallel medical rule. Import a reviewed
owner file, inspect the row-level errors, then use the linked cause in the
session and reload before accepting the result.

To add a test without a programmer, add a catalog record, select one of the
available generic form types, configure its rows and set, and save. To add a
tag, import it through the template, then bind it from the catalog or its
session row. Missing clinical names, thresholds or interpretations remain
`CONTENT REQUIRED`; they are not invented by the application.

### Services, categories, schedule, and currencies

Open **Services** to create or edit a service. Select a category from the
administrator-managed list, enter RU/EN names and descriptions, duration,
formats, price and currency, then upload media and save. **Categories** under
the Services group manages the initial list: `Консультация`, `Тестирование`,
`Массаж`, `Терапия`, `Трансформация`, and `Коучинг`. Changing the list does
not rewrite the category already saved on a service. A service with booking or
financial history can be archived; permanent deletion is available only when
the server confirms that no such history exists.

Currency settings use the existing model. THB, RUB, USD, EUR and USDT are
available as codes; USDT support stores and validates the currency but does
not claim that a new Lava or other payment gateway has been implemented.
Configure allowed currencies and rates only through the existing settings
surface.

Use **Work schedule** for working intervals, exceptions and locations. Use
**Bookings** for the journal and explicit booking lifecycle actions. Existing
bookings and sessions are not rewritten by category, specialist or catalog
changes.

## D-22 cleanup proposal (no deletion performed)

The following are proposals for owner review only. A read-only staging count
found 22 cause rows whose names contain a technical-looking synthetic/QA/test
marker; they currently have zero test links, zero session-test links, zero
session causes, zero session root causes, and zero client root-cause links. They
may be considered only after an administrator confirms each row in CRM and
checks audit history.

No specialist matched those markers, so there is no safe specialist candidate
from the read-only check. One client matched a marker filter, with zero
sessions and zero bookings; the name filter is not sufficient to identify it,
so it remains a review candidate rather than a deletion target. No session or
booking is proposed for deletion. Service 74 was used for the isolated D-9
save check and was restored to its prior empty state; it is outside this
proposal and remains for owner cleanup after D-13 if desired.

No candidate is to be deleted until the owner supplies an approved list with
organization, record identity and dependency decision. Real clients,
specialists, history, audit records, QA access, and `Synthetic…` causes remain
untouched.
