# register-schema-run-pushes-ready-objects

## Why

A synchronization whose source is a register/schema (sourceType `register/schema`) pushes
an OpenRegister object out when the object is saved. Its Run button does nothing:
`synchronize()` without an object falls through to the extern-to-intern run, and
`getAllObjectsFromSource()` returns nothing for `register/schema` (`// @todo: implement`).
So an object written before the synchronization was linked, or saved while the target was
down, waits until someone saves it again (live-5 NOTE, 6 Dec 2026: a filinq delivery
written before its synchronization existed never went out).

## What changes

- Run on a `register/schema` synchronization reads every object of that register and
  schema from OpenRegister, in pages, and sends each one through the same intern-to-extern
  path a save uses (`synchronizeInternToExtern`), under ONE run log. The run log counts
  them under `objects`: `found`, `updated` (pushed), `skipped` (conditions do not hold) and
  `invalid` (failed). A call with data or a mutation type (a delete) keeps its old path.
- A full run never withdraws. `targetConfig.deleteWhenConditionsFail` stays an on-save
  behaviour: on Run, an object whose conditions do not hold is skipped, not deleted at the
  target. A button that replays a whole register must not remove delivered records whose
  state simply moved on (`written_back`, `writeback_failed`).
- The test endpoint (`isTest`) runs the same loop as a dry run, as it does for other
  sources.
- `getAllObjectsFromSource()` keeps returning nothing for `register/schema`, with a comment
  pointing at the intern-to-extern run; it is the extern-to-intern fetch and a register is
  not an external source.

## Out of scope

- Synchronizations moving onto flows (flow-native-synchronization): a flow-backed
  synchronization keeps its own run path.
- Re-sending an object whose contract says it was already pushed and has not changed: the
  existing hash check in the intern-to-extern path decides that, as on save.
