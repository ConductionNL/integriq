## ADDED Requirements

### Requirement: An administrator probes one app's connections at once (REQ-CONN-008)

`POST /api/connections/probe` SHALL take an `app` and, for an administrator only, probe that app's connections that have a linked, switched-on source straight away, at most 25, writing `lastProbe` and resolving the status as the hourly health job does. It SHALL then re-resolve all of that app's rows without writing `refreshedAt`. It SHALL answer `{app, probed}` with the number of rows probed, refuse a request without an app with 400, and refuse a non-administrator before anything is probed.

#### Scenario: Check all probes the app's linked connections
@e2e exclude Needs a reachable outside source per connection; tests/Unit/Service/ConnectionProbeServiceTest.php asserts probeApp() probes only that app's linked, switched-on rows, and tests/Unit/Controller/ConnectionsControllerTest.php asserts the route's answer and its refusals.

- **GIVEN** stackiq has two linked connections and one without a source, and dossiq has one linked connection
- **WHEN** an administrator posts `app=stackiq` to `/api/connections/probe`
- **THEN** the two linked stackiq connections SHALL be probed and saved with a new `lastProbe`
- **AND** the dossiq connection and the stackiq connection without a source SHALL NOT be probed
- **AND** the answer SHALL be `{"app": "stackiq", "probed": 2}`

#### Scenario: Only an administrator checks
@e2e exclude An attribute rule; tests/Unit/Controller/ConnectionsControllerTest.php asserts the action carries AuthorizedAdminSetting for IntegriqAdmin.

- **GIVEN** a signed-in user who is not an administrator
- **WHEN** they post to `/api/connections/probe`
- **THEN** Nextcloud SHALL refuse the request before the controller runs
