# registry-field-source: delta for brk-woz-property-sources

## ADDED Requirements

### Requirement: BRK and WOZ bind to their HAL registries (REQ-RFS-009)

integriq MUST offer the property sources `brk` and `woz`, each reading through a seeded source of the same slug, or the source a binding declares. A resolve MUST read `<collection>/<identifier>` (`/kadastraalonroerendezaken` keyed on `identificatie`, `/wozobjecten` keyed on `wozobjectnummer`) and MUST refuse an answer whose identifier differs as unreachable, so the registry degrades to the last value (REQ-RFS-005). A suggestion MUST search the collection only for a query the registry can search (a kadastrale aanduiding for BRK, a BAG nummeraanduiding for WOZ) and MUST ask nothing otherwise.

#### Scenario: A BRK parcel resolves through integriq

- GIVEN the seeded `brk` source
- WHEN a field bound to `brk` resolves the parcel `76870487970000`
- THEN integriq reads `/kadastraalonroerendezaken/76870487970000` on that source and answers the parcel

#### Scenario: A WOZ object resolves through integriq

- GIVEN a field bound to `woz` that declares the source `woz-test`
- WHEN it resolves the WOZ object `036300012345`
- THEN integriq reads `/wozobjecten/036300012345` on `woz-test` and answers the object with its values

#### Scenario: An unreachable BRK or WOZ source degrades

- GIVEN the registry answers without the asked record
- WHEN a field resolves
- THEN the binding reports the source unreachable, and the registry returns the last value labelled stale
