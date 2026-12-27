---
kind: code
depends_on: [zgw-connectors-for-dossiq]
---

# Proposal: connectors-inavigator-case-type-mapping

## Summary

A municipality keeps its case types and products in i-Navigator and wants
them in the case type catalogue without retyping, with every custom
attribute. This change adds the i-Navigator case type import: a source
template, a synchronization and a mapping onto the case type schema the
operator picks.

## Why

Row `integriq:con-inavigator`, "Import case types and products from
i-Navigator into the case type catalogue". Demand: tender
https://www.tenderned.nl/aankondigingen/overzicht/226100 (Gemeente Stein,
requirements 166838 and 166851: i-Navigator content must be importable into
the ZTC with unlimited case attributes).

## Where this comes from

Split on 26 Dec 2026 from `connectors-inavigator-case-types`, archived as
`archive/2026-12-26-connectors-inavigator-case-types`. That change also built
the preview of every gated synchronization (the change set on the approval
request, accept or supersede, and the change set on the approval screen);
those requirements are now in `openspec/specs/synchronization-engine/spec.md`
(REQ-INAV-003 and REQ-INAV-004). The import itself could not be built: no
checkable i-Navigator interface was available (design D1 of the archived
change). This change carries that remaining work, and stays blocked until a
municipality or the supplier shares an anonymised export or the vendor's
interface document.

## What this change builds

1. Design D1 names the interface i-Navigator publishes over, and the export
   or document it was checked against; the fixture is committed.
2. A dormant i-Navigator source template, a synchronization gated by
   `requiresApproval`, and a mapping that writes each case type onto the
   picked schema, every custom attribute as an entry in `eigenschappen`
   (design D2 of the archived change).

## Out of scope

- The case type catalogue itself; dossiq serves the ZTC over OpenRegister.
- Writing back to i-Navigator.
- The preview and the accept, which are built.

Tracking story: ConductionNL/integriq#5393.
