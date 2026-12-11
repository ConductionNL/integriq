# Tasks: GemeenteOplossingen (GO) RIS importer — API investigation

> needs-API-investigation — investigation tasks only; no connector is built here.

## 1. API investigation (blocking — do before any build)

- [ ] 1.1 Confirm which GO product exposes RIS data and whether the GO RIS API is distinct from the iBabs API (GO acquired iBabs); record the production base URL.
- [ ] 1.2 Determine the auth model (public read vs keyed/OAuth2) and the per-municipality identifiers required.
- [ ] 1.3 Document the read endpoints for vergaderingen, agendapunten, besluiten/moties and stemmen, with their pagination/results envelope (`resultsPosition`, `idPosition`).
- [ ] 1.4 Capture sample payloads and the source field names per object type so Twig mappings can be written.
- [ ] 1.5 Determine whether GO exposes individual votes (stemmen) or only aggregate tallies.

> 2026-12-05, lane integriq-1, desk research (public web only): GO (GemeenteOplossingen) and iBabs (MSI Communication) publish no public API documentation for meetings, decisions or votes. Found: GO's stemgedrag module records the vote per faction and per council member per agenda item (filled through the GO meeting app, by the clerk, or from voting devices), so individual votes exist in the product; whether an API serves them is not public. Both suppliers implement Open Raadsinformatie (ORI), whose information model carries STEMMING and individual stemmen, so ORI is a likely read path that needs no vendor key. OpenConnector's iBabs notes name `api.ibabs.eu` with an API key and say besluit polling needs iBabs API access. BLOCKED for 1.1 to 1.5: vendor API access (a municipality's GO account or GO's own documentation), which a lane cannot obtain. NOTE in the coordinator queue. Section 2 stays deferred until section 1 is answered.

## 2. Build (deferred — only after section 1 is answered)

- [x] 2.1 Add a GO Source under `configurations/decidesk-ris-import/` with empty credential placeholders (ADR-003).
  > 2026-12-07 (integriq-p1, TASK-TRIAGE CLOUD): `sources/go-ris-v1.json`, disabled, with `location`, the key header, `organisatieId` and an OAuth2 client all empty. Nothing is guessed: the base URL and auth model stay empty until 1.1/1.2 are answered from GO's documentation, which is why both credential shapes are present. Listed in the bundle README. 2.2 and 2.3 still wait on 1.3 to 1.5.
- [ ] 2.2 Add GO mappings → decidesk Meeting/AgendaItem/Decision/Vote.
- [ ] 2.3 Add GO synchronizations with `targetType: register/schema` → `decidesk/<schema>`.
