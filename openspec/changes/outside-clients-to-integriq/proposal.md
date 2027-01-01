# WOZ searches by address, for dossiq's outside clients

## Why

Dossiq is moving its last outside-system clients to integriq (ConductionNL/dossiq#10456, dossiq change `outside-clients-to-integriq`). Its WOZ lookup finds an object by BAG nummeraanduiding and also by postcode and house number. Integriq's WOZ property source only searches by nummeraanduiding, so the address lookup has nowhere to go.

## What changes

- The `woz` property source also searches by postcode and house number, with an optional house letter and addition (`3904 JB 119a-2`). It sends WOZ Bevragen's own query parameters: `postcode`, `huisnummer`, `huisletter`, `huisnummertoevoeging`.
- A query that is neither a nummeraanduiding nor an address still asks nothing.

## Impact

One method in `WozPropertySource`, with its unit test. Later steps of the dossiq story add the PDOK Locatieserver source and the appointment providers here.
