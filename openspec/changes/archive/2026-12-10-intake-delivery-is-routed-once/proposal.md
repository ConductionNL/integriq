## Why

The Teams signature carries no timestamp, so a captured, signed request stays
valid for ever. Nothing compensated for that: `InboundMessage::$externalId`,
documented as unique per channel, was used for rule matching only. Replaying
a delivery opened or re-routed a case again each time, bounded only by the
per-IP rate limit (#2140). Any channel that redelivers (the inbound leg
answers 503 so a channel delivers again) had the same duplicate risk.

## What Changes

- The public inbound endpoint routes a delivery once. A delivery whose channel
  and channel id match a message stored earlier as routed or held is answered
  with that message (its id, status, reason and target) and is not routed
  again. A message whose routing broke off (received, failed) is routed again.
- The record of what was seen is the stored `intake_message` objects; nothing
  extra is kept, so the store is bounded by the messages' own retention rather
  than by a separate TTL table.
- Found by the live check (tasks 3.x): a routing rule may hand its target a
  fixed value (`{type: const, value}`), so a rule can name the dossiq case
  type a case is opened with; before, no channel message could open a dossiq
  case. dossiq writes a value of its own `intakeChannel` enum for a channel id.
- The signed-in leg (the Office add-in) keeps routing every send: sending the
  same document again is a deliberate act there, not a replay.

## Impact

- Affected specs: `intake-channels` (one requirement added).
- Affected code: `lib/Intake/IntakeRoutingService.php` (`routeOnce()`),
  `lib/Intake/IntakeRoutingServiceInterface.php`,
  `lib/Controller/IntakeChannelsController.php` (`inbound()`).
- API: a repeated delivery answers 202 with the first outcome, as a first
  delivery does.
