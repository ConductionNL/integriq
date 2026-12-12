# Tasks: stuf-zds-1-2-case-updates

## 1. Client

- [x] 1.1 `StufZdsMessageBuilder::caseUpdate()` builds `updateZaak_ZakLk01` (W, old/new pair, `resultaat/toelichting`, empty old value as noValue)
- [x] 1.2 `StufZdsMessageBuilder::caseStatusUpdate()` builds `actualiseerZaakstatus_ZakLk01`; refuses a status without statustype or datumStatusGezet
- [x] 1.3 `StufZdsCaseClient::updateZaak()` asks geefZaakdetails when no `previous` is given and sends nothing when that fails; `actualiseerZaak()` becomes its deprecated alias; `actualiseerZaakstatus()` added (interface too)
- [x] 1.4 `StufZdsOutbound::OPERATIONS` gains `updateZaak` and `actualiseerZaakstatus` (zakLk01/Lk01); the zakLk02 entry stays for retrying rows
- [x] 1.5 `StufZdsResponseReader::caseDetails()` reads `resultaattoelichting` and the zaaktype from `isVan/gerelateerde` (fallback `zaaktype`)
- [x] 1.6 `StufZdsCaseRequestedEvent` / listener: `updateZaak` (optional `previous`), `actualiseerZaakstatus`, `actualiseerZaak` routed to `updateZaak`
- [x] 1.7 `stuf_message.operation` enum gains `updateZaak`, `actualiseerZaakstatus` (schema 1.2.0)

## 2. Bridge

- [x] 2.1 `OutboundNotificationTranslator` writes the zaaktype as `isVan/gerelateerde` after the zaak's own fields
- [x] 2.2 `InboundMessageTranslator` reads it from `isVan/gerelateerde`, falling back to the `zaaktype` element

## 3. Tests

- [x] 3.1 Builder: old/new shape, element order, round trip of the update through `StufProviderOperationMapper` (update, no clears), status relation, refusal
- [x] 3.2 Client: old values asked first, nothing sent when the question fails, deprecated name sends updateZaak, status SOAPAction
- [x] 3.3 Listener: every operation name reaches its client call
- [x] 3.4 Translators: outbound expected envelope, inbound isVan and legacy fallback; golden fixtures regenerated

## 4. Follow-up (not in this change)

4.1 dossiq: send `previous` with its updates to save the geefZaakdetails round trip, and use `actualiseerZaakstatus` for status changes.
Moved (10 Dec 2026, ovf-a5) to dossiq's change `dossiq-delivers-nothing`: dossiq sends no case update today (only `vrijBericht` through `StufIntegriqBridge`), so the item belongs with the first dossiq caller of a case update, not with this change.
