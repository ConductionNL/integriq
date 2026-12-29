# Find a core object by the outside key its contract holds

## Why

Jira cases keep no Jira ids (integriq#5306): the issue key lives on the case's `jira-issues`
contract as `originKey`. Once the case's `identifier` stops carrying the key, a handler who
types CON-1845 into dossiq's case search finds nothing, because the case no longer holds it.
The search needs a way to turn a key into the cases it belongs to without the case storing it.

## What changes

- `ContractLinks::objectsForKey($key)` lists the uuids of the core objects that the contracts
  holding the key as `originKey` link (either end of a contract, when it reads as a uuid).
- `GET /api/contracts/by-key/{key}` answers with those uuids, kept to the objects the caller
  may read under OpenRegister's rights.

dossiq's case list reads it through a search handler (dossiq `case-contract-link`).

Story: ConductionNL/integriq#5301.
