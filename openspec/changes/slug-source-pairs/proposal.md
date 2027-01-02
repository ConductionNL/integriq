# Proposal: slug-source-pairs

## Why
`SynchronizationService` looks up the synchronizations of an object write by the string `register/schema` built from the object's stored ids. Synchronizations in the shipped configuration name the pair by slug (`integriq/eol_cycle`, `spectr/tender`), so they never ran on an object write, and a `triggerFromRelatedObjects` key named by slug never matched. Story ConductionNL/integriq#5863.

## What changes
- The event path asks for the pair in both forms: the ids the object carries, then the slug pair read once per request from OpenRegister's register and schema mappers. A direct synchronization matches either form, and a related-object trigger key matches either form.
- When the mappers cannot name the pair, only the id form is used, as before.

## Out of scope
The cached `SyncedPairIndex` of integriq#5773 is not on main yet; it takes the same two forms when it lands.
