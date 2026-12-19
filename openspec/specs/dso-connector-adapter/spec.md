---
status: done
---

# dso-connector-adapter Specification

## Purpose

Integriq's DSO (Digitaal Stelsel Omgevingswet) connector layer: every
Verzoek received on the signed STAM koppelvlak webhook is translated by a
fixed translator and persisted as a `dso_verzoek`, mapped verzoeken are
listed and read over an authenticated REST surface, and status/besluit
updates go back to DSO-LV through a provider seam (`log` sandbox default,
`rest` binding) with a `dso_message` audit row per attempt. The webhook,
its signature check, the account it acts as and the activity-to-case-type
mapping are specified in `dso-omgevingsloket`. DSO-LV certification and the
production/pre-productie endpoint are out of scope.

Synced from the archived change `2026-07-15-dso-connector-adapter`, whose
delta was never merged into a main spec. Its REQ-005 (declared `ns#Case`
handoff and `POST /api/dso/verzoeken/{id}/handoff`) is not carried over:
`2026-11-25-retire-dso-case-handoff` removed it, and the case system now
makes the case from the mapped verzoek (`dso-omgevingsloket` REQ-DSO-021).

## Requirements

### Requirement: DSO outbound provider abstraction with log and REST bindings (REQ-001)

Integriq MUST expose a `DsoConnectorProviderInterface` seam through
which every outbound DSO message (`status` or `besluit`) is dispatched,
selected at runtime via the active `type=dso` source's
`configuration.provider` (`log`|`rest`), defaulting to the sandbox `log`
provider so an unconfigured deployment never dispatches a live call. The
`rest` binding (`DsoClient`) MUST send an `Authorization: Bearer <token>`
header built from `configuration.authentication.encryptedToken`, decrypted
via `OCP\Security\ICrypto` (never a plaintext fallback), and route
`type=status` to `{baseUrl}/statussen` and `type=besluit` to
`{baseUrl}/besluiten`.

#### Scenario: The log provider sends nothing over the network and returns a synthetic ref

- GIVEN a `type=dso` source with no `configuration.provider` set (or
  `provider` absent entirely)
- WHEN an outbound status/besluit dispatch is attempted
- THEN the sandbox `log` provider is used, no network call is made, and a
  synthetic `MOCK-DSO-<n>` reference is returned
- @e2e exclude outbound provider wire behaviour: whether a request leaves for the DSO host, and with which header and path, shows on no page; covered by PHPUnit

#### Scenario: The REST provider sends the expected Bearer auth header

- GIVEN a `type=dso` source with `configuration.provider=rest` and a valid
  `encryptedToken`
- WHEN an outbound status dispatch is attempted
- THEN the request carries `Authorization: Bearer <decrypted token>` and is
  POSTed to `{baseUrl}/statussen`
- @e2e exclude outbound provider wire behaviour: whether a request leaves for the DSO host, and with which header and path, shows on no page; covered by PHPUnit (MockHandler)

#### Scenario: A missing credential fails before any request is dispatched

- GIVEN a `type=dso` source with `configuration.provider=rest` and no
  `authentication.encryptedToken`
- WHEN an outbound dispatch is attempted
- THEN `DsoProviderException` is thrown and no HTTP request is made
- @e2e exclude outbound provider wire behaviour: whether a request leaves for the DSO host, and with which header and path, shows on no page; covered by PHPUnit

### Requirement: Inbound Verzoek translation with a literal-leak guard (REQ-002)

