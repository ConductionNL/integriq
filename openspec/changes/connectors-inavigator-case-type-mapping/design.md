# Design: connectors-inavigator-case-type-mapping

## D1: The interface is pinned before the import is built

Carried over from the archived `connectors-inavigator-case-types` design
(D1, 29 Sep 2026): no published i-Navigator interface could be checked, so
the source template and mapping are not written. Task 1 of this change
closes when an interface description or an anonymised export is committed
under `tests/fixtures/inavigator/` and this section names it.

## D2: Attributes arrive without a mapping edit

The mapping copies every entry of i-Navigator's custom attributes into the
case type's `eigenschappen` as a list, rather than naming each attribute, so
an attribute added in i-Navigator arrives on the next run unchanged. The
exact source path is fixed by D1.

## D3: Gated by requiresApproval

The synchronization sets `requiresApproval`, so every run pauses with its
change set on the approval screen (REQ-INAV-003 and REQ-INAV-004 in the
synchronization-engine spec) before anything is written.
