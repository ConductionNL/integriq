# brk-woz-property-sources

## Why

dossiq still talks to the Kadaster BRK and to WOZ Bevragen with its own HTTP clients
(`lib/Service/External/Brk/`, `lib/Service/External/Woz/`). integriq already serves BAG, BRP and
KvK as property sources over seeded sources, so a schema property can name them and dossiq ships no
client. BRK and WOZ have no such binding yet, which keeps dossiq's clients alive (dossiq#10456).

## What changes

- Two property sources, `brk` and `woz`, over one generic binding for HAL registries that answer
  `<collection>/<identifier>` and search `<collection>`.
- Two seeded sources, `brk` and `woz`, in mock mode like `kvk`, so the bindings answer without a key.
- Both are registered in the property-source registry after BAG, BRP and KvK.

## Out of scope

- Retiring dossiq's BRK and WOZ clients: dossiq#10456, once this has merged.
