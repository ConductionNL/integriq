# source-management (delta)

## ADDED Requirements

### Requirement: A mock-mode source SHALL answer a synchronization's fetch from its configuration

When a synchronization fetches from a source whose `configuration.mock` is true
(a boolean or its string form), integriq MUST answer the fetch with the source's
`configuration.mockResponse` as a single page with HTTP status 200, and MUST NOT
send a request to the source's `location`. `mockResponse` MAY be an object, a list
or a JSON string; it is read as the body of that one page, so the
synchronization's results position, mapping, contracts and disappearance policy
apply to it exactly as to a live answer. No further page is requested. The answer
MUST NOT be recorded as a call in the call log, because no call was made. An
empty canned list MUST be read as an empty page, not as a failed fetch. A source
whose `configuration.mock` is absent or false MUST be fetched as before.

#### Scenario: a synchronization over a mock source reads the canned records

- **GIVEN** a source with `configuration.mock: true` and a `mockResponse` of
  `{ "results": [ { "id": "a" }, { "id": "b" } ] }`
- **AND** a synchronization over it with `resultsPosition: results`
- **WHEN** the synchronization runs
- **THEN** it reads the two records from one page
- **AND** no request is sent to the source's location
- @e2e exclude covered by PHPUnit (`SynchronizationMockSourceFetchTest::testAMockSourceAnswersFromItsConfigurationWithoutACall`); the e2e below drives the same fetch end to end

#### Scenario: a mock source that stopped carrying a record

- **GIVEN** a synchronization over a mock source has written a record
- **WHEN** the source's `mockResponse` loses that record and the synchronization runs again
- **THEN** the fetch is complete and empty, not failed
- **AND** the synchronization's disappearance policy applies to the record
- @e2e source-owned-records::an-employee-who-left-the-directory-is-ended-not-erased

#### Scenario: a live source is still called

- **GIVEN** a source whose `configuration.mock` is absent or false
- **WHEN** a synchronization over it runs
- **THEN** the source's location is called as before
- @e2e exclude covered by PHPUnit (`SynchronizationMockSourceFetchTest::testALiveSourceStillCallsOut`); an e2e instance has no live upstream to call
