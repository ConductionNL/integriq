# Tasks: intake-delivery-is-routed-once

- [x] 1.1 `IntakeRoutingService::routeOnce()`: a routed or held message with the same channel and channel id answers a repeat; otherwise `route()`.
- [x] 1.2 `IntakeChannelsController::inbound()` routes through `routeOnce()`.
- [x] 2.1 Unit tests: a repeat returns the earlier message and routes nothing; another channel's id, an empty id, a received or failed earlier message and an unreadable store route as new; the inbound leg calls `routeOnce()`.
- [x] 2.2 Live check: replay one signed Teams delivery twice on a running instance; one case is opened and both answers carry the same message id.
  - Done 10 Dec (integriq-a5) on Nextcloud 34.0.6 + PostgreSQL 16.15, OpenRegister main 1af9b99f, integriq development 90a5aae + this branch, dossiq development 40292cce + dossiq#9371. A Teams consumer with an HMAC secret (`scheme: teams`, `header: Authorization`) and a rule on `teams` onto `case` (`title` from `text`, `caseType` fixed to a dossiq case type). The same signed request twice: both answers 202 with the same message id, status `routed` and the same case ref; one `intake_message` for the activity id; dossiq's case count 1 -> 2 (one case, `intakeChannel: other`). A bad signature answers 401. Two gaps found on the way, fixed in 3.x: no rule could name a case type, and dossiq refused every channel id as `intakeChannel`.

## 3. Found during the live check

- [x] 3.1 A rule's `fieldMapping` source may be a fixed value `{type: const, value}` (`IntakeRoutingService::constantOf()`, `buildTargetPayload()`); any other source object is refused at save naming the field (`validateRule()`). PHPUnit: a fixed value reaches the target, an unknown object writes nothing, a malformed one is refused at save, a good one is accepted. Live: the malformed save answered 400 naming `caseType`, the good one 201.
- [x] 3.2 The rule dialog keeps a fixed value through a save (`intakeRuleDraft.js`). Vitest: round-trip of a rule with `caseType` fixed; red against development.
- [x] 3.3 dossiq: `ChannelIntake` writes a value of the case's `intakeChannel` enum (`intakeChannelOf()`: `form-submission` -> `forms`, `mail*`/`email` -> `email`, `phone`/`post`/`website` as is, any other channel -> `other`); before, the case save refused `teams` and every other id, so no routed message opened a case. Landed in dossiq#9371 (88150f19).
- [x] 3.4 The rule dialog offers a "fixed value" row, so an administrator need not write the rule through the API.
  - Done 10 Dec (integriq-a5): "Add fixed value" adds a row whose value is a text field (`Fixed value`) in place of the message-source select; it saves as `{type: const, value}`, an empty one is left out. Vitest: the draft writes it and drops an empty one; the mounted dialog adds the row and edits its value. Strings in en, nl, de; other locales fall back to English.
- [x] 3.5 For a rule onto dossiq's `case`, offer the case types as a picker on the `caseType` row instead of a typed id (reads dossiq's case types; no board draws this dialog yet).
  - Done 10 Dec (integriq-a5): `fetchDossiqCaseTypes()` reads `objects/dossiq/caseType`; a fixed `caseType` row of a rule onto `case` is a "Case type" select by title. Without dossiq (the read fails) the row stays the text field. Vitest: options sorted by title, the stored id preselected, a pick writes the id; a failed read keeps the text field.

