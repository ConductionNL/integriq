## ADDED Requirements

### Requirement: A mapped author's commits and pull requests become events
Integriq SHALL record one code-activity event per commit and per pull request action
(`commit`, `pr-opened`, `pr-updated`, `pr-reviewed`, `pr-merged`) of a repository it syncs,
for the Nextcloud user the actor maps to in `userMap`, with the time, the repository, the
title and the URL. An actor with no mapping SHALL yield no event for anyone.

#### Scenario: a commit becomes an event for its author
@e2e exclude webhook mapping without a UI; covered by CodeActivityEventMapperTest::testACommitBecomesAnEventForItsAuthor
- **GIVEN** a repository that integriq syncs and a GitHub login mapped to Nextcloud user `alice` in `userMap`
- **WHEN** alice pushes a commit to that repository
- **THEN** integriq records one code-activity event for alice with the commit time, the repository, the short message, the commit URL and the kind `commit`

#### Scenario: pull request activity becomes events
@e2e exclude webhook mapping without a UI; covered by CodeActivityEventMapperTest::testPullRequestActionsMapToTheirKinds and testASubmittedReviewIsRecordedForTheReviewer
- **GIVEN** the same setup
- **WHEN** alice opens, updates, reviews or merges a pull request
- **THEN** integriq records an event per action with its time, the PR title and URL and its kind

#### Scenario: an unmapped author is not recorded
@e2e exclude webhook mapping without a UI; covered by CodeActivityEventMapperTest::testUnmappedAuthorsAndRepeatedCommitsYieldNothing
- **GIVEN** a commit by a GitHub login with no entry in `userMap`
- **WHEN** it arrives
- **THEN** no event is recorded for anyone

### Requirement: Code activity is linked to the case of the issue it names
An event SHALL carry the uuid of the case of an issue its commit message or pull request
names (`#42`, `owner/name#42`, `Closes #42`), found through the issue's external key
`github:owner/name#42`, and SHALL carry no case when it names no synced issue.

#### Scenario: the event is linked to the case through the issue
@e2e exclude needs a synced issue and a GitHub delivery; covered by IssueReferenceParserTest and the case-lookup test of this change
- **GIVEN** issue `owner/name#42` is synced to a dossiq case of case type `conduction-issue`
- **WHEN** a commit message or PR names that issue
- **THEN** the event carries the uuid of that case, found through the issue's external key `github:owner/name#42`

#### Scenario: no issue, no case
@e2e exclude covered by IssueReferenceParserTest::testHashesThatAreNotReferencesAreIgnored and the store test of this change
- **GIVEN** a commit that names no synced issue
- **WHEN** it is recorded
- **THEN** the event has no case and is grouped by repository in the timeline

### Requirement: Code activity is readable only by its own user
A code-activity event SHALL be readable only by the Nextcloud user it belongs to, through
integriq's API and OpenRegister's API alike, and SHALL be removed 90 days after it happened.

#### Scenario: only the person themself sees their events
@e2e tests/e2e/code-activity.spec.ts (to be written with the store)
- **GIVEN** events for alice
- **WHEN** any other user, a manager or an administrator included, asks for them through integriq's or OpenRegister's API
- **THEN** they get nothing
- **AND** Humaniq's day timeline reads them only for alice, as the caller
