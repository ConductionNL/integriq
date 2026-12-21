## MODIFIED Requirements

### Requirement: The connection test uses the source's probe (REQ-SRC-PROBE)

`integriq:source:test` and the Test connection button MUST call `configuration.probeEndpoint` and apply `configuration.probeExpect` when no endpoint is given. A source MAY declare `configuration.probeSteps` (a list of probes, each with endpoint and expectation); the test MUST pass only when every step passes.

#### Scenario: Tempo answers its probe
@e2e exclude CLI; covered by PHPUnit for SourceTest
- **GIVEN** `tempo-cloud` with `probeEndpoint: /work-attributes`
- **WHEN** `occ integriq:source:test tempo-cloud` runs without `--endpoint`
- **THEN** it calls `/work-attributes` and reports success on 200

## ADDED Requirements

### Requirement: Synchronizations page by body token and by Link header (REQ-SRC-PAGE)

`sourceConfig.paginationMode` MUST accept `bodyToken` (`pageTokenPath`, `pageTokenParam`, `lastPagePath`) and `linkHeader` (follow `rel="next"` only on the source's own origin), next to the existing page, offset and next-link modes. A page cap MUST mark the read incomplete, and an incomplete read MUST NOT advance the cursor.

#### Scenario: Paging stops on isLast
@e2e exclude covered by PHPUnit with synthetic pages
- **GIVEN** three pages, the last with `isLast: true`
- **WHEN** the synchronization reads
- **THEN** it makes three calls and the read is complete

### Requirement: The incremental cursor overlaps and backfills (REQ-SRC-CURSOR)

`sourceConfig.cursorOverlap` (ISO 8601 duration) MUST be subtracted from the stored cursor before rendering; `sourceConfig.backfillFrom` MUST be the cursor of the first run. The cursor MUST be a date value in Twig, so templates format it.

#### Scenario: The first run backfills
@e2e exclude covered by PHPUnit
- **GIVEN** no stored cursor and `backfillFrom: 2026-08-24T00:00:00Z`
- **WHEN** the query renders
- **THEN** it starts at 2026-08-24

### Requirement: A source authenticates by signed JWT exchange (REQ-SRC-JWT)

`configuration.authentication.type: signedJwtExchange` MUST sign the configured claims with the key field of the broker credential (RS256), exchange the assertion at `tokenEndpoint`, read the token and expiry from the configured paths, and cache the token until expiry minus `marginSeconds`.

#### Scenario: A token is reused until it nearly expires
@e2e exclude covered by PHPUnit with a generated key pair
- **GIVEN** a token that expires in 10 minutes and a margin of 120 s
- **WHEN** two calls run a minute apart
- **THEN** one exchange happens

### Requirement: A source pauses on a rate-limit header (REQ-SRC-BUDGET)

`pace.remainingHeader`, `pace.resetHeader` and `pace.minRemaining` MUST pause calls until the reset time once the remaining budget falls below the minimum.

#### Scenario: The budget runs low
@e2e exclude covered by PHPUnit on SourcePacer
- **GIVEN** a response with remaining 400 and minRemaining 500
- **WHEN** the next call is due
- **THEN** it waits until the reset time or ends the step with `paused`

### Requirement: The Jira source template links its token (REQ-SRC-JIRA-TPL)

The shipped `jira-cloud` template MUST carry `configuration.authentication.password = {credentialRef: {credentialName: "jira-cloud-api-token"}}`, and the Edit source form MUST show the username field for basic authentication.

#### Scenario: The guide's steps give an authenticated source
@e2e covered by the source edit Playwright test
- **GIVEN** a fresh install
- **WHEN** an admin sets location and username and stores the token credential
- **THEN** the probe `/rest/api/3/myself` passes
