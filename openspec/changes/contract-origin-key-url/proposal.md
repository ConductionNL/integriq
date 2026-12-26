# contract-origin-key-url

## Why

Core objects in Conduction's apps must not keep ids, keys or URLs from an outside system
(integriq#5295). Today a contract keeps only `originId`, the outside system's internal id (for
Jira a number such as `10001`), and `targetId`. The key people read (`CX-123`) and the record's
address live on the dossiq case as `externeSleutel` and `issueUrl`. Before the packages can stop
writing those, the contract needs a place for them.

## What changes

- `synchronization_contract` gets two optional properties, `originKey` and `originUrl`.
- The `openconnector.contract-commit` step takes two optional dot-paths, `originKeyPosition` and
  `originUrlPosition`, and stores what they read on the contract.
- The `openconnector.contract` match step hands the stored `originKey` and `originUrl` on in its
  decision, so a commit that does not read them again keeps them. A path that reads nothing
  keeps the stored value as well.
- A step without the new options writes exactly what it wrote before.

## Out of scope

- Changing the Jira, GitHub and Tempo flows to set the paths and stop writing the case fields:
  integriq#5298, #5299 and #5300.
- Reading a core object's link back: integriq#5297.
