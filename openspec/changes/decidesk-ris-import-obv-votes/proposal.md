# Import OpenBesluitvorming votes into decidesk

## Why

OpenBesluitvorming publishes how each council member voted on a motion of an
iBabs council. The motion import (`decidesk-ris-import-go-investigation`) brings
the motion into decidesk as a Decision but leaves the votes out: a vote row
carries `option`, `voter`, `voter_name`, `group` and `group_name`, and no date
and no motion. decidesk's Vote requires `castAt`, and a synchronization's
mapping sees only the row, so it cannot reach the motion's date or its
Decision. A griffier who wants voting behaviour per party in decidesk now has
to retype it.

## What changes

- A flow `openbesluitvorming-motion-votes` in `configurations/decidesk-ris-import/flows/`
  reads one motion with its Decision in scope: it reads the motion entity, writes
  one roll-call VotingRound that links the Decision (`subjectDecision`), and for
  each voor or tegen vote writes the member as a Participant (name and party) and
  the Vote, with `castAt` from the motion's date.
- Each Vote is keyed on its VotingRound and its Participant, and each VotingRound
  on the motion, so a member's votes on two motions stay two Votes and a repeat
  run updates instead of duplicating.
- Two object-trigger flows run it after the motion synchronization creates a
  Decision or changes its outcome.
- Two flow mappings, `openbesluitvorming-motion-voting-round` and
  `openbesluitvorming-motion-votes`, shape the round and the votes.

## Out of scope

- Abstentions and absences: OpenBesluitvorming does not publish them.
- Linking a Participant to a governance body: the import does not know which body
  a council's members belong to in this instance.
- Following the export's `X-Next-Cursor` (integriq#5562).

## Impact

Configuration only, no PHP. Every flow ships disabled, like the rest of the bundle.
