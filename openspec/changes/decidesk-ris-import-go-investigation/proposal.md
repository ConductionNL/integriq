---
kind: config
status: ready
---

# Proposal: GemeenteOplossingen (GO) councils into decidesk through OpenBesluitvorming

## Problem

The decidesk RIS import bundle (`decidesk-ris-import-bundle`) covers iBabs and
Notubiz. GemeenteOplossingen (GO) is the third large Dutch
raadsinformatiesysteem, and the bundle had no way to read it: GO publishes no
API documentation, so section 1 of this change was an open investigation.

## What the investigation found (27 Dec 2026)

Measured against live councils, not guessed:

- **GO has its own public read API**, one per council, at the council's own host
  (for example `https://raad.dordrecht.nl/api`), distinct from iBabs and without
  a key. `GET /v1/dmus` lists the committees, `GET /v1/meetings?date_from=<unix
  time>&date_to=<unix time>` returns the meetings as a bare JSON array with the
  agenda items nested under `items` (no envelope, no pagination), and
  `GET /v1/meetings/{id}/documents/{documentId}` serves a document.
- **GO publishes no decisions, motions or votes** through that API.
- **Open Raadsinformatie (ORI) is gone.** Its Elasticsearch API was switched off on
  1 November 2026. Its successor, **OpenBesluitvorming**
  (`https://openbesluitvorming.nl`, run by the same team and funded by VNG),
  republishes 33 GO councils, 167 iBabs, 129 Notubiz and 3 Parlaeus sources under
  one documented record format, without a key, with a bulk export and a change
  feed. For iBabs councils it adds motions and, for about half of them, the vote
  of every member with their party.

## Decision

Ruben decided on 27 Dec 2026 (integriq#5168) to read GO and iBabs councils
through one Open Raadsinformatie source and keep the GO source as a placeholder.
Because the ORI API no longer exists, that one source is OpenBesluitvorming, the
replacement ORI's own documentation names.

## What changes

- A source `openbesluitvorming-v1.json`: keyless, disabled, with one placeholder,
  the council's source key.
- Three mappings onto decidesk's Meeting, AgendaItem and Decision
  (`decisionType: motion`), written against the documented record format
  and live sample records.
- Three synchronizations with `targetType: register/schema` and a
  `decidesk/<schema>` target: meetings and motions from the bulk export
  (`format: jsonl`), agenda items from one meeting.
- `go-ris-v1.json` stays disabled as the placeholder for a direct GO connector,
  and its description now records the API the investigation found.

## Out of scope

- Individual votes: a vote row has no date and no motion, which decidesk's Vote
  requires, and a synchronization's mapping sees only the row. Built as a flow in
  integriq#5582.

- A direct GO connector with GO-specific mappings: OpenBesluitvorming already
  reads the same GO API daily.
- Following the export's `X-Next-Cursor` response header: the sync engine pages by
  page number, offset, body token or `Link` header, not by a cursor header, so one
  run reads one page of at most 1,000 records. Follow-up story integriq#5562.
