# Decidesk RIS import bundle

Integriq configuration bundle that imports **raadsinformatie (RIS)** data —
vergaderingen (meetings), agendapunten (agenda items), besluiten/moties
(motions/decisions) and stemmen (votes) — from the **iBabs** and **Notubiz**
raadsinformatiesystemen, and through **OpenBesluitvorming** from
GemeenteOplossingen (GO), iBabs and Notubiz councils, straight into
**decidesk's** OpenRegister objects.

decidesk's `Meeting`, `AgendaItem`, `Decision` and `Vote` schemas are already
aligned to OpenRaadsinformatie (ORI) / Popolo, so they are the import target.
`Motion`/`Amendment`/`Resolution` were folded into the unified `Decision` schema
in the decision-model refactor, so RIS besluiten/moties map to
`Decision` with `decisionType: motion`.

## Contents

The JSON files here follow the Integriq `configurations/` convention (same
shape as `xxllnc-zoekendpoint-woo/`). They are meant to be imported via the
Integriq import UI / API (copy/paste into a Postman request that creates
that object type). **No credentials are committed** (ADR-003 zero-knowledge);
every source ships with empty placeholder credentials and `isEnabled: false`.

### sources/
- `ibabs-ris-v1.json` — iBabs RIS REST API. Placeholders: `headers.Authorization` (API key) + `organisatieId`.
- `notubiz-ris-v1.json` — Notubiz public read API (`https://api.notubiz.nl`). Placeholders: `organisation_id` + optional `oauth.*` block for gated feeds.
- `openbesluitvorming-v1.json` — OpenBesluitvorming public read API (`https://openbesluitvorming.nl`), the successor of Open Raadsinformatie (ORI), whose API was switched off on 1 November 2026. No key. Placeholder: `source`, the council's source key from `GET /api/sources` (for example `dordrecht`). This is how GO councils are read: GO publishes meetings and agenda items, no motions or votes. iBabs councils add motions and their individual votes. A vote row carries no date and no motion, which decidesk's Vote needs, so the votes come in through the flows below, not a synchronization.
- `go-ris-v1.json` — placeholder for a direct GemeenteOplossingen (GO) connector, disabled. Its description records what the investigation found (a public per-council API with meetings and agenda items, no decisions or votes). No GO-specific mappings or synchronizations: GO councils go through OpenBesluitvorming (openspec change `decidesk-ris-import-go-investigation`).

### mappings/
RIS payload → decidesk OR object shape (Twig mappings, lenient on source field names):
- iBabs: Vergadering→Meeting, Agendapunt→AgendaItem, Besluit→Decision, Stem→Vote
- Notubiz: Event→Meeting, Agenda Item→AgendaItem, Decision→Decision, Vote→Vote
- OpenBesluitvorming: Meeting→Meeting, Agenda Item→AgendaItem, Motion→Decision
- Flow mappings (named by slug): `openbesluitvorming-motion-voting-round` (a motion's roll-call VotingRound) and `openbesluitvorming-motion-votes` (its voor and tegen votes)

### synchronizations/
`targetType: register/schema`, `targetId: decidesk/<schema>` so the sync writes
straight into decidesk's OR objects. One sync per (source × object type), 11 total.

The OpenBesluitvorming meeting and motion syncs read the bulk export
(`/api/export/snapshot`, NDJSON, `format: jsonl`). A run starts at its `cursor`
(`meeting:` or `motion:`) and reads pages of at most 1,000 records, sending the
`X-Next-Cursor` response header of each page as the next `cursor`, until
`X-Has-More` is false. A run that stops early resumes from the last cursor it read. The agenda item sync reads one meeting at a time
(`/api/entities/{{meetingId}}`). OpenBesluitvorming
allows 60 requests a minute per client.

### flows/
OpenBesluitvorming votes, which a synchronization cannot import because a vote row has no date and no motion:
- `openbesluitvorming-motion-votes` reads one imported motion (the Decision, passed as `object`) from `/api/entities/{externalReference}`, upserts one roll-call VotingRound that links the Decision through `subjectDecision` (keyed on `openbesluitvorming:<motion id>`), and for each voor or tegen vote upserts the member as a Participant (name and party, role member) and the Vote (keyed on its VotingRound and Participant), with `castAt` from the motion's date. OpenBesluitvorming publishes no abstentions or absences.
- `openbesluitvorming-motion-votes-on-create` and `-on-outcome` run it when the motion synchronization creates a Decision or changes its outcome or lifecycle.

The flows write to the `decidiq` register and ship disabled; enable them once the motion synchronization runs.

## Per-instance wiring (the only deferred step — needs creds)

The mappings, syncs and sources are complete and import-ready. To actually run an
ingestion you must, **per municipality**:

1. Fill the source credentials (`headers.Authorization` + `organisatieId` for iBabs;
   `organisation_id` (+ optional OAuth2) for Notubiz; only `source` for
   OpenBesluitvorming) and set `isEnabled: true`.
2. Replace the `targetId` placeholder `decidesk/<schema>` with this instance's real
   OpenRegister register + schema ids (e.g. `42/137`). Integriq resolves
   `register/schema` by id pair; the `decidesk/<schema>` form documents intent.
3. Supply the per-run path variables (`{{vergaderingId}}`, `{{besluitId}}`,
   `{{event_id}}`, `{{decision_id}}`, `{{meetingId}}`) for the
   child syncs. OpenBesluitvorming entity ids contain colons, so URL-encode them.

Runtime ingestion cannot be exercised without per-municipality credentials and a
live RIS feed — that is the only part not validated here.
