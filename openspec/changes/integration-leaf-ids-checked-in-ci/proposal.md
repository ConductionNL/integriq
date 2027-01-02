# Every leaf id in the register is checked against the ids OpenRegister knows

## Why

OpenRegister drops an unknown `linkedTypes` id at import and only warns, so a typo in Integriq's register ships as a leaf that is missing. `LeafDeclarationTest` pins the exact lists of `source` and `synchronization`, but a leaf added to another schema fails only as a list of schema names, and nothing names the unknown id.

## What changes

- `LeafDeclarationTest` reads every `linkedTypes` of the merged register and fails with `schema: id` for each id outside the ids OpenRegister accepts (the eight ids its own `SchemaLinkedTypesTest` pins).
- A second test feeds the check a made-up id and proves the report names the schema and the id.
- The scenario "an invalid leaf id cannot ship" links both tests. No code outside the test changes.

Tracking issue: ConductionNL/integriq#6088.
