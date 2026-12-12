# stuf-zkn-bridge (delta)

## ADDED Requirements

### Requirement: The zaaktype travels as the ZDS isVan relation

The outbound translator SHALL write a zaak's zaaktype as the relation
`isVan StUF:entiteittype="ZAKZKT"` / `gerelateerde StUF:entiteittype="ZKT"`, with the zaaktype
omschrijving (when set) and code, after the zaak's own fields. It SHALL NOT write a `zaaktype`
element, which the ZDS 1.2 zaak object does not have. The inbound translator SHALL read the
zaaktype code and omschrijving from `isVan/gerelateerde`, and only when the object has no such
relation from a `zaaktype` element, so a peer that still writes the old element keeps working.

#### Scenario: An outbound kennisgeving relates its zaaktype

- GIVEN an OR/ZGW zaak with zaaktypeCode `B0337` and zaaktypeOmschrijving `Kapvergunning`
- WHEN it is translated to a zakLk01
- THEN the object carries `isVan/gerelateerde` with omschrijving `Kapvergunning` and code `B0337`
- AND no `zaaktype` element

#### Scenario: A legacy zaaktype element is still read

- GIVEN an inbound zakLk01 whose object has a `zaaktype` element and no `isVan`
- WHEN it is translated
- THEN the zaaktypeCode and zaaktypeOmschrijving are read from that element
