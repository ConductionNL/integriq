# connection-run-monitoring Specification

## Purpose
An administrator sees per source, per day which pulls ran and what they
delivered, restarts a failed pull with one click, and is warned when a source
or synchronization passes a threshold of failures. Matrix rows
`opencatalogi:int-connector-monitor` (integriq's half) and
`integriq:obs-threshold-counts`.

## Requirements

### Requirement: Every run records its source and what started it (REQ-CRUN-001)

A synchronization run record MUST carry the `sourceId` of the synchronization's
source at the moment the run started, and `triggeredBy` of `cron`, `manual` or
`rerun`. Only Run again may ask for `rerun`; a caller cannot claim `cron`.

#### Scenario: a scheduled pull records its source
- GIVEN a synchronization reading source `KVK`
- WHEN the scheduler starts it
- THEN the run record holds the `KVK` source id and `triggeredBy` `cron`
- @e2e exclude covered by `tests/Unit/Service/SynchronizationRunProgressServiceTest.php::testAScheduledPullRecordsItsSourceAndCron` (phpunit); a background run with no browser surface

### Requirement: A source shows its pulls per day (REQ-CRUN-002)

`GET /api/sources/{id}/run-summary` MUST return one row per day in the
requested window of at most 31 days, with runs, succeeded, failed, found,
created, updated and invalid, and MUST require the action `source.logs`. The
source detail page MUST show this table and a list of the source's runs.

#### Scenario: an administrator reads last week's pulls
@e2e tests/e2e/connection-run-summary.spec.ts
- GIVEN a source with fourteen runs over the last seven days, two of them failed
- WHEN an administrator opens the source detail page
- THEN the "Pulls per day" table shows seven rows whose run counts add up to fourteen and whose failed counts add up to two
- e2e: tests/e2e/connection-run-summary.spec.ts

#### Scenario: a window longer than 31 days is refused
- GIVEN an administrator's browser requesting a summary from January to June
- WHEN the route is called
- THEN the answer is 400 naming the 31-day limit
- @e2e exclude covered by `tests/Unit/Controller/RunSummaryControllerTest.php::testJanuaryToJuneIsRefusedNamingTheLimit` and `tests/Unit/Service/RunSummaryServiceTest.php::testAWindowLongerThanThirtyOneDaysIsRefused` (phpunit); 400 whose error names 31

### Requirement: A failed pull restarts with one click (REQ-CRUN-003)

A failed run MUST offer "Run again", which MUST start the same synchronization
without a dialog, record `triggeredBy` `rerun`, and show a notice linking to the
new run. It MUST require the action `synchronization.run`.

#### Scenario: a failed Monday pull is restarted
@e2e tests/e2e/connection-run-summary.spec.ts
- GIVEN a failed run on the source detail page
- WHEN the administrator chooses "Run again"
- THEN a new run starts for the same synchronization, recorded with `triggeredBy` `rerun`, and the notice opens the runs page on it
- e2e: tests/e2e/connection-run-summary.spec.ts

### Requirement: Thresholds per source and synchronization open an alert (REQ-CRUN-004)

A source and a synchronization MUST accept `alertThresholds` for failed calls,
failed runs and invalid objects, each a count over a window in minutes. Every
five minutes integriq MUST count against each threshold and MUST open one
`connection_alert` when a count passes it, and MUST clear that alert when the
count falls back. While an alert is open for a rule and subject, integriq MUST
NOT open a second one.

#### Scenario: a source fails more than ten times in an hour
- GIVEN a source with a failed-calls threshold of 10 in 60 minutes
- WHEN eleven calls to it fail within the hour
- THEN one open `connection_alert` exists for that source and rule with count 11
- @e2e exclude covered by `tests/Unit/Service/ConnectionAlertServiceTest.php::testElevenFailedCallsOpenOneAlert` (phpunit); the threshold job counts the failed calls through this service; the job itself is only its five-minute schedule

#### Scenario: an alert does not repeat while open
- GIVEN an open alert for that source and rule
- WHEN the job runs again and the count is still above the threshold
- THEN no second alert is opened
- @e2e exclude covered by `tests/Unit/Service/ConnectionAlertServiceTest.php::testAnOpenAlertDoesNotRepeat` (phpunit); the threshold job counts the failed calls through this service; the job itself is only its five-minute schedule

### Requirement: An opened alert notifies the group an administrator named (REQ-CRUN-005)

The `connection_alert` schema MUST declare an `x-openregister-notifications`
rule with a `created` trigger whose recipients are the members of the group
named in the app setting `connection_alert_group`, naming the subject, the
rule, the count and the threshold. Until an administrator names another
group, the members of the `admin` group MUST be told, and clearing the setting
MUST put `admin` back (Ruben's decision of 29 Sep 2026: default `admin`,
changeable in settings). Setting the group MUST be admin only and MUST refuse a
group that does not exist. Integriq MUST NOT call the notification manager directly for this.
The alerts page MUST list alerts with their state.

#### Scenario: the named group is told
@e2e tests/e2e/connection-run-summary.spec.ts
- GIVEN an administrator named the group `koppelbeheer` for connection alerts
- WHEN an alert opens for source `KVK`
- THEN the members of `koppelbeheer` receive a Nextcloud notification naming `KVK`, the rule and the count, and the alerts page lists the alert as open
- e2e: tests/e2e/connection-run-summary.spec.ts

#### Scenario: no group is named
- GIVEN a fresh install where no group is named for connection alerts
- WHEN an alert opens
- THEN the members of the `admin` group are notified and the alerts page lists the alert as open
- @e2e exclude covered by `tests/Unit/Notification/ConnectionAlertRecipientResolverTest.php::testWithNoSettingTheAdminGroupIsTold` (phpunit); with connection_alert_group unset the threshold-passed rule's resolver hands OpenRegister the admin group's members (the alert itself opens as ConnectionAlertServiceTest::testElevenFailedCallsOpenOneAlert shows, the alerts page is the named-group Playwright test's surface)

### Requirement: A source shows how it performed in the last 24 hours (REQ-CRUN-006)

The source page and the connection monitor SHALL show, for the last 24 hours and from integriq's own call log: the number of calls, the number of errors grouped by kind (time-out, client error, server error, TLS), the average and the slowest response time, and the moment the figures were made.

#### Scenario: The BRP source shows its calls and errors

@e2e tests/e2e/connection-monitor.spec.ts
- **GIVEN** the `brp-haalcentraal` source made 1,284 calls in the last 24 hours, 3 of them timed out
- **WHEN** an administrator opens its connection monitor
- **THEN** the page SHALL show 1,284 calls, 3 errors marked as time-outs and the average response time

### Requirement: A source shows when its certificate expires (REQ-CRUN-007)

When a source's mTLS certificate is a keepiq reference, the source page and the connection monitor SHALL show the certificate's expiry date and the days left, as answered by keepiq, with a link to that secret in keepiq to renew it. integriq SHALL NOT show certificate material. When keepiq does not answer, the page SHALL say the expiry is unknown and why.

#### Scenario: A certificate that expires soon links to keepiq

- **GIVEN** the BRP source's certificate is a keepiq secret expiring in 54 days
- **WHEN** an administrator opens the connection monitor
- **THEN** the page SHALL show the expiry date, 54 days left and a warning
- **AND** a link SHALL open that secret in keepiq
- @e2e exclude covered by `tests/Unit/Service/ConnectionCertificateReaderTest.php::testAKeepiqSecretExpiringSoonWarnsAndLinksToKeepiq` (phpunit: the certificate block of a keepiq secret expiring in 54 days carries the expiry date, 54 days left, the `expiring` status with its warning notice and the renew link, and no certificate material); the monitor page draws that block with the library's widgets

#### Scenario: Without an answer from keepiq the expiry is unknown


- **GIVEN** keepiq is not installed
- **WHEN** an administrator opens the connection monitor
- **THEN** the certificate block SHALL say the expiry is unknown because keepiq did not answer
- @e2e exclude covered by `tests/Unit/Service/ConnectionCertificateReaderTest.php::testAnUnparseableKeepiqExpiryIsUnknown` (phpunit); backend behaviour with no browser surface

### Requirement: An expiring certificate opens an alert (REQ-CRUN-008)

The hourly connection health job SHALL open one alert per source and threshold when a referenced certificate comes within 30, 14 or 7 days of expiry (configurable per source), and SHALL notify the group named for the source. It SHALL NOT open the same alert twice.

#### Scenario: Thirty days before expiry the named group is told once

@e2e exclude a background job; covered by PHPUnit on the connection health job.

- **GIVEN** a source whose certificate expires in 29 days and a notify group
- **WHEN** the health job runs twice
- **THEN** the group SHALL receive one notification for the 30-day threshold