Integriq MUST translate a parsed DSO Verzoek
(`DSOParserService::parseVerzoek()`'s output) into the normalised
`mappedTitle`/`mappedSummary`/`mappedChannel`/`mappedPriority` fields a
`dso_verzoek` record carries, via a FIXED (not admin-configurable)
translator (`DsoRequestTranslator`). A Verzoek with a missing or empty `verzoekId`, or with a `type`
that is not `aanvraag`, `melding`, `informatieverzoek` or `vooroverleg`, — the correlation
reference the outbound leg depends on — MUST raise
`DsoTranslationException` before any normalised mapping is returned; the
caller MUST NEVER fabricate or guess a `verzoekId`.

#### Scenario: A full aanvraag Verzoek translates to mapped

- GIVEN a parsed Verzoek with `type=aanvraag`, at least one activiteit
  carrying an `omschrijving`, a `projectbeschrijving`, and an `aanvrager.bsn`
- WHEN the Verzoek is translated
- THEN `mappedTitle` is the first activiteit's name (`activityName`, else
  `omschrijving`), `mappedSummary`
  includes every activiteit label plus the projectbeschrijving,
  `mappedChannel` is `omgevingsloket`, `mappedPriority` is `hoog`, and
  `requester.bsn` is populated
- @e2e exclude a function over a parsed Verzoek (DsoRequestTranslator), which no page calls; the stored result shows on the DSO applications page, see REQ-003; covered by PHPUnit

#### Scenario: A partial melding Verzoek still translates with fallbacks

- GIVEN a parsed Verzoek with `type=melding`, one activiteit with only a
  `code` (no `omschrijving`), no `projectbeschrijving`, no `aanvrager`
- WHEN the Verzoek is translated
- THEN `mappedTitle`/`mappedSummary` fall back to the activiteit code,
  `mappedPriority` is `normaal`, and `requester.bsn` is `null` — translation
  succeeds, it is not a failure for merely-thin (but valid) data
- @e2e exclude a function over a parsed Verzoek (DsoRequestTranslator), which no page calls; the stored result shows on the DSO applications page, see REQ-003; covered by PHPUnit

#### Scenario: A Verzoek with no verzoekId is refused, not fabricated

- GIVEN a parsed Verzoek with no `verzoekId` key (or an empty string)
- WHEN the Verzoek is translated
- THEN `DsoTranslationException` is raised naming the missing `verzoekId`,
  and no normalised mapping is returned — the correlation reference is
  never guessed
- @e2e exclude a function over a parsed Verzoek (DsoRequestTranslator), which no page calls; the stored result shows on the DSO applications page, see REQ-003; covered by PHPUnit

### Requirement: `dso_verzoek` lifecycle with per-verzoek isolation (REQ-003)

Integriq MUST persist every DSO Verzoek received on the signed STAM
koppelvlak webhook as a `dso_verzoek` OR record with lifecycle
`received → mapped | failed`, isolated per verzoek — a translation failure
on one verzoek MUST NOT affect another verzoek received before or after it.
A translation failure is stored (`status=failed`, `errorDetail` set) and
the webhook still answers HTTP 202 Accepted. A verzoek that could not be
stored at all is answered HTTP 503 so DSO-LV delivers it again
(`dso-omgevingsloket` REQ-DSO-001). Integriq hands no verzoek off to a case
(`dso-omgevingsloket` REQ-DSO-021); records stored before that change may
still read `handed_off`.

#### Scenario: Successful ingest reaches mapped

- GIVEN a signed, valid DSO Verzoek payload with a populated activiteit
- WHEN the STAM koppelvlak receives it
- THEN a `dso_verzoek` record is persisted with `status=mapped` and the
  normalised `mappedTitle`/`mappedSummary`/`mappedChannel`/`mappedPriority`
  fields populated
- @e2e exclude covered by `tests/Unit/Service/DsoIngestServiceTest.php::testIngestReachesMappedForValidVerzoek` (phpunit); backend behaviour with no browser surface

#### Scenario: A translation failure isolates to one verzoek

- GIVEN one Verzoek missing `verzoekId` (fails translation) followed by a
  second, valid Verzoek
- WHEN both are ingested in sequence
- THEN the first `dso_verzoek` record has `status=failed` with
  `errorDetail` set, the second has `status=mapped`, and the two records
  have distinct uuids — the failure of the first never affects the second
- @e2e exclude covered by `tests/Unit/Service/DsoIngestServiceTest.php::testTranslationFailureIsolatesToOneVerzoek` (phpunit); backend behaviour with no browser surface

