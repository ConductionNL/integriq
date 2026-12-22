# integration-configuration-packages (delta)

## ADDED Requirements

### Requirement: A bookkeeping package reads, never writes (REQ-EBS-001)

The `eboekhouden-shillinq` configuration package MUST ship its source with `readOnly: true`
and with only its session login and logout in `readOnlyAllow`. Its flows MUST hand ledgers,
relations, mutations and period balances to shillinq as import batches keyed on
`sourceRef`, so a re-run writes nothing new. Mutations whose sign rule is unverified MUST be
marked for review, never guessed.

#### Scenario: The shipped source is read-only
- GIVEN the package is imported
- WHEN its source `eboekhouden-api` is read
- THEN `readOnly` is true and `readOnlyAllow` holds only `POST /v1/session` and `DELETE /v1/session`

#### Scenario: A re-run writes nothing new
- GIVEN a completed backfill
- WHEN the nightly flow runs and the source has no new mutation
- THEN no shillinq object is created or changed
