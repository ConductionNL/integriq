## ADDED Requirements

### Requirement: Mappings derive deterministic ids under a chosen namespace (REQ-FSS-001)

The Twig function `uuidFor(name, namespace)` MUST return the RFC 4122 UUIDv5 of `name` under `namespace`, where `namespace` is a uuid or one of `url`, `dns`, and defaults to integriq's own namespace. The same name and namespace MUST give the same uuid on every run and install. A namespace that is neither MUST be refused.

#### Scenario: The importer's ids are reproduced
@e2e exclude pure function; covered by PHPUnit against Python's uuid5 vectors and the JiraIds vectors
- **GIVEN** the name `jira:case:10042` and the namespace `url`
- **WHEN** a mapping renders `{{ uuidFor('jira:case:' ~ id, 'url') }}`
- **THEN** the result equals the uuid the Python importer computed for the same name

#### Scenario: Without a namespace the id is unchanged
@e2e exclude pure function; covered by PHPUnit
- **GIVEN** a mapping that already writes `{{ uuidFor('course-marketplace:go1:course:' ~ id) }}`
- **WHEN** it runs after this change
- **THEN** it gives the same uuid as before

### Requirement: Mappings convert between document formats (REQ-FSS-002)

The Twig function `convertFormat(value, from, to)` MUST convert a value between named document formats. It MUST support `adf` to `markdown` and `adf` to `text`. An unknown pair MUST fail the mapping with an error naming the pair. A scalar input MUST pass through as text. The same format on both sides MUST return the value as it is. Another format MUST be able to join by registering a converter.

#### Scenario: A rich description becomes markdown
@e2e exclude pure function; covered by the converter fixtures
- **GIVEN** an ADF document with a heading, a nested list, a code block and a link
- **WHEN** `convertFormat(doc, 'adf', 'markdown')` runs
- **THEN** the markdown equals the fixture's expected output

#### Scenario: An unknown pair names itself
@e2e exclude pure function
- **WHEN** `convertFormat(value, 'markdown', 'adf')` runs
- **THEN** the mapping fails with an error naming `markdown` to `adf`

### Requirement: Mappings split text and quantities (REQ-FSS-003)

integriq MUST offer the Twig functions `textChunks(text, size, labelFormat)` (chunks break at the last newline or space past half the size, labelled `({n}/{N})`; a text that fits in one chunk comes back unlabelled), `splitQuantity(total, cap, decimals, minimum)` (ceil(total/cap) parts, the rounding remainder spread over the earliest parts, no part below the minimum), `sortBy(list, path, type, direction)` (stable; `type` `value`, `number` or `date`) and `dedupeConsecutive(list, path)`.

#### Scenario: A long comment becomes labelled parts
@e2e exclude pure function
- **GIVEN** a 2,500 character text and size 990
- **WHEN** `textChunks` runs
- **THEN** it returns 3 parts labelled `(1/3)`, `(2/3)`, `(3/3)` and no part exceeds 990 characters plus its label

#### Scenario: A worklog over the cap is split
@e2e exclude pure function
- **GIVEN** 50 hours and a cap of 24
- **WHEN** `splitQuantity(50, 24, 2)` runs
- **THEN** it returns 16.67, 16.67 and 16.66

#### Scenario: A status history keeps changes only
@e2e exclude pure function
- **GIVEN** status entries new, new, open, new
- **WHEN** `dedupeConsecutive(entries, 'status')` runs
- **THEN** it returns the entries new, open, new

### Requirement: A content-scrub step redacts or blocks secrets and personal data (REQ-FSS-004)

The flow node `integriq.content-scrub` MUST run the OutboundContentGuard detectors over the configured fields of each item. Its configuration MUST be able to name the detectors to run, the finding types that count, the types whose value is redacted wherever it occurs once found, and the person-context words for personal dates. In mode `redact` it MUST replace each finding with `[REDACTED:{type}]` and record `_scrub.findings` per type. In mode `block` it MUST leave the fields untouched and mark the item `_scrub.blocked = true` with the redacted proposal. In mode `report` it MUST leave the fields untouched and only record the findings. The step output MUST count findings per type.

#### Scenario: A password in a ticket description is redacted
@e2e exclude node behaviour; covered by PHPUnit
- **GIVEN** an item whose `description` contains `wachtwoord: Zomer2026!`
- **WHEN** the step runs in mode `redact`
- **THEN** the description holds `[REDACTED:password]` and the step counts one `password` finding

#### Scenario: The private-mode scrub is configuration
@e2e exclude node behaviour; covered by the PHPUnit parity test
- **GIVEN** the step configured with the key material, secret and personal data detectors, the private-mode finding types, BSN and birthdate redacted at every occurrence, and the private-mode person-context words
- **WHEN** it runs over every text of the Scrub fixtures
- **THEN** the redacted text and the counts per type equal those of the private-mode scrub

### Requirement: A three-way field merge decides which side wins (REQ-FSS-006)

The node `integriq.contract-merge` MUST compare each configured field of the source value and the target value against the contract's `fieldHashes`. When one side changed, that side MUST win. When both changed to different values, the later timestamp MUST win and the conflict MUST be written to the audit trail. When neither changed, or both changed to the same value, the item MUST be marked unchanged and not written. The result MUST carry the new hash per field for the contract.

#### Scenario: Both sides changed the title
@e2e exclude node behaviour; covered by PHPUnit
- **GIVEN** a case title changed at 10:00 and the issue title changed at 10:05 since the last sync
- **WHEN** the merge runs
- **THEN** the issue title wins and an audit entry `sync.conflict` names both values

#### Scenario: An echo is skipped
@e2e exclude node behaviour; covered by PHPUnit
- **GIVEN** both sides hold the value this sync wrote to the other
- **WHEN** the merge runs
- **THEN** the item is unchanged and nothing is audited
