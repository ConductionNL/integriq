# outbound-content-guard Specification

## Purpose

Every text integriq publishes outside the instance first passes one generic guard that blocks secrets, key material, personal data and denylisted names, and proposes a redacted version for review.

## Requirements

### Requirement: Every publish passes the outbound content guard (REQ-OCG-001)

Every text integriq publishes outside the instance through a publish route MUST pass the outbound content guard first. The guard MUST run all detectors (secrets, key material, personal data, the denylist) on the whole text and MUST block the publish when any detector reports a hit. A text without hits MUST pass unchanged.

#### Scenario: A clean text passes
@e2e exclude a server-side check with no screen of its own; covered by PHPUnit tests/Unit/Service/OutboundContentGuard/OutboundContentGuardTest.php
- **GIVEN** an issue body of ordinary prose with a plain URL, a commit SHA, a UUID and a branch name
- **WHEN** the guard checks it
- **THEN** the verdict is not blocked, and the text is unchanged

### Requirement: Secrets and key material block a publish (REQ-OCG-002)

The guard MUST detect gitleaks-style provider tokens (GitHub, GitLab, AWS, Slack, Stripe, Google, OpenAI, Anthropic), password and key assignments (only the value is the hit; a placeholder such as `****`, `<password>` or `${VAR}` is not), connection strings (URL and key-value form), Basic-auth URLs, JWTs, high-entropy tokens, PEM blocks (private keys and certificates, including a block cut off before its END line), SSH keys and base64 DER blobs. Hex digests, UUIDs, commit SHAs, paths and branch names MUST NOT be reported as tokens.

#### Scenario: A password in an issue body is redacted
@e2e exclude a server-side check with no screen of its own; covered by PHPUnit tests/Unit/Service/OutboundContentGuard/OutboundContentGuardTest.php
- **GIVEN** a body with `wachtwoord: <value> en dan inloggen`
- **WHEN** the guard checks it
- **THEN** the proposed body reads `wachtwoord: [REDACTED:password] en dan inloggen`

### Requirement: An administrator maintains a denylist in a register (REQ-OCG-003)

Client and person names that must not leave the instance MUST be kept as `outbound_denylist_entry` objects in the integriq register, maintained by an administrator, and MUST NOT be written in code. The guard MUST read the active entries on every check and MUST match each name as whole words, case-insensitive, with any whitespace between its words. Names shorter than three characters MUST be ignored.

#### Scenario: A denylisted client name is redacted
@e2e exclude a server-side check with no screen of its own; covered by PHPUnit tests/Unit/Service/OutboundContentGuard/OutboundContentGuardTest.php
- **GIVEN** a denylist with client `Gemeente Testdorp` and person `Piet Voorbeeld`
- **WHEN** the guard checks `Piet  Voorbeeld van gemeente testdorp meldt een fout`
- **THEN** the proposed body reads `[REDACTED:person_name] van [REDACTED:client_name] meldt een fout`, and `Acmeville` is not matched by an entry `Acme`

### Requirement: Personal data blocks a publish (REQ-OCG-004)

The guard MUST detect BSNs (nine digits passing the 11-proef, not a year-prefixed case number, version or identifier unless a BSN keyword precedes it), IBANs (NL, BE and DE shapes passing ISO 13616 mod-97), e-mail addresses (not asset names such as `icon@2x.png`), Dutch phone numbers (not dates, versions, permalinks or bare digit runs), a postcode with a nearby house number, and a date near a person-context word (geboren, geboortedatum, in dienst per).

#### Scenario: A BSN blocks the publish
@e2e exclude a server-side check with no screen of its own; covered by PHPUnit tests/Unit/Service/OutboundContentGuard/OutboundContentGuardTest.php
- **GIVEN** a body with `BSN: 111222333` (a synthetic 11-proef-valid number)
- **WHEN** the guard checks it
- **THEN** the verdict is blocked with one `bsn` finding, and `zaak 202455907` in the same body is not a finding

### Requirement: A hit is redacted and sent to review (REQ-OCG-005)

On a hit the guard MUST replace every match with `[REDACTED:<type>]` in a proposed text, merging overlapping matches into one. The publish route MUST store the proposal on the case and set it to "needs review"; only a version a reviewer approved MAY be published. The guard MUST NOT log, store or return a matched value: a finding carries only its type and a fingerprint, the first 16 hex characters of HMAC-SHA-256 over the value keyed on the instance secret.

#### Scenario: A hit is redacted and only its type and fingerprint are logged
@e2e exclude a server-side check with no screen of its own; covered by PHPUnit tests/Unit/Service/OutboundContentGuard/OutboundContentGuardTest.php
- **GIVEN** a body with a password assignment and a BSN
- **WHEN** the guard checks it
- **THEN** one warning is logged with the counts per type and the fingerprints, and neither the log nor the findings contain the password or the BSN
