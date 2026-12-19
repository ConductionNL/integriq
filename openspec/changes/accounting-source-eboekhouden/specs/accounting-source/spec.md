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
