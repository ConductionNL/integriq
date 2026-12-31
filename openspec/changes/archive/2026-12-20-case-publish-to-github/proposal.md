---
kind: code
depends_on: [issue-tracker-sync]
---

# Proposal: case-publish-to-github

## Summary

A reviewed dossiq case is published as a new GitHub issue. integriq creates the issue, links it to the case, and from then on the existing two-way sync (issue-tracker-sync) applies. Every published text first passes a generic outbound content guard that blocks secrets, key material, personal data and denylisted names.

## Why

- Ruben, 20 Dec 2026: all of Jira first loads into a local instance as dossiq Issue cases. Ruben decides there where each issue goes, and the GitHub ↔ dossiq sync moves each one to its repository. That replaces jira-migration's direct GitHub writer.
- The sync can only write back to issues that are already linked (REQ-ITS-005). It cannot create one.
- Jira text carries client data, credentials and personal data. jira-migration scrubs it in Python before writing; once the route runs through integriq, integriq must guard it itself, on every publish, not only during the migration.

## What Changes

- **Publish a case as a new issue** (issue-tracker-sync, REQ-ITS-010): a case with a `publishTarget` (`<owner>/<repo>`, `private:<repo>` or `archive`) and the status "ready to publish" can be published by an administrator through the flow action "Publish to GitHub", one case or in bulk. integriq creates the issue (title, body, labels; folded comments in the body; a footer with the external key), stores the issue number and URL on the case and links it with the sync's external reference. Idempotent: a linked case is never published twice. It goes through the shared GitHub App connection and the sync's request budget. A dry run lists the planned issues.
- **Outbound content guard** (new capability `outbound-content-guard`): runs on every publish and blocks it on a hit. Secret rules (gitleaks-style provider tokens, password assignments, connection strings, Basic-auth URLs, JWTs, high-entropy tokens), key material (PEM, SSH keys, DER blobs), personal data (BSN with 11-proef, IBAN with mod-97, e-mail, phone, postcode with house number, birthdate) and an administrator-maintained denylist of client and person names, kept in the integriq register. A hit replaces the match with `[REDACTED:<type>]` in a proposed body and sets the case to "needs review"; only an approved redacted version is published. The guard never logs a matched value, only its type and a fingerprint.

## Capabilities

### New Capabilities

- `outbound-content-guard`: checks and redacts any text integriq sends outside the instance.

### Modified Capabilities

- `issue-tracker-sync`: adds REQ-ITS-010, publishing an unlinked case as a new issue.

## Impact

- New `lib/Service/OutboundContentGuard/` (detectors, verdict, register-backed denylist).
- New schema `outbound_denylist_entry` in the integriq register (ADR-001: data in OpenRegister, names never in code).
- New publish service and flow action under `lib/Service/IssueTrackerSync/`.
- dossiq: `publishTarget` and the review statuses on the `conduction-issues` package, the action and a filter view (dossiq change of its own).
- jira-migration: the issues pipeline fills `publishTarget` from `reports/routing-manifest.csv`.

## Out of scope

- Publishing to GitLab or Jira.
- Moving attachments: links only, as in issue-tracker-sync.
