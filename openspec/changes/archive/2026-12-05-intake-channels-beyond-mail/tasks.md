# Tasks: intake-channels-beyond-mail

Kind: code. Size M. Round 4 discovery cluster 45, candidates C-intake-21,
C-intake-3, C-intake-35, C-intake-4, C-intake-12 and C-tasks-and-phases-31.
The build plan makes it depend on cluster 51, the intake form as its own
object, portaliq, wave 2. The channel half waits on nothing.

## Implementation tasks

### Task 1: The channel adapter contract
- **spec_ref**: `openspec/changes/intake-channels-beyond-mail/specs/intake-channels/spec.md#requirement-a-channel-is-a-declared-adapter-behind-one-contract-req-ic-001`
- **files**: `lib/Intake/IntakeChannelAdapterInterface.php`, `lib/Intake/IntakeChannelRegistry.php`, `lib/AppInfo/Application.php` (DI tag)
- [x] Implement (`receive`, `describe`, `reply`; the normalised inbound shape with channel id, correspondent, text, attachments, optional location and the raw payload; first-wins collision policy as `IntegrationRegistry`)
- [x] Test (an unknown channel id fails naming itself and creates nothing)

### Task 2: Routing rules and the review inbox
- **spec_ref**: `openspec/changes/intake-channels-beyond-mail/specs/intake-channels/spec.md#requirement-a-routing-rule-maps-a-channel-and-a-payload-onto-a-case-type-req-ic-002`
- **files**: `lib/Intake/IntakeRoutingService.php`, the rule configuration screen, the review inbox
- [x] Implement (channel plus optional condition plus target; a reviewable inbox for an unmatched message; no default case; per-item isolation per `synchronization-engine` REQ-008)
- [x] Test (an unmatched message held with its reason, and a batch with one unparseable item)

### Task 3: The signed submission route
- **spec_ref**: `openspec/changes/intake-channels-beyond-mail/specs/intake-channels/spec.md#requirement-a-submission-arrives-over-a-signed-webhook-and-maps-to-a-case-type-req-ic-003`
- **files**: the endpoint generalised from `open-formulieren-intake` REQ-001, the submission mapping configuration
- [x] Implement (signature verified before the body is read, field mapping as configuration, a rejected submission recorded, a mapping onto a missing field refused at save)
- [x] Test (PHPUnit on the endpoint covers the signed and the unsigned delivery, including that the adapter is never asked to parse an unsigned one; the Newman collection is deferred to the quality sweep)

### Task 4: Location and media on the inbound shape
- **spec_ref**: `openspec/changes/intake-channels-beyond-mail/specs/intake-channels/spec.md#requirement-a-public-space-report-carries-its-location-and-its-media-req-ic-004`
- **files**: the normalised shape, the routing write path, the attachment hand-off
- [x] Implement (location written to the mapped field, media held as attachments, nothing written when the channel supplies nothing)
- [x] Test (a report with coordinates and photos, and a channel with neither)

### Task 5: Reply on the arriving channel
- **spec_ref**: `openspec/changes/intake-channels-beyond-mail/specs/intake-channels/spec.md#requirement-a-reply-goes-back-over-the-channel-it-arrived-on-req-ic-005`
- **files**: the reply path, the recorded channel id and correspondent, the call into the outbound message log
- [x] Implement (`reply()` on the arriving channel, `unsupported by this channel` where it cannot, no silent fallback, every reply recorded)
- [x] Test

### Task 6: Coordination, docs and the hand-offs
- **files**: `docs/`, Dutch and English strings, the catalogue entries, this change's row in `competitor-parity-2026-09`
- [x] Tell dossiq that `case.intakeChannel` can be written from the channel that delivered the message, beside the form's own channel from buildiq's `forms-per-case-type`
  > 2026-11-26: handed over in the lanes' handoff log (builders-idle.md, live-integriq-1, "FOR b-dossiq"), naming the integriq side it builds on.
- [x] Ask the portaliq lane, cluster 51, for the form definition a submission mapping names, and agree what happens when it is missing
  > 2026-11-26: asked (COORDINATOR-QUEUE.md, live-integriq-1) with three options and a recommendation: hold the submission unmapped and visible as 'form definition missing', write no case. Open until the portaliq lane answers.
  > 2026-12-05, DECISION (lane integriq-1, the recommended and most conservative option; no answer came in nine days): option (a). A submission whose form no mapping or routing rule covers is held in the reviewable inbox with its reason and no case is written; nothing is guessed and nothing is lost. That is what `IntakeRoutingService` already does for every message that matches no rule (task 2, "an unmatched message held with its reason"), so no code changes; REQ-IC-003 gains the scenario. Recorded in the coordinator queue for the portaliq lanes.
- [x] Record C-intake-4 as belonging to the Nextcloud platform programme under D9, and C-intake-12 and C-tasks-and-phases-31 as a product decision with documented passers only under D21
- [x] Test (`tests/e2e/intake-channels.spec.ts`, `openspec validate intake-channels-beyond-mail --type change --strict`)

### Task 7: Assign and reply from the shared inbox
- **spec_ref**: `openspec/changes/intake-channels-beyond-mail/specs/intake-channels/spec.md#requirement-a-handler-works-a-message-from-the-shared-inbox-req-ic-021`
- **files**: `src/manifest.d/intake-channels.json` (row actions on IntakeMessages), `lib/Controller/IntakeChannelsController.php` (assign route next to `reply()`), `lib/Intake/IntakeRoutingService.php`, `appinfo/routes.php`, `l10n/nl.json`, `l10n/en.json`
- **acceptance_criteria**:
  - GIVEN a held message WHEN a handler assigns it to a case THEN it is linked with its attachments and the assigner is recorded
  - GIVEN a message from a channel that can reply WHEN a handler replies from the inbox THEN `IntakeReplyService::reply()` sends it on that channel
- [x] Implement (rows `msg-shared-inbox`, `msg-reply-channel`)
  - Done: `POST /api/intake/messages/{id}/assign` behind the new `intake.assign` action right (`IntakeChannelsController::assign()`), `IntakeAssignmentService` (a held, routed or assigned message gets `status: assigned`, `targetRef`, `assignedBy`, `assignedAt`; the owning app is handed the message and its attachments through `IntakeMessageAssignedEvent`), the `intake_message` schema 1.2.0 fields, and the inbox's Case and Assigned by columns. The reply route already existed.
  - The two row actions (2026-11-25): the inbox's `row-actions` slot (`IntakeMessageRowActions.vue`) offers "Assign to case" on a held or routed message and "Reply" on a message whose channel can reply (`canReply` from `GET /api/intake/channels`). Each opens a dialog, posts to its route and reloads the inbox. Without an app-shell feed of action rights, the slot asks `GET /api/intake/messages/rights` once per page load. That route answers the ADR-023 gate's `can()` for `intake.assign` and `intake.reply`, so a reader without the right sees neither action, and the routes still refuse them with 403. Strings in `l10n/en.json` and `l10n/nl.json` ("Toewijzen aan zaak", "Beantwoorden"), rebuilt into the `.js` catalogues.
- [x] Test (PHPUnit for the assign route; Playwright for the two row actions) — Playwright written, runs in nightly
  - Done: PHPUnit `IntakeChannelsControllerAssignTest`, `IntakeAssignmentServiceTest` and `IntakeChannelsControllerRightsTest`; vitest `intakeInboxActions.spec.js` (who sees which action, the two posts, the refusals). Written, not run here (it needs a live instance): the three REQ-IC-021 scenarios in `tests/e2e/intake-channels.spec.ts`.

