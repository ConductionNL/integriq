---
kind: code
depends_on: [zgw-connectors-for-dossiq]
status: blocked
---

# Proposal: connectors-inavigator-case-type-mapping

## Summary

A municipality keeps its case types and products in i-Navigator and wants
them in the case type catalogue without retyping, with every custom
attribute. This change ships the i-Navigator source template, the
synchronization and the mapping that write them into the case type schema an
operator picks.

## Why

Row `integriq:con-inavigator`. Demand: Gemeente Stein, tender 226100,
requirements 166838 and 166851 (i-Navigator content must be importable into
the case type catalogue with unlimited case attributes).

## Origin

Split from `connectors-inavigator-case-types` on 26 Dec 2026 (Ruben's
decision on integriq#5167). That change also built the change set at the
approval gate, accept or supersede, and the change set on the approval
screen; those parts are archived under
`openspec/changes/archive/2026-12-26-connectors-inavigator-case-types/`, and
a re-import of i-Navigator content is previewed through them.

## Blocked

No checkable i-Navigator interface exists yet. Decision D1 of the archived
change records it: the import is not built against a guessed interface. This
change waits until the municipality or the supplier shares an interface
description or an anonymised export (story integriq#5391).

## Out of scope

The approval gate and its screen, already on main.
