# Tasks: GemeenteOplossingen (GO) councils into decidesk through OpenBesluitvorming

## 1. API investigation

- [x] 1.1 Confirm which GO product exposes RIS data and whether the GO RIS API is distinct from the iBabs API (GO acquired iBabs); record the production base URL.
  > GO serves its own public API per council at the council's host (for example `https://raad.dordrecht.nl/api`), distinct from iBabs. The 33 council hosts are listed in OpenBesluitvorming's source catalogue.
- [x] 1.2 Determine the auth model (public read vs keyed/OAuth2) and the per-municipality identifiers required.
  > Public read, no key. The council is identified by its host; committees by their `dmu` id.
- [x] 1.3 Document the read endpoints for vergaderingen, agendapunten, besluiten/moties and stemmen, with their pagination/results envelope (`resultsPosition`, `idPosition`).
  > `GET /v1/dmus`, `GET /v1/meetings?date_from=<unix>&date_to=<unix>` (bare array, agenda items under `items`, no pagination, `idPosition: id`), `GET /v1/meetings/{id}/documents/{documentId}`. No endpoint for besluiten, moties or stemmen.
- [x] 1.4 Capture sample payloads and the source field names per object type so Twig mappings can be written.
  > Recorded from raad.dordrecht.nl and from the OpenBesluitvorming export (dordrecht, houten); the test fixtures use them.
- [x] 1.5 Determine whether GO exposes individual votes (stemmen) or only aggregate tallies.
  > Neither through its public API, and OpenBesluitvorming carries no GO motions. Individual votes come from iBabs councils through OpenBesluitvorming.

## 2. Build (decided 27 Dec 2026: through OpenBesluitvorming, the successor of ORI)

- [x] 2.1 Add a GO Source under `configurations/decidesk-ris-import/` with empty credential placeholders (ADR-003).
  > `sources/go-ris-v1.json` stays the disabled placeholder; its description now records the API found in section 1.
- [x] 2.2 Add OpenBesluitvorming mappings → decidesk Meeting/AgendaItem/Decision (votes: integriq#5582).
- [x] 2.3 Add OpenBesluitvorming synchronizations with `targetType: register/schema` → `decidesk/<schema>`, and the keyless source `sources/openbesluitvorming-v1.json`.
- [x] 2.4 Extend `DecideskRisImportBundleTest` with the new source, the export conditions and the mappings rendered against recorded records.
- [x] 2.5 Update the bundle README.
