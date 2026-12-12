# Note for decidiq: `notubiz-ibabs-griffie-koppeling` duplicates what integriq already ships

Filed by ori-public-serving Task 4 (29 Nov 2026). Addressed to decidiq's
open change `openspec/changes/notubiz-ibabs-griffie-koppeling` (`kind:
openconnector`, hydra.json still points at the old decidesk repository).

## What overlaps

That change proposes NEW NOTUBIZ and iBabs adapters and a sync engine
(polling plus webhooks). integriq already ships the read side:

| Proposed in decidiq | Already in integriq |
| --- | --- |
| NOTUBIZ adapter (REST/JSON) | `lib/Service/NotuBizConnectorService.php` (archived change `2026-06-14-ibabs-notubiz-connector`) |
| iBabs adapter (SOAP + JSON-REST) | `lib/Service/IBabsConnectorService.php` (same change) |
| Polling sync engine | `lib/BackgroundJob/RISPollJob.php` (archived change `2026-06-15-decidesk-ris-import-bundle`) |

Building the adapters again in decidiq would mean two clients per vendor,
two credential stores and two poll schedules for one council.

## Recommendation

Fold the read half into integriq and narrow the decidiq change to what only
decidiq can own:

1. **Close in decidiq**: the NOTUBIZ and iBabs adapters and the polling
   engine. integriq's connectors and `RISPollJob` are the integration layer
   (ADR-019); decidiq consumes what they land.
2. **Keep in decidiq**: the schemas the change adds to decidiq's own data
   (`ExternalIdentifier`, `SyncConflict`, `FractieRol`, the attendance and
   written-question objects) and the griffie-facing conflict resolution
   screens, which are decidiq's UI.
3. **New, in integriq, only if decidiq still wants it**: the write-back half
   (summaries, transcript links and participation signals sent to NOTUBIZ or
   iBabs) and webhooks, as a change on the existing connectors rather than
   new adapters.

## Non-regression

ori-public-serving changes no RIS polling. TC-14 (the RIS poll job) is
outside the ORI API and is not part of the parity collection; the archived
connector changes keep their own tests.
