# stuf-zds-1-2-case-updates

## Why

Two StUF-ZKN messages integriq writes do not follow the ZDS 1.2 schema, so a case system that
validates against it answers with a Fo03 (#2705):

1. The ZDS case client sends a case update as `<zkn:zakLk02>` with one object and the functie
   `actualiseerZaak` (SOAPAction `.../actualiseerZaak_Lk02`). ZDS 1.2 has no zakLk02 and no
   actualiseerZaak operation. A case update is `updateZaak_ZakLk01` with `parameters` and exactly
   two `object` elements, the old state and the new one. A status change is
   `actualiseerZaakstatus_ZakLk01`, of the same old/new shape.
2. The old StUF-ZKN bridge writes the zaaktype in a `<zkn:zaaktype>` element and reads it from
   there. The ZDS zaak object has no such element: the zaaktype is the relation
   `isVan/gerelateerde`. Both translators agree with each other, so the round trip stays green,
   but an outbound kennisgeving fails schema validation and a standard inbound zakLk01 loses its
   zaaktype.

## What changes

- The client sends a case update as `updateZaak_ZakLk01`: mutatiesoort `W`, the old object and
  the new object, both naming the zaak, carrying only the fields that change.
- The old values come from the caller when it sends them (`previous`), else integriq asks the
  case system with `geefZaakdetails` first (decision 1 in design.md). When that question fails,
  nothing is sent and the question's fout is the result.
- A new operation `actualiseerZaakstatus` sends `actualiseerZaakstatus_ZakLk01`: the new object
  adds the status as a `heeft` (ZAKSTT) relation to the statustype.
- `actualiseerZaak` stays accepted on the client and on `StufZdsCaseRequestedEvent` as a
  deprecated name of `updateZaak`, so dossiq's dispatch keeps working unchanged.
- `resultaattoelichting` is written as `resultaat/toelichting`, the ZDS group, not as a flat
  element.
- The bridge writes the zaaktype as `isVan/gerelateerde` (ZAKZKT/ZKT, omschrijving then code)
  after the zaak's own fields, and reads it from there with a fallback to the old `zaaktype`
  element. The geefZaakdetails reader reads the zaaktype the same way.
- `stuf_message.operation` gains `updateZaak` and `actualiseerZaakstatus` (schema 1.1.0 to
  1.2.0). `zakLk02` stays in `berichttype` for rows written before this change that may still be
  retrying their stored envelope.

## Out of scope

- Validating against the ZDS 1.2 XSD in CI: the resolved schemas are not vendored. The tests
  assert the old/new shape and round-trip the update through `StufProviderOperationMapper`, the
  provider side that already reads ZDS 1.2 updates.
- The geefZaakdetails reader's `statussen` (it reads `heeftStatus`); no caller depends on it yet.
