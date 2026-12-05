# Tasks: sources-database-adapter

Kind: code. Size M. Row `integriq:src-database`.

## Implementation tasks

### Task 1: The database adapter
- **spec_ref**: `openspec/changes/sources-database-adapter/specs/data-infra-connectors/spec.md#requirement-a-relational-database-is-a-source-with-declared-statements-req-dbsf-001`
- **files**: `lib/Service/Adapter/DataInfra/DatabaseAdapter.php`, `lib/AppInfo/Application.php`
- **acceptance_criteria**:
  - GIVEN a source with a read statement WHEN the adapter runs it with a parameter THEN the rows come back and the statement's SQL was bound, not concatenated
  - GIVEN an undeclared statement name WHEN called THEN it is refused before any connection is opened
- [x] Implement
  - `DatabaseAdapter` (`data-infra-database`, capabilities read, write, schema-discover, query) over `DatabaseConnectionFactoryInterface`; `DbalDatabaseConnectionFactory` / `DbalDatabaseConnection` hold the only DBAL code (Nextcloud's DBAL 3 or 4). `DatabaseStatement` checks a declaration (one statement, named placeholders only, every placeholder declared) and binds by name and type. Undeclared names and wrong kinds are refused before a connection opens; the password comes from `configuration.authentication.password` through `BrokeredCallService::hydrateInjectableCredentials()`, an inline password is refused; timeout per platform (PostgreSQL `statement_timeout`, MySQL `max_execution_time`, MariaDB `max_statement_time`, SQL Server driver option), page cap 5000, default 500. `health()` names a missing extension. Registered in the integration registry (`ServiceBindings::boot`).
- [x] Test (PHPUnit against PostgreSQL and MariaDB containers in the dev compose; a missing driver reported by health)
  - Run 28 Nov 2026: `tests/Integration/Database/DatabaseAdapterLiveTest.php` against PostgreSQL 16.10 and MariaDB 10.11.14 (sandbox servers standing in for the compose containers), 12/12 with 36 assertions. On both servers: 1,200 rows read as keyset pages of 500/500/200, each id once; a parameter is bound (an injection string matches nothing); a declared write changes one row; discovery lists `zaken` with its four columns and no system catalogue; the 2 s timeout ends a 5 s sleep; a refused login never carries the password. It self-skips unless `INTEGRIQ_TEST_PGSQL`/`INTEGRIQ_TEST_MYSQL` and `INTEGRIQ_NC_ROOT` are set (the bootstrap then maps the server's real doctrine/dbal, since the unit-test stubs lack constants DBAL needs, such as `ParameterType::ASCII` and `Types::BIGINT`). The missing driver in health stays covered by `DatabaseAdapterTest`.
  - PHPUnit: `DatabaseStatementTest` (12), `DatabaseAdapterTest` (11, fake connection: brokered password, binding, keyset pages, cap, undeclared statement opens nothing, kind, inline password, broker refusal, missing driver in health). Checked by hand against PostgreSQL 16 (1,200 rows read as 500/500/200, a 2 s timeout cancels `pg_sleep(5)`, discovery leaves out the system catalogue, the password never appears in an error) and against SQLite on DBAL 3 and 4. Not done: the PHPUnit run against PostgreSQL and MariaDB containers in the dev compose.

### Task 2: Statements and schema discovery on the source page
- **spec_ref**: `openspec/changes/sources-database-adapter/specs/data-infra-connectors/spec.md#requirement-a-relational-database-is-a-source-with-declared-statements-req-dbsf-001`
- **files**: `lib/Settings/integriq_register.json` (source `statements`, `database` connection fields, corrected `type` description), the source detail page, `l10n/nl.json`, `l10n/en.json`
- **acceptance_criteria**:
  - GIVEN an administrator on a database source WHEN they open schema discovery THEN tables and columns are listed, and a test run of a statement shows the first page and its duration
- [x] Implement
  - Register fragment `register.d/sources-database-adapter.json` (source 1.9.0: `database`, `statements`, the corrected `type` description, `file` dropped). Routes `databaseSource#schema` and `#testStatement` (admin only, `DatabaseSourceController`; the test run reads at most 50 rows and never runs a write statement), in `openapi.json`. Body widget `DatabaseSourcePanel` on SourceDetail: connection, read-only advice or the write warning, statements with Test the statement (first page and duration), Show tables and columns. en and nl strings.
- [x] Test (Playwright)
  - Run live 25 Nov 2026 on NC 34 + MariaDB: `tests/e2e/database-source.spec.ts` 2/2 pass, the zaken-sinds run against a MariaDB `zaken` table (`E2E_DB_DRIVER=pdo_mysql`, read-only user without password). The panel is found by the section's test id, since `CnBodySections` replaces the component's own.
  - Written: `tests/e2e/database-source.spec.ts` (the panel and an unreachable database on any instance; the zaken-sinds test run when `E2E_DB_HOST` names a database). Not run yet: needs a live instance. Vitest `databaseSourcePanel.spec.js` (8), `DatabaseSourceControllerTest` (5).

### Task 3: The database branch of the synchronization engine
- **spec_ref**: `openspec/changes/sources-database-adapter/specs/data-infra-connectors/spec.md#requirement-a-synchronization-reads-from-a-database-page-by-page-req-dbsf-002`
- **files**: `lib/Service/SynchronizationService.php`
- **acceptance_criteria**:
  - GIVEN a synchronization with sourceType database and a keyset read statement WHEN it runs over 1,200 rows with a page of 500 THEN three pages are read and 1,200 objects are mapped
- [x] Implement
  - `getAllObjectsFromDatabase()`: `sourceConfig.statement`, `parameters`, `pageSize`; pages until a short page, a test run returns one row, a later failure keeps what was read and marks the fetch incomplete, a key that does not advance stops. `updateTargetDatabase()`: `targetConfig.statement`, `deleteStatement`, `idField`. The adapter is resolved from the container when a database synchronization first needs it.
- [x] Test (PHPUnit with a fake adapter; one run against the PostgreSQL container)
  - Run through the engine 28 Nov 2026 on NC 34.0.6 + MariaDB, reading PostgreSQL 16.15 (sandbox server in place of the container): a `database` source (`pdo_pgsql`, read-only user, `zaken-sinds` keyset statement), a mapping row to `{zaakId, onderwerp}`, and a synchronization `sourceConfig {statement: zaken-sinds, pageSize: 500, idPosition: id}` into an OpenRegister schema. `POST /api/synchronizations/{id}/run` answered found 1200, created 1200, invalid 0; the target holds 1,200 objects, zaakId 1 to 1200. A second run: found 1200, skipped 1200, created 0, updated 0. PostgreSQL's statement log of that run shows exactly three reads, `SELECT id, onderwerp FROM zaken WHERE id > $1 ORDER BY id LIMIT $2` with `$1` = 0, 500, 1000 and `$2` = 500, so the values were bound and the pages were 500/500/200.
  - PHPUnit with a fake adapter: `SynchronizationDatabaseBranchTest` (7, including 1,200 rows in three pages of 500). Not done: the run through the engine against the PostgreSQL container.

### Task 4: Category contract and seed
- **spec_ref**: `openspec/changes/sources-database-adapter/specs/data-infra-connectors/spec.md#requirement-a-relational-database-is-a-source-with-declared-statements-req-dbsf-001`
- **files**: the connector manifest entry, `lib/Settings/integriq_seed_data.json`, `docs/`
- **acceptance_criteria**:
  - GIVEN the store page WHEN opened THEN the database adapter is listed with its capabilities
- [x] Implement
  - The store lists the adapter under Data infrastructure (`CatalogRegistryService` category override, test added). Seed: the dormant `example-postgres` with `zaken-sinds`. Docs: `docs/administrators/sources/database.md`. Not built: a `connectors[]` manifest entry; the manifest schema of @conduction/nextcloud-vue allows no such key (additionalProperties false), and S3 has none either.
- [x] Test (the REQ-DIC-001 to REQ-DIC-006 checks of the category spec)
  - `DatabaseSourceDeclarationTest` (2), `CatalogRegistryServiceTest::testTheDatabaseAdapterIsListedUnderDataInfrastructure`. REQ-DIC-002's manifest entry is not checked, see above.
  - 2026-12-05 (lane integriq-1): REQ-DIC-002 is unbuilt for every data-infrastructure adapter, S3 included, because nextcloud-vue's manifest schema refuses a `connectors` key. It moved to its own change, `data-infra-connector-manifest-entries` (nextcloud-vue schema first, then the entries for S3 and the database adapter), so this change no longer carries it.

## Verification
- [x] `openspec validate sources-database-adapter --type change --strict` passes (openspec 2.2.0, 25 Nov 2026)
- [x] No TimedJob class added (REQ-DIC-005)
- [x] PHPUnit and Playwright run, exit codes read
  - PHPUnit: the unit tests of this change pass (`DatabaseStatementTest`, `DatabaseAdapterTest`, `SynchronizationDatabaseBranchTest`, `DatabaseSourceControllerTest`, `DatabaseSourceDeclarationTest`), and `DatabaseAdapterLiveTest` passes 12/12 against PostgreSQL and MariaDB (28 Nov 2026). Playwright: `tests/e2e/database-source.spec.ts` 2/2 (25 Nov 2026).
