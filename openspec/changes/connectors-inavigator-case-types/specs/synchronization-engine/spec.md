# synchronization-engine Specification

**Status**: proposed
**Scope**: integriq
**OpenSpec changes**:
- connectors-inavigator-case-types

## Purpose

A gated synchronization shows what it would create, change and remove before
an approver accepts it, and an accept writes exactly what was shown. Row
`integriq:nl-zgw-resync`.

## ADDED Requirements

### Requirement: A gated run stores its change set on the approval request (REQ-INAV-003)

When a run pauses at the approval gate of REQ-015, the engine MUST store on
the `approval_request` a change set listing, per object, whether it would be
created, changed with the fields that differ before and after, or removed,
plus a count of unchanged objects and a fingerprint of the set. Removals
MUST include the duplicate targets REQ-010 would retire in that run. Removals
MUST only be listed when REQ-010 would allow a deletion in that run, so none
when its deletion-ratio guard would stop the run. A run with `forceDeletion`
MUST list the removals the override allows and store `forceDeletion` on the
request; the run an accept starts MUST then run with the override. The
override MUST only be honoured on the accept of the request that carries it
and the fingerprint of its preview, never by a scheduled run, and an
approval stored without it MUST NOT let a run delete past the guard. The change set MUST read the source
as the run does, in its order: an object the conditions reject is not
seen, whether it has an origin id or not; an object
whose extra data or mapping fails is seen and keeps its target; an object
without an origin id means no removals are listed. A run
MUST NOT write any target object while it builds the change set.

#### Scenario: a forced run shows what its accept removes
- GIVEN a gated synchronization whose source dropped more objects than the deletion-ratio guard allows
- WHEN a run with `forceDeletion` pauses at the gate
- THEN its approval request lists those removals and records `forceDeletion`
- AND the run that the accept starts removes them

#### Scenario: an object that fails to map keeps its target in the change set
- GIVEN a gated synchronization whose mapping fails for one source object that has a target
- WHEN the run pauses at the gate
- THEN the change set does not list that target as removed and it does not count towards the deletion-ratio guard
- AND the run that an accept starts keeps that target too

#### Scenario: an administrator sees what a case type re-import would change
- GIVEN a gated case type synchronization and a source where one case type gained a status type and one was withdrawn
- WHEN the run pauses for approval
- THEN the approval screen lists one changed case type with the added status type, one removed case type, and the number unchanged
- e2e: `tests/e2e/inavigator-case-types.spec.ts`

#### Scenario: a duplicate that the run deletes is listed
- GIVEN a gated run and a source object with two existing targets, of which the run keeps one
- WHEN the change set is built
- THEN it lists the other target as removed, and lists no target that the deletion pass would leave alone
- @e2e exclude an engine branch with no screen of its own; covered by PHPUnit on SynchronizationService

#### Scenario: a run the ratio guard would stop lists no removals
- GIVEN a gated run, with or without `forceDeletion`, and a source that no longer returns 5 of 10 objects
- WHEN the change set is built
- THEN it lists no removed objects, and no guarded deletion is logged or dispatched, because the run has not reached its deletion pass
- AND a run with `forceDeletion` that uses that approval asks again instead of removing objects the approver did not see
- @e2e exclude an engine branch with no screen of its own; covered by PHPUnit on SynchronizationService

#### Scenario: an incomplete fetch lists no removals
- GIVEN a gated run whose fetch was incomplete
- WHEN the change set is built
- THEN it lists no removed objects, because REQ-010 forbids deletion in that run
- @e2e exclude an engine branch with no screen of its own; covered by PHPUnit on SynchronizationService

### Requirement: Accepting writes the previewed change set or asks again (REQ-INAV-004)

When an approved request resumes the run, the engine MUST rebuild the
change set and compare its fingerprint with the stored one. When they match,
the engine MUST write. When they differ, it MUST write nothing, record the
request as superseded, and open a new request with the new change set.

#### Scenario: the source changed after the preview
- GIVEN an approval request whose source changed between preview and accept
- WHEN the approver accepts
- THEN no case type is written, the request shows superseded, and a new request shows the new changes
- e2e: `tests/e2e/inavigator-case-types.spec.ts`

#### Scenario: an unchanged source is written as previewed
- GIVEN an approval request whose source did not change
- WHEN the approver accepts
- THEN exactly the previewed creates, changes and removals are written
- @e2e exclude write counts are checked on the run log; covered by PHPUnit
