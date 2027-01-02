# Delta: synchronization-runs-list

## ADDED Requirements

### Requirement: The Sync runs list shows each run's synchronization by name

The Synchronization runs list (`/synchronization-runs`) MUST show the name of the synchronization a run belongs to in its Synchronization column, resolved from the run's `synchronizationId`, and MUST NOT show the raw uuid.

#### Scenario: A run row names its synchronization
@e2e exclude covered by tests/vitest/synchronizationRunsSynchronizationName.spec.js (vitest), which pins the column to the fkResolve lookup of the synchronization schema's name; the lookup itself is the shared cell widget's behaviour
- **GIVEN** a synchronization run of a synchronization named "Ubuntu cycles"
- **WHEN** I open `/synchronization-runs`
- **THEN** the Synchronization column shows "Ubuntu cycles", not its uuid
