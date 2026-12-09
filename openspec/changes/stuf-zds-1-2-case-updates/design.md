# Design: stuf-zds-1-2-case-updates

## Decision 1: where the old values of an update come from

`updateZaak_ZakLk01` needs the old value of every field it changes. The command
(`StufZdsCaseRequestedEvent`, `caseIdentification` and `changes`) carries only the new values.
The issue offered two ways:

- a. the asking app sends the old values too (changes the event's arguments and dossiq's caller);
- b. integriq asks the case system with `geefZaakdetails` first and fills the old object from the
  answer (no contract change, one extra synchronous question per update).

**Chosen: b, with a as an optional argument.** The event gains an optional `previous` map. When
it is present the client uses it and asks nothing; when it is absent the client asks
`geefZaakdetails` for `omschrijving`, `resultaat` and `einddatum`. Reasons:

- The case system is the authority on what it holds. The asking app's last known values can be
  stale (another system may have changed the zaak), and a case system that compares the old
  object with its own state refuses a stale one.
- dossiq needs no change to stop sending invalid messages; it can add `previous` later to save
  the round trip.
- When the question fails, nothing is sent and the question's result (with its fout) is
  returned. Sending an update with a guessed old state would be worse than not sending it. The
  circuit breaker is checked before the question, so an open circuit costs no question.

## Decision 2: the old object of a field the case system holds no value for

Written as `xsi:nil="true" StUF:noValue="geenWaarde"`, the StUF convention for "no value". The
`xsi` namespace is declared on that element only, so every other envelope stays byte-identical.

## Decision 3: the status change

`actualiseerZaakstatus` takes `status` with `volgnummer`, `code` and/or `omschrijving` (the
statustype; at least one), `datumStatusGezet` (required) and an optional `toelichting`. The old
object names the zaak only; the new one adds `heeft` (ZAKSTT, verwerkingssoort `T`) with the
`gerelateerde` STT (verwerkingssoort `I`). A status is added, not replaced, so there is no old
value to ask for.

## Decision 4: the old operation name

`actualiseerZaak` is kept on the client interface and on the event as a deprecated alias of
`updateZaak` (old values asked from the case system). `StufZdsOutbound::OPERATIONS` keeps its
`zakLk02` entry so a row written before the upgrade and still `retrying` is retried with its
stored envelope.

## Decision 5: the bridge's zaaktype

Written as `isVan StUF:entiteittype="ZAKZKT"` / `gerelateerde StUF:entiteittype="ZKT"`, with
`omschrijving` (when set) before `code`, as the relations follow the zaak's own attributes in
ZDS element order. The inbound translator reads `isVan/gerelateerde` first and falls back to the
`zaaktype` element, so a peer still running an older integriq bridge keeps working.
