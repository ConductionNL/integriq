# Tasks: sources-sbb-training-company-lookup

Kind: code. Size S. Integriq half of learniq `workplace-leerbedrijf-check-through-integriq` (integriq row `con-sbb`).

## Implementation tasks

### Task 1: The lookup event, service and listener
- **spec_ref**: `openspec/changes/sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001`
- **files**: `lib/Event/TrainingCompanyLookupRequestedEvent.php`, `lib/EventListener/TrainingCompanyLookupService.php`, `lib/EventListener/TrainingCompanyLookupRequestedListener.php`, `lib/EventListener/EventListenerBindings.php`
- [x] Implement
- [x] Test (`tests/Unit/EventListener/TrainingCompanyLookupRequestedListenerTest.php`: real event, service and gateway; listed, by erkenningsnummer, unlisted, refusals, live source query, silent source)

### Task 2: The `sbb` source in mock mode
- **spec_ref**: `openspec/changes/sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001`
- **files**: `lib/Settings/register.d/sbb-training-company-source.json`
- [x] Implement
- [x] Test (the PHPUnit test reads the shipped fragment)

### Task 3: Live
- [x] On a dev instance with learniq: verified, rejected and pending through learniq's `checkLeerbedrijf` (learniq task 4.1).
  - Done 28 Nov 2026 on a sandbox instance (NC 34, MariaDB, OpenRegister main, integriq this branch, learniq development): the `sbb` source is seeded in mock mode and enabled; `checkLeerbedrijf` on placements at KVK 00000013 stores `verified` (erkenningsnummer 00000053, until 2028-12-31), at 00000020 `rejected` ("SBB does not list this company as a leerbedrijf"), at 00000017 `expired` (ended 2026-06-30, `endsBeforePlacement`), and with the source switched off `pending` (refusal `source-disabled`, "integriq has no SBB source configured"). `confirm` then answers 200 for the verified placement and 422 for the other three.
