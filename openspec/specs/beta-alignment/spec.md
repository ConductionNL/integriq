# beta-alignment Specification

## Purpose
Integriq's public surfaces (the `appinfo/info.xml` summary and description, the product page and the docs) name only what the app ships, in one shared vocabulary, with the version taken from `info.xml`.

## Requirements

### Requirement: Public-facing surfaces SHALL only claim verified, shipped capabilities (REQ-BA-001)

Integriq's `appinfo/info.xml` description, the `conduction.nl/apps/openconnector`
product page (EN + NL), and the `integriq.conduction.nl` docs MUST only
describe connector protocols, adapters, and compliance claims that are
demonstrably implemented in `lib/` at the time of writing. A protocol or
adapter name MUST NOT appear on a public surface unless it is traceable to a
concrete class/service and, where one exists, a retrofit
`openspec/specs/*` entry.

@e2e exclude documentation and metadata claim: checked by reading info.xml, the docs and the product page against lib/, no browser surface in this app

#### Scenario: Reviewer checks a protocol claim against code

- **GIVEN** a claim on the product page (e.g. "REST and SOAP sources")
- **WHEN** the reviewer greps `lib/` for the corresponding client/service code
- **THEN** a concrete implementation MUST exist (e.g. `CallService`, `SOAPService`)
- @e2e exclude covered by `tests/Unit/AppInfo/InfoXmlSummaryTest.php::testTheClaimedProtocolsHaveAnImplementation` (phpunit); the classes behind the claimed protocols exist in lib/Service; no browser surface

#### Scenario: An unimplemented spec'd capability MUST NOT be marketed

- **GIVEN** an `openspec/specs/*` entry that describes a capability in
  aspirational ("MUST be implemented") rather than retrofit ("already exists")
  language, with no corresponding `lib/Service/Adapter/*` class or registered
  `IntegrationProvider`
- **THEN** that capability MUST NOT appear on the product page, docs, or
  `info.xml` description until it is actually implemented
- @e2e exclude reviewer check, no automated test: whether a spec is aspirational or retrofit is a judgement read from its wording, and the product page lives outside this repository; no browser surface in this app

### Requirement: `info.xml`, product page, and docs SHALL use one shared feature vocabulary and version (REQ-BA-002)

The `<summary>`/`<description>` in `appinfo/info.xml`, the product page's
FeatureList/Showcase copy, and the docs `intro.md` MUST name the same
capabilities using the same terms, and the product page's `version` prop MUST
match `info.xml`'s `<version>` (the source of truth).

@e2e exclude documentation and metadata claim: checked by reading info.xml, the docs and the product page against lib/, no browser surface in this app

#### Scenario: Version drift is corrected

- **GIVEN** `info.xml` version `0.2.16`
- **WHEN** the product page hero is rendered
- **THEN** its `version` prop MUST read `v0.2.16`, not a stale prior value
- @e2e exclude reviewer check, no automated test: the product page that renders the `version` prop lives outside this repository; the source of truth is `<version>` in appinfo/info.xml; no browser surface in this app

#### Scenario: `<summary>` carries real Dutch, not a machine-copy of English

- **GIVEN** the beta-release checklist (ADR-007)
- **WHEN** `info.xml` is reviewed
- **THEN** it MUST declare both `<summary lang="en">` and `<summary lang="nl">`
  with distinct, natural Dutch text — not an English string duplicated under
  a `nl` tag
- @e2e exclude covered by `tests/Unit/AppInfo/InfoXmlSummaryTest.php::testSummaryCarriesRealDutchNotACopyOfEnglish` (phpunit); exactly one en and one nl summary, both non-empty and different; no browser surface