#### Scenario: A translation failure is still acknowledged with 202

- GIVEN a signed, schema-valid DSO Verzoek payload that the translator
  refuses
- WHEN the STAM koppelvlak receives it
- THEN the `dso_verzoek` is stored with `status=failed` and the endpoint
  answers HTTP 202 Accepted; a verzoek that was not stored at all is
  answered 503 per `dso-omgevingsloket` REQ-DSO-001
- @e2e exclude HTTP contract: the 202/503 answer goes to the DSO STAM koppelvlak, not to a page; covered by PHPUnit

### Requirement: REST surface to list and complete mapped Verzoeken (REQ-004)

Integriq MUST expose an authenticated (NC-session, `ActionAuthService`-
gated: `dso.list`, `dso.status`) REST surface: `GET /api/dso/verzoeken`
(optionally filtered by `?status=`), `GET /api/dso/verzoeken/{id}`
(single-record status read). Both MUST return HTTP 401 for an
unauthenticated caller.

#### Scenario: Listing verzoeken filters by status

- GIVEN two `dso_verzoek` records, one `status=mapped` and one
  `status=failed`
- WHEN an authenticated caller requests `GET /api/dso/verzoeken?status=mapped`
- THEN only the `mapped` record is returned
- @e2e exclude HTTP contract: the ?status= filter of GET /api/dso/verzoeken, which no page calls (the DSO applications page reads the register); covered by PHPUnit

#### Scenario: Unauthenticated access is rejected

- GIVEN no active NC user session
- WHEN `GET /api/dso/verzoeken` or `GET /api/dso/verzoeken/{id}` is called
- THEN the endpoint returns HTTP 401 with no data disclosed
- @e2e exclude HTTP contract: the 401 of GET /api/dso/verzoeken for a caller without a session, which no page can be; covered by PHPUnit

### Requirement: Outbound status/besluit post with per-message audit (REQ-006)

Integriq MUST expose `POST /api/dso/verzoeken/{id}/status`
(authenticated, `dso.status-post` action) which resolves the active
`type=dso` source and its configured provider, dispatches a `status` or
`besluit` message via
`DsoConnectorProviderInterface::send()`, and persist a `dso_message` audit
row for every attempt — on success (`status=sent`, `ref` populated) and on
provider failure (`status=failed`, `error` populated) alike, correlated to
its `dso_verzoek` via `verzoekUuid`. A request with no active `type=dso`
source configured MUST return HTTP 503 without attempting a dispatch.

#### Scenario: Outbound dispatch succeeds via the default log provider

- GIVEN an enabled `type=dso` source with no `provider` configured
- WHEN an authenticated caller posts a status update for a `dso_verzoek`
- THEN the response reports `status=sent` with a synthetic `MOCK-DSO-<n>`
  ref, and a `dso_message` record is persisted with `type=status`,
  `status=sent`, and the correlated `verzoekUuid`
- @e2e exclude HTTP contract: POST /api/dso/verzoeken/{id}/status has no button on any page (the DSO applications page is read-only); covered by PHPUnit

#### Scenario: No active DSO source fails closed with 503

- GIVEN no enabled `type=dso` source exists
- WHEN an authenticated caller posts an outbound status/besluit update
- THEN the endpoint returns HTTP 503 and no `dso_message` record is created
- @e2e exclude HTTP contract: the 503 of POST /api/dso/verzoeken/{id}/status, which no page calls; covered by PHPUnit

#### Scenario: A provider failure persists a failed dso_message and surfaces an error

- GIVEN an enabled `type=dso` source configured with `provider=rest`, and
  the REST provider raising `DsoProviderException`
- WHEN an authenticated caller posts an outbound besluit update
- THEN a `dso_message` record is persisted with `status=failed` and the
  `error` detail set BEFORE the exception is rethrown, and the endpoint
  returns HTTP 502
- @e2e exclude HTTP contract: the 502 and failed dso_message of POST /api/dso/verzoeken/{id}/status, which no page calls; covered by PHPUnit
