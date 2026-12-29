# Read a core object's outside link from its contract

## Why

Apps that show synced data (dossiq first) want to show which outside record a case
came from, without storing the link themselves. `MappingRuntime::getOriginIdByTargetId()`
already reads one contract by target, but only inside a mapping. This change makes
that read a service and an endpoint, so the apps and the package code share one read.

## What changes

- A `ContractLinks` service: `forTarget($uuid)` lists, per contract that targets the
  object, the synchronization's name, its source, `originId`, `originKey` and `originUrl`.
- `GET /api/contracts/links/{uuid}` answers with the same entries, after a read check on
  the object under OpenRegister's rights. An object the caller cannot read is a 404.

`originKey` and `originUrl` come from integriq#5296; until that merges they are null.

Story: ConductionNL/integriq#5297.
