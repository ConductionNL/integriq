---
status: ready
---

# GemeenteOplossingen (GO) RIS import

## Purpose

Integriq SHALL import the meetings of GemeenteOplossingen (GO) councils into
decidesk's OpenRegister objects, and the motions and votes of councils that
publish them, through one OpenBesluitvorming source, the successor of Open
Raadsinformatie (ORI).

**Cross-references**: `decidesk-ris-import-bundle`, `configurations/decidesk-ris-import/`.

---

## ADDED Requirements

### Requirement: GO councils SHALL be read through one OpenBesluitvorming source

The bundle SHALL ship one keyless OpenBesluitvorming source whose only
per-council setting is the council's source key, and synchronizations that read
meetings and motions from its bulk export, keeping only upserts of their own
entity type, and agenda items and votes from one meeting or motion.

#### Scenario: GO councils are read through one OpenBesluitvorming source

- **GIVEN** the bundle `configurations/decidesk-ris-import/`
- **WHEN** an administrator imports its OpenBesluitvorming source and synchronizations
- **THEN** the source points at `https://openbesluitvorming.nl`, needs no credentials, ships disabled and has an empty `source` key
- **AND** the meeting and motion synchronizations read `/api/export/snapshot` as `jsonl` from the cursors `meeting:` and `motion:`, keeping only upserts of Meeting and Motion
- @e2e exclude configuration bundle with no route or screen; verified in DecideskRisImportBundleTest

### Requirement: The mappings SHALL produce decidesk shapes from OpenBesluitvorming records

Every OpenBesluitvorming mapping SHALL produce a decidesk Meeting, AgendaItem,
Decision (`decisionType: motion`) or Vote, and every synchronization SHALL use
`targetType: register/schema` with a `decidesk/<schema>` target.

#### Scenario: A GO meeting becomes a decidesk meeting

- **GIVEN** a GO meeting record from the export, whose `payload.name` holds the convocation as HTML
- **WHEN** the meeting mapping runs
- **THEN** the Meeting's title is that text without tags, cut at 255 characters, its scheduled date and location come from `payload.start_date` and `payload.location`, and its external reference is the entity id
- **AND** a meeting with status `cancelled` gets the lifecycle `cancelled`, any other the lifecycle `scheduled`
- @e2e exclude configuration bundle with no route or screen; verified in DecideskRisImportBundleTest

#### Scenario: A motion and its votes become a Decision and Votes

- **GIVEN** a motion record with a normalised `result` and a published `votes` array
- **WHEN** the motion and vote mappings run
- **THEN** `aangenomen` becomes outcome `adopted` and `verworpen` outcome `rejected`, `ingetrokken` gives lifecycle `withdrawn`, `aangehouden` lifecycle `deliberating`, and anything else lifecycle `decided`
- **AND** each vote `voor` becomes a Vote `for` and each `tegen` a Vote `against`, read from the motion's `motion.votes`
- @e2e exclude configuration bundle with no route or screen; the mappings are rendered against recorded OpenBesluitvorming records in DecideskRisImportBundleTest

### Requirement: The direct GO source SHALL stay a placeholder

The bundle SHALL keep `go-ris-v1.json` disabled and SHALL NOT ship a mapping or
synchronization that names GemeenteOplossingen or reads that source.

#### Scenario: The direct GO source stays a placeholder

- **GIVEN** the bundle `configurations/decidesk-ris-import/`
- **WHEN** its mappings and synchronizations are inspected
- **THEN** none is named after GO or reads the source `go-ris-v1`, and `go-ris-v1.json` is disabled with an empty location
- @e2e exclude configuration bundle with no route or screen; verified in DecideskRisImportBundleTest
