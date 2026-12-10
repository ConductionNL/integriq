# stuf-zds-case-client (delta)

## MODIFIED Requirements

### Requirement: Case message construction

The client SHALL build zakLk01 creeerZaak, zakLk01 updateZaak, zakLk01 actualiseerZaakstatus,
zakLv01 geefZaakdetails, genereerZaakIdentificatie_Di02 and template-named Du01 vrij berichten as
complete SOAP envelopes with stuurgegevens from the source (zender, ontvanger, gebruiker), a fresh
26-character referentienummer and a seventeen-digit tijdstipBericht. It SHALL NOT build a zakLk02,
which ZDS 1.2 does not define. A creeerZaak without a zaaktype omschrijving, with documents over
the payload limit, an actualiseerZaakstatus without a statustype or datumStatusGezet, or a vrij
bericht missing a required field SHALL be refused before anything is sent.

#### Scenario: A creeerZaak carries the zaaktype the caller mapped

- GIVEN a case and the zaaktype omschrijving `Melding openbare ruimte`
- WHEN the client builds the creeerZaak
- THEN the zakLk01 object carries that zaaktype omschrijving and verwerkingssoort `T`

#### Scenario: A status without a statustype is refused

- GIVEN a status with a datumStatusGezet and no volgnummer, code or omschrijving
- WHEN the client builds the actualiseerZaakstatus
- THEN it refuses before anything is sent

### Requirement: Case operations

The client SHALL offer creeerZaak (asking for an identificatie first when the source sets
`caseIdentificationStrategy: vooraf`), updateZaak, actualiseerZaakstatus, geefZaakdetails,
genereerZaakIdentificatie and vrijBericht against a StUF-ZKN source in `rest` mode, and refuse a
source in `log` mode. `actualiseerZaak` SHALL remain accepted as a deprecated name of updateZaak.

#### Scenario: vooraf allocates the identificatie first

- GIVEN a source with `caseIdentificationStrategy: vooraf`
- WHEN the client sends a creeerZaak
- THEN it first sends genereerZaakIdentificatie and puts the allocated identificatie in the zakLk01

#### Scenario: The deprecated name sends an updateZaak

- GIVEN a sibling app that asks for `actualiseerZaak`
- WHEN the client sends it
- THEN the case system receives an updateZaak_ZakLk01 with SOAPAction `.../updateZaak_Lk01`

## ADDED Requirements

### Requirement: A case update carries the old and the new state

An updateZaak SHALL be a zakLk01 with mutatiesoort `W` and exactly two `object` elements, both
naming the zaak by identificatie with verwerkingssoort `W`: the first holds the old values, the
second the new values, of only the fields that change (`omschrijving`, `resultaat/toelichting`,
`einddatum`, in that order). An old field the case system holds no value for SHALL be written
empty with `xsi:nil="true"` and `StUF:noValue="geenWaarde"`. The old values SHALL come from the
caller's `previous` when it sends them; otherwise the client SHALL ask the case system with
geefZaakdetails first, and when that question fails SHALL send nothing and return the question's
result. An actualiseerZaakstatus SHALL be a zakLk01 with mutatiesoort `W` whose old object names
the zaak and whose new object adds the status as a `heeft` relation (ZAKSTT, verwerkingssoort
`T`) to the statustype, with its datumStatusGezet.

#### Scenario: The old values are asked first

- GIVEN a zaak Z-1 whose omschrijving in the case system is `Klacht`
- WHEN a sibling app asks for an updateZaak of its omschrijving to `Klacht over geluid` without `previous`
- THEN the client first sends a geefZaakdetails for Z-1
- AND the updateZaak's first object carries `Klacht` and its second `Klacht over geluid`

#### Scenario: A failed question sends no update

- GIVEN a case system that answers the geefZaakdetails with a Fo03
- WHEN a sibling app asks for an updateZaak without `previous`
- THEN no updateZaak is sent and the result carries the Fo03's code

#### Scenario: integriq's own provider side reads the update

- GIVEN an updateZaak the client built
- WHEN it is read by the StUF provider operation mapper
- THEN it is an update of the new values and clears nothing
