# Source webhooks (delta)

## ADDED Requirements

### Requirement: A webhook flow reads the delivery at the item's root

A shipped webhook flow MUST read the delivery's JSON at the root of the run's item and request data (such as a header) at `context.request`. It MUST end the run without a failed step for an event it does not handle, and MUST NOT send a provider request whose required identifier is empty.

#### Scenario: A Jira comment becomes one synced note
- GIVEN the Jira webhook delivers `comment_created` for an issue
- WHEN `jira-webhook` runs
- THEN it reads the issue back and `jira-issue-upsert` files the comment as one note whose externalId is the Jira comment id
- AND a repeated delivery adds no second note

#### Scenario: An unhandled Jira event ends cleanly
- GIVEN a `worklog_updated` or `issuelink_created` delivery
- WHEN `jira-webhook` runs
- THEN the run completes with no step after the route and no request to Jira
- @e2e exclude covered by `tests/Unit/Configuration/WebhookFlowPayloadTest.php::testJiraEventsAreRoutedOnTheDelivery` (phpunit); a worklog or link delivery routes to no step

#### Scenario: GitHub's event header routes the delivery
- GIVEN an `issue_comment` delivery with header `X-GitHub-Event: issue_comment`
- WHEN `github-webhook` runs
- THEN the comment is mapped to a note keyed by the comment id
- @e2e exclude covered by `tests/Unit/Configuration/WebhookFlowPayloadTest.php::testGitHubEventsAreRoutedOnTheHeader`; `tests/Unit/Configuration/WebhookFlowPayloadTest.php::testAGitHubCommentMapsToOneNote` (phpunit); the header routes the delivery and the comment maps to a note keyed by its id
