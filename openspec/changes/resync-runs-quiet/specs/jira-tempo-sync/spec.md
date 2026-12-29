# Delta: jira-tempo-sync

## ADDED Requirements

### Requirement: A resync or backfill notifies nobody; the regular sync does
The reconcile and backfill flows SHALL declare `suppressEvents: true` on their trigger. The scheduled polls, the webhooks and the upsert sub-flows SHALL NOT declare it. The package READMEs SHALL tell the operator to start a resync through a poll with `context.suppressEvents: true`.

#### Scenario: The reconciles are quiet
- GIVEN `jira-reconcile`, `tempo-reconcile` and `jira-attachments-backfill`
- WHEN they run
- THEN their trigger declares `suppressEvents: true`
- @e2e exclude {flow declaration; PHPUnit ResyncFlowsSuppressEventsTest::testAResyncFlowDeclaresItsWritesQuiet}

#### Scenario: The regular sync notifies
- GIVEN the scheduled polls, the webhooks and the upsert sub-flows
- WHEN they run on their schedule or a delivery
- THEN they do not declare `suppressEvents`, so a newly assigned case notifies its handler
- @e2e exclude {flow declaration; PHPUnit ResyncFlowsSuppressEventsTest::testTheRegularSyncKeepsNotifying}

#### Scenario: A resync through the poll is quiet
- GIVEN the coordinator follows the README resync step
- WHEN it starts `jira-issues-poll` with `{"context": {"suppressEvents": true}}`
- THEN that run and the `jira-issue-upsert` runs it starts write quietly
- @e2e exclude {documentation; PHPUnit ResyncFlowsSuppressEventsTest::testTheReadmesSayHowToRunAResyncQuietly}
