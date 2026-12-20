# Design: case-publish-to-github

## D1. The guard is generic and named by what it does

`OutboundContentGuard::check(text, context)` returns a `GuardVerdict`: the redacted text and, per finding, its type and a fingerprint. It knows nothing of GitHub or cases, so any outbound route (a webhook body, a mail, an export) can call it. Detectors implement `ContentDetector::find(text): list<ContentHit>` and return spans only; no detector returns, logs or stores a value.

## D2. Rules ported, not re-invented

The rules are ported from jira-migration `scrubber/detectors.py` and `classifier/rules.py`, with their test cases (synthetic values only). The structural checks (11-proef, mod-97) and the context rules (a 9-digit case number opening with a year is not a BSN; a date range is not a phone number) keep false positives down on developer prose. gitleaks itself is a Go binary and is not shipped; its provider token shapes that integriq's sources produce (GitHub, GitLab, AWS, Slack, Stripe, Google, OpenAI, Anthropic) are rules of `SecretDetector`.

## D3. Everything is redacted on a publish

jira-migration only redacted contact data and names for a public target. A publish leaves the instance either way (a private repository is still GitHub), so the guard checks every type on every publish.

## D4. The denylist lives in a register

Schema `outbound_denylist_entry` (`name`, `type` client_name | person_name, `active`, `note`) in the integriq register. `RegisterDenylistSource` reads the active entries on each check. Whole-word, case-insensitive, any whitespace between the words; names shorter than three characters are ignored.

## D5. Fingerprints are keyed on the instance

A fingerprint is the first 16 hex characters of HMAC-SHA-256 over the value, keyed on the instance's `secret`. The same value gives the same fingerprint on one instance (a reviewer can see that two hits are the same value) and nothing that can be looked up elsewhere.

## D6. Publish flow

1. Select cases with `publishTarget` set (not `archive`), status "ready to publish", and no external reference yet.
2. Build title, body (description, folded comments, footer with the external key) and labels.
3. Guard title and body. A hit: store the redacted proposal on the case, set "needs review", stop. A reviewer approves the redacted version (status back to "ready to publish" with `publishApproved`), and the approved text is published as is.
4. `POST /repos/{owner}/{repo}/issues` through the App installation token and the request budget. `private:<repo>` resolves to the configured private owner.
5. Store `issueNummer`, `issueUrl` and the sync's external reference on the case, recording the sync hashes first (REQ-ITS-007), so the following webhook is an echo.
6. A dry run returns the planned issues and writes nothing.
