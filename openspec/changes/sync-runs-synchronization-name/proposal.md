# Sync runs list names each run's synchronization

## Why

The Synchronization runs list shows the synchronization column as a uuid, which tells an administrator nothing.
PR #5961 for #5956 left it that way because the manifest list had no lookup column.

## What changes

The `synchronizationId` column of the `SynchronizationRuns` page in `src/manifest.json` uses the `fkResolve` cell
widget, which looks the id up in the `synchronization` schema and shows its `name`. No PHP, no new component.

## Spec

`specs/synchronization-runs-list/spec.md` adds one requirement with the scenario from integriq#5996.
