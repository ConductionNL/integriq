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
- [ ] On a dev instance with learniq: verified, rejected and pending through learniq's `checkLeerbedrijf` (learniq task 4.1).
