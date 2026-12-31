# The integration-leaves spec says what happens to an invalid leaf id today

## Why

REQ-OCL-001 says an unknown `linkedTypes` id fails the register import loudly. Since OpenRegister's per-key configuration isolation (#419), it does not: `Schema::setConfiguration()` keeps the known ids, drops the unknown one and records the key for an import warning. A typo in Integriq's register would therefore ship as a missing leaf, and the scenario "an invalid leaf id cannot ship" could not be proven as written (found while working ConductionNL/integriq#5159).

## What changes

- REQ-OCL-001 no longer claims the import fails. It says Integriq's own unit suite is what stops an invalid id: `LeafDeclarationTest` pins the exact leaf lists of `source` and `synchronization` and that no other schema carries one, so any other id fails it.
- The scenario describes that guard and links the tests, plus the OpenRegister test for the drop-and-warn behaviour.

No code changes; the guard already exists. Tracking issue: ConductionNL/integriq#6073.
