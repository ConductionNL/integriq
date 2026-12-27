# Tasks

- [x] 0. Spec: this change (REQ-CTS-001 to 003).
- [ ] 1. Move the sources of the 29 fragments that ship nothing but sources (of 80 fragments with 96 sources; the other 46 wait on D5) into a template under `lib/Settings/connector-templates/<set>/` with its `x-template` block; `npm run check:connector-templates` passes. One set per PR.
- [ ] 2. A test that no register fragment ships a `source` object (REQ-CTS-001).
- [ ] 2b. A `## MODIFIED Requirements` section for the "Pre-built ... source seed" requirements of `openspec/specs/source-management/spec.md`, and `SeededSourcesMaterialiseTest` and `SourceMockModeSeedTest` moved to the template library (design D6).
- [x] 3. `DemoDataService` creates the demo sources from `flow-node-demo-sources.json`, which leaves `register.d/` (REQ-CTS-002). Test: `DemoDataServiceTest`.
- [ ] 4. Repair step plus occ command with a dry-run option for the clean-up of untouched seeded sources (REQ-CTS-003). Tests for removed, kept-when-referenced, kept-when-touched and dry-run.
- [ ] 5. Playwright for the fresh-install and Instantiate scenarios; `composer check:strict` and `npm run lint` once before the last PR.
- [ ] 6. Prove on cloud.conduction.nl (human step) and link the evidence on hydra#872.

Progress on task 1: the `language` set (DeepL and LibreTranslate), the `messaging` set (CM.com, MessageBird, Twilio, WhatsApp Cloud API, WhatsApp BSP, the SMTP mail relay), the `bookkeeping` set (Mollie, the PSD2 bank aggregator, the corporate card feed) the `company` set (OpenCorporates) and the `mobility` set (OpenRouteService, TomTom, RDW open data) and the `payments` set (iDEAL ouderbijdrage, its psp-source-template requirements modified in this change) are moved, 13 sources-only fragments to go. The GitHub sources wait as well: opencatalogi's publiccode harvest flow names `github-raw` by slug, the cross-app case of design D5. The Peppol access point template has no natural default address, and the template check refuses an empty location, so it waits on a decision about generic templates. Of those, BRP, KvK, the KvK mutation service, BRK, WOZ, SBB, Passwork, Jira and Tempo and the ZGW case system are reached by slug from integriq's own code (property sources, the BRP handover from pipelinq, registry subscriptions), so each needs its consumer to create the source from the template before it can move.

Progress on task 2b: the outbound-messaging requirement is modified in this change's `source-management` delta, and its tests moved from `SeededSourcesMaterialiseTest` and `SourceMockModeSeedTest` to `MessagingSourceTemplatesTest`. The KvK and OpenCorporates requirement is modified for OpenCorporates; BRP, KvK and xWiki follow with their sets.
