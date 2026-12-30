---
status: ready
---

# OpenBesluitvorming votes import

## Purpose

Integriq SHALL import the individual votes OpenBesluitvorming publishes for a
motion into decidesk, each linked to its member, party and Decision, with the
date it was cast.

**Cross-references**: `decidesk-ris-import-go-investigation`, `configurations/decidesk-ris-import/`.

---

## ADDED Requirements

### Requirement: A motion's published votes SHALL be imported by a flow with the motion in scope

The bundle SHALL ship a flow that reads one imported motion's published votes
and writes them into decidesk as Votes in one roll-call VotingRound that links
the motion's Decision. Each Vote SHALL carry `value` for or against, `castAt`
from the motion's date, and its member and party.

#### Scenario: A published vote becomes a complete Vote

- **GIVEN** a motion with a published `votes` array, imported as a decidesk Decision
- **WHEN** the vote import runs for that motion
- **THEN** each vote becomes a Vote with `value` for or against, `castAt` from the motion's date, a link to that Decision, and its member (`voter_name`) and party (`group_name`)
- @e2e exclude covered by `tests/Unit/Configuration/DecideskRisImportBundleTest.php::testAPublishedVoteBecomesACompleteVote` (phpunit); configuration only, the flow runs against a live OpenBesluitvorming feed per council

### Requirement: Each Vote SHALL be keyed on its motion and its voter

The flow SHALL key each VotingRound on its motion and each Vote on its
VotingRound and Participant.

#### Scenario: The same member's votes on two motions stay two Votes

- **GIVEN** one member who voted on two motions
- **WHEN** both motions' votes are imported
- **THEN** there are two Votes, each keyed on motion and voter, not one updated twice
- @e2e exclude covered by `tests/Unit/Configuration/DecideskRisImportBundleTest.php::testTheSameMembersVotesOnTwoMotionsStayTwoVotes` (phpunit); configuration only
