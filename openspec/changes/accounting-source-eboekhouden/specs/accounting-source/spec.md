## ADDED Requirements

### Requirement: An accounting source delivers the import exchange shape (REQ-ACS-001)

integriq MUST offer an accounting-source contract whose ledger accounts, relations and journals have the same fields as shillinq's auditfile parser output, plus a `sourceRef` of the form `<source>:<administration>:<kind>:<remote id>` on every record. A package that cannot deliver a part MUST say so with an unsupported answer and MUST NOT return made-up data.

#### Scenario: The live pull and the file import give the same records
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit against fixtures
- **GIVEN** fixtures of `GET /v1/ledger`, `GET /v1/relation` and `GET /v1/mutation` for one administration
- **WHEN** the e-Boekhouden source maps them
- **THEN** every ledger account has `code`, `name`, `type` and `sourceRef`, every relation has `code`, `name`, `type` and `sourceRef`, and every journal transaction balances to 0.00

### Requirement: An accounting source is read-only (REQ-ACS-002)

The e-Boekhouden client MUST refuse, before sending, any request other than `GET`, or `POST`/`DELETE` on `/v1/session`.

#### Scenario: A write is refused locally
@e2e exclude a guard with no screen of its own; covered by PHPUnit
- **WHEN** code asks the client for `POST /v1/mutation`
- **THEN** it throws and no HTTP request is made

### Requirement: Pulls are incremental and idempotent (REQ-ACS-003)

The source MUST pull mutations after a stored cursor (`id[gt]`), page with `limit`/`offset`, and advance the cursor only after the page is handed over. Re-running a pull over records already delivered MUST produce records with the same `sourceRef` and the same content hash.

#### Scenario: A re-run creates no duplicates
@e2e exclude covered by PHPUnit against fixtures
- **GIVEN** a pull that delivered mutations 1 to 250
- **WHEN** the same pull runs again from cursor 0
- **THEN** it delivers the same 250 `sourceRef` values with unchanged hashes, and a consumer keyed on `sourceRef` writes nothing new

#### Scenario: A rate limit keeps the cursor
@e2e exclude covered by PHPUnit with a mocked 429
- **GIVEN** the vendor answers `429` with `Retry-After: 2` twice
- **WHEN** the pull runs
- **THEN** it waits once, ends with a `rate-limited` finding, and the stored cursor is unchanged

### Requirement: Credentials stay in the credential store (REQ-ACS-004)

The API token MUST be an inject-only credential in the broker, set by an administrator, sent only in the body of `POST /v1/session`, and never written to a log or a call-log body.

#### Scenario: The token never reaches the call log
@e2e exclude covered by PHPUnit on the call log writer
- **WHEN** a pull runs
- **THEN** no call-log entry for the connection contains the API token or the session token

### Requirement: A reconciliation report compares trial balances per period (REQ-ACS-005)

The source MUST deliver ledger balances per period from `GET /v1/ledger/balances` so the consumer can report, per ledger code, the source balance, its own balance and the difference, and mark a period reconciled only when every difference is 0.00.

#### Scenario: A drift is shown
@e2e exclude the screen lives in shillinq's companion change
- **GIVEN** source balances for 2026-11 where code 8000 is 1000.00 and the consumer holds 990.00
- **WHEN** the report runs for 2026-11
- **THEN** 2026-11 is not reconciled and code 8000 shows a difference of 10.00

### Requirement: A sibling app reads an accounting source through a typed command (REQ-ACS-006)

A sibling app MUST read an accounting source only by dispatching `AccountingSourcePullRequestedEvent` with its app id, its declared connection key, its stored cursor and optionally a period (ADR-041). integriq MUST answer in the event with ledgers, relations, one page of mutations after the cursor, the next cursor, completeness, findings and, for a period, the balances. Anything it cannot serve MUST be a structured refusal; the event MUST never stay unanswered or carry the API token.

#### Scenario: A pull is answered in the event
@e2e exclude a cross-app command with no screen of its own; covered by PHPUnit with a fake source
- **GIVEN** shillinq declared the connection `eboekhouden`, linked to the enabled e-Boekhouden source
- **WHEN** shillinq dispatches the pull with cursor 0 and period 2026-11-01 to 2026-11-30
- **THEN** the result holds the ledger accounts, relations, the first page of mutations with `sourceRef` and `hash`, the next cursor, `complete` and the balances for 2026-11

#### Scenario: A disabled source is refused
@e2e exclude covered by PHPUnit
- **GIVEN** the linked e-Boekhouden source is disabled
- **WHEN** shillinq dispatches the pull
- **THEN** the event is refused with code `source-disabled` and no request reaches the vendor

### Requirement: The source page shows an accounting source's pull state (REQ-ACS-007)

The source page of an accounting source MUST show its cursor, last pull time and credential reference (never the token) and MUST list the latest pulls kept on the source (task 2.6). Re-pulling a period MUST be a link to the importing app, not an action here (ADR-041). Any other source MUST NOT show these parts. Board: integriq/IqAccountingSource.

#### Scenario: An administrator reads the latest pulls
- **GIVEN** an e-Boekhouden source whose pull state holds cursor 120 and two pulls by shillinq, one `ok` with 20 mutations and one refused with `source-disabled`
- **WHEN** the administrator opens the source page
- **THEN** the page shows cursor 120, the last pull time and the credential reference, and lists both pulls with their outcome, refusal code and counts
- **AND** the list ends with a link to re-pull or reconcile a period in shillinq

#### Scenario: Another source shows no pull state
- **GIVEN** a source whose auth is not `eboekhouden-session`
- **WHEN** the administrator opens the source page
- **THEN** neither the accounting-source data nor the latest pulls are shown
