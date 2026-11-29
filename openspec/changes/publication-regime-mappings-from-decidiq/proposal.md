# Proposal: publication-regime-mappings-from-decidiq

kind: code. Cites **ADR-022** (apps consume OpenRegister abstractions), **ADR-031** (declare behaviour in the schema) and **ADR-037** (register fragments). Opened at the request of decidiq `hand-woo-diwoo-to-integriq` task 2.2.

## Why

decidiq retired three schemas because they describe one country's publication regime, not a governance concept (decidiq `openspec/changes/hand-woo-diwoo-to-integriq/proposal.md`, register fragment `lib/Settings/register.d/87-hand-woo-diwoo-to-integriq.json`). The retirement was non-destructive and replaced nothing: the knowledge now sits in rows nobody reads. Mapping an object onto a national publication standard is integriq's job. The precedent is `woo-index-mapping` (REQ-WOOM-001 to 003), which already maps an opencatalogi publication onto the Woo-index fields. So these three belong here:

- **`WooCategorieMapping`** binds one publishable object type, named by schema slug or by a payload discriminator, to a Woo informatiecategorie and its label. The configuration is per type, not per object. An administrator adds the rows and nothing derives them.
- **`WooBestuursorgaan`** binds one governance body to its TOOI organisation identifier, so a publication can name the body in the national thesaurus. There is one row per body.
- **`RegelingExportPackage`** bundles sealed versions of a governing document into a STOP/TPOD delivery. It carries a declarative build and deliver lifecycle, validation errors and a remote reference. Its `regulation` reference already points at decidiq's `governing-document`.

decidiq keeps the rows readable under their retired slugs, so integriq can read them across during its own migration and nothing has to be exported first.

## What changes

- **Category bindings as mapping data.** A sibling app asks integriq through `MappingExecutionRequestedEvent` (REQ-WOOM-001) for the informatiecategorie of an object type. The answer comes from an administrator-filled binding, not from code.
- **Body identifiers as mapping data.** The TOOI identifier of a governance body is a binding row that integriq answers through the same event. decidiq never stores a national identifier again.
- **A delivery package for the national regulations register.** It is built from sealed governing-document versions that decidiq hands over, with integriq's own lifecycle (draft, built, delivered, refused), the validation errors and the remote reference.
- **A one-time read-across.** It copies decidiq's retired rows into the new bindings, idempotently, keyed on their uuid. Rows integriq already holds are left alone.

## Out of scope

- Any change in decidiq. decidiq is the caller and already ships without these schemas.
- Choosing the real STOP/TPOD endpoint and credentials. That is an environment matter, and the delivery runs against a stub until one is configured.

## Capabilities

### Modified Capabilities

- `woo-index-mapping`: new REQ-WOOM-004 (category bindings per object type), REQ-WOOM-005 (body identifiers), REQ-WOOM-006 (delivery package lifecycle) and REQ-WOOM-007 (read-across from decidiq's retired rows).

## Affected projects

- [x] `decidiq`: the brief, already written (hand-woo-diwoo-to-integriq 2.1).
- [ ] `integriq`: this change.
