## ADDED Requirements

### Requirement: Synchronizations page by body token and by Link header (REQ-SRC-PAGE)

`sourceConfig.paginationMode` MUST accept `bodyToken` (`pageTokenPath`, `pageTokenParam`, `lastPagePath`) and `linkHeader` (follow `rel="next"` only under the source location), next to the existing page, offset and next-link modes. `nextPath` MUST name where an answer carries its next URL. A next link MUST be joined relative to the source location, so a link that repeats the location's path is not prefixed twice. A page cap MUST mark the read incomplete, and an incomplete read MUST NOT advance the cursor. Each source page read MUST appear in the source-paginate step report.

#### Scenario: Paging stops on isLast
@e2e exclude covered by PHPUnit with synthetic pages
- **GIVEN** three pages, the last with `isLast: true`
- **WHEN** the synchronization reads
- **THEN** it makes three calls, each after the first carrying the previous page's token, and the read is complete

#### Scenario: A Link header leaves the source
@e2e exclude covered by PHPUnit with synthetic pages
- **GIVEN** a page whose `Link` header points `rel="next"` at another host
- **WHEN** the synchronization reads
- **THEN** it does not follow the link and the read is incomplete

#### Scenario: A next link repeats the version path
@e2e exclude covered by PHPUnit
- **GIVEN** a source at `https://api.example.org/4` and a next link `/4/worklogs?offset=50`
- **WHEN** the next page is requested
- **THEN** the call goes to `https://api.example.org/4/worklogs?offset=50`

### Requirement: The incremental cursor overlaps and backfills (REQ-SRC-CURSOR)

`sourceConfig.cursorOverlap` (ISO 8601 duration) MUST be subtracted from a stored date cursor before rendering; `sourceConfig.backfillFrom` MUST be the cursor of the first run. Templates MUST get the cursor as `cursor` (a string) and `cursorDate` (a date), so they format it. An overlap that is not a duration MUST stop the run.

#### Scenario: The first run backfills
@e2e exclude covered by PHPUnit
- **GIVEN** no stored cursor and `backfillFrom: 2026-08-24T00:00:00Z`
- **WHEN** the query renders
- **THEN** it starts at 2026-08-24

#### Scenario: The overlap reads a little back
@e2e exclude covered by PHPUnit
- **GIVEN** a stored cursor `2026-12-21T10:00:00+00:00` and `cursorOverlap: PT5M`
- **WHEN** the query renders `{{ cursorDate|date('Y/m/d H:i', 'Europe/Amsterdam') }}`
- **THEN** it reads `2026/12/21 10:55`

### Requirement: The connection test uses the source's probe (REQ-SRC-PROBE)

Without an endpoint, the connection test MUST call `configuration.probeEndpoint` and apply `configuration.probeExpect`. A source MAY declare `configuration.probeSteps` (each with endpoint, optional method and optional `bodyHas`); the test MUST then pass only when every step passes, and a failure MUST name the step. A step whose endpoint uses a `{{ source.<path> }}` setting that is empty MUST NOT be called; the test MUST fail and name the setting.

#### Scenario: The second probe step fails
@e2e exclude covered by PHPUnit for SourceTestService
- **GIVEN** two probe steps, the second expecting `total_count`
- **WHEN** the second answer lacks it
- **THEN** the test is refused with an error naming step 2

#### Scenario: A probe step uses an empty source setting
@e2e exclude covered by PHPUnit for SourceTestService
- **GIVEN** a probe step `/orgs/{{ source.configuration.webhook.variables.organisation }}` and no organisation set on the source
- **WHEN** the connection test reaches that step
- **THEN** the step is not called, and the test fails with an error naming step 2 and the empty setting instead of the API's 404

### Requirement: A source pauses on a rate-limit header (REQ-SRC-BUDGET)

`pace.remainingHeader`, `pace.resetHeader` and `pace.minRemaining` MUST read the source's budget from its response headers and pause calls until the reset once the remaining budget falls below the minimum. A `Retry-After` header MUST count as a spent budget until then.

#### Scenario: The budget runs low
@e2e exclude covered by PHPUnit on SourcePacer
- **GIVEN** a response with remaining 400 and minRemaining 500
- **WHEN** the next call is due
- **THEN** it waits until the reset time, or a background run beyond its longest wait stops and resumes later
