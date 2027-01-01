# Design: connector templates, not sources

## D1. One catalogue

The moved definitions go into `lib/Settings/connector-templates/`, the library the Store already lists and instantiates from (connectors-catalogue-expansion D1). No second catalogue. A fragment's `source` object becomes `<set>/<slug>.json` with its `x-template` block; a fragment that only shipped sources is deleted, one that also ships schemas, mappings or flows keeps those.

## D2. Demo sources go into integriq's own register, not the demo namespace

`DemoDataService::install()` imports the generated mock descriptor under the `integriq.demo` application, so its objects land in a second copy of the schemas, which Koppelingen > Bronnen does not read. Demo sources imported that way would never show. So the demo step imports `flow-node-demo-sources.json` separately, from `lib/Settings/demo/`, into integriq's own register, and only from the demo-data choice. The file leaves `register.d/`, so the register import no longer sees it.

How (checked 27 Dec 2026): `importDescriptor()` hands its data to OpenRegister's `ConfigurationService` through `OpenRegisterAppImport` with `appId`, `version` and `force`. That import also does the version bookkeeping for the `appId` it is given, which is why the demo data uses `integriq.demo`: under `integriq` it could record a version and mask a pending configuration update. The demo sources therefore go through a second call with only the three `source` objects (no schemas, no register), under `appId` `integriq`, the installed app version and `force: true`. By the time an administrator picks demo data the register import of that same version has already run, so the version it records is the one already recorded. The test for task 3 asserts the call's `appId`, that its data holds exactly the three demo sources, and that `install()` makes it only after the demo descriptor import succeeded.

## D3. What counts as untouched

A seeded source is removed only when all of these hold: its slug is one a shipped fragment seeded; `isEnabled` is false; it has no call log entry; its `updated` equals its `created` (nobody saved it after seeding); and no synchronization, flow step, endpoint or mapping names its id, uuid or slug. Any doubt keeps the source. The occ command `integriq:sources:clean-seeded` lists the candidates by default (and with `--dry-run`); it removes only with `--apply`, and refuses that once `seeded_sources_cleaned` is set unless `--force` is given (review of #5499); the repair step runs the same service and logs each removal. The repair step runs once: after its first complete run it records `seeded_sources_cleaned` in the app config and stops, because from then on an untouched, disabled source with a template slug is one an administrator just created from the template (review of integriq#5499). A run that could not read everything removes nothing and leaves the marker unset. Every read is capped at 10,000 objects per schema, and a full page counts as an incomplete read. The call-log check only sees calls the log still holds, because older entries are cleaned up. That is acceptable, because a removed source must also be disabled, unedited and unreferenced. A seed that shipped enabled is never removed, so of the 16 moved seeds the seven that shipped with `isEnabled: true` (cmcom-sms, messagebird-sms, opencorporates, smtp-mail, twilio-sms, whatsapp-bsp, whatsapp-cloud-api) stay on existing instances, and only the nine disabled ones can go. Whether a seed that is enabled but never called should count as untouched is a question for Ruben on hydra#872. Only the sets in `SEEDED_SETS` count as seeded: a set added later was never seeded.

## D4. Order

The clean-up must ship together with, or after, the fragments stop seeding: otherwise the next repair seeds the source again. Task 1 and task 4 therefore land before any instance runs the new repair.

## D5. Sources that ship with their own synchronizations (open)

Measured on 27 Dec 2026: of the 80 fragments that ship sources, 46 also ship a synchronization, mapping or flow that names one of those sources by slug, and 29 ship nothing but sources. The 29 move as task 1 describes. For the 46, removing the source alone leaves a synchronization pointing at nothing. Proposed: such a fragment becomes a template set as a whole (source plus its synchronizations and mappings), and Instantiate creates them together, disabled; the register keeps only schemas. Until that is built, those 46 stay as they are and task 1 covers the 29. Tests that read a moved fragment (for example `CourseMarketplaceSetsTest`) move with it.

## D6. The living spec still asks for seeded sources

`openspec/specs/source-management/spec.md` has "Pre-built ... source seed" requirements (BRP Haal Centraal, KvK and OpenCorporates, outbound messaging, xwiki and others), asserted by `tests/Unit/Settings/SeededSourcesMaterialiseTest.php` and `SourceMockModeSeedTest.php`. This change turns each of them into "a template ships", in a `## MODIFIED Requirements` section of this change's spec delta, and those two tests move to the template library with the sets they cover. The endoflife.date source is seeded live on purpose (`testTheEndoflifeDateSourceMaterialisesOnceAndLive`); it stays seeded unless Ruben says otherwise.
