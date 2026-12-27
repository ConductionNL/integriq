# Connector templates, not sources

## Why

On cloud.conduction.nl, with integriq installed without demo data, Koppelingen > Bronnen lists about 95 sources nobody asked for (Digipoort SBR, Go1, LinkedIn Learning, Udemy, DeepL, SmartDocuments, Xential and more). They come from 80 register fragments in `lib/Settings/register.d/` that ship 96 `source` objects between them. The register import creates them on every install and repair, whatever the demo-data choice. Ruben chose (24 Dec 2026): templates, not sources. Story: ConductionNL/hydra#872.

## What changes

- The register fragments stop shipping `source` objects. Each definition moves into the existing connector template library, `lib/Settings/connector-templates/`, so there is one catalogue: the Store card's Instantiate creates one source from it.
- Demo-only sources (`flow-node-demo-sources.json`) are created only when the administrator chose demo data, through `DemoDataService`.
- A repair step removes seeded sources that nobody touched: never enabled, never called, not edited since seeding, and not referenced by a synchronization, flow, endpoint or mapping. Every other source stays. An occ command lists what it would remove before anything is removed; the real run logs each removal.
- Configuration packages that ship their own sources (atlassian-jira-tempo, github-issues and others) are unaffected.

## Impact

- `lib/Settings/register.d/*.json`: `source` objects removed.
- `lib/Settings/connector-templates/<set>/`: one template per moved source, checked by `npm run check:connector-templates`.
- `lib/Service/DemoDataService.php`: creates the demo sources.
- New repair step and occ command for the clean-up.
