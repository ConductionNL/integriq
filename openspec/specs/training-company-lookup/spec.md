---
status: implemented
---

# training-company-lookup Specification

## Purpose
integriq answers a sibling app (learniq) whether a company is a recognised training company
(leerbedrijf) at SBB, by KVK number or erkenningsnummer, through an event and the `sbb` source.
Archived from change `sources-sbb-training-company-lookup` (2026-11-28).

## Requirements
### Requirement: A sibling app asks whether a company is a recognised training company (REQ-TCL-001)

Integriq MUST offer `OCA\Integriq\Event\TrainingCompanyLookupRequestedEvent` with the asking app and a request `{source, number}`, where `number` is a KVK number or an erkenningsnummer. For source `sbb` integriq MUST read its `sbb` source and answer `{found, erkenningNumber, endDate}` (`endDate` as `Y-m-d`, or null). A company the source does not list MUST be answered `found: false`. A source in mock mode MUST be answered from its shipped response without an outbound call. Integriq MUST ship the `sbb` source in mock mode listing the example training companies.

#### Scenario: learniq checks a listed company
- GIVEN the shipped `sbb` source in mock mode
- WHEN learniq asks for KVK number 00000013
- THEN the answer is found, erkenningsnummer 00000053, end date 2028-12-31, and no call leaves the instance
- @e2e exclude covered by `tests/Unit/EventListener/TrainingCompanyLookupRequestedListenerTest.php::testTheSeededMockSourceFindsAListedCompanyByKvkNumber` (phpunit); found, 00000053, 2028-12-31, and the mock source makes no call

#### Scenario: a company the source does not list
- GIVEN the shipped `sbb` source
- WHEN learniq asks for KVK number 00000020
- THEN the answer is `found: false`
- @e2e exclude covered by `tests/Unit/EventListener/TrainingCompanyLookupRequestedListenerTest.php::testAnUnlistedCompanyIsNotFound` (phpunit); found false

### Requirement: A missing or disabled source is a named refusal (REQ-TCL-002)

When no `sbb` source exists the event MUST be refused with `source-not-available`; a switched-off source with `source-disabled`; an unknown source name with `unknown-source`; an empty number with `invalid-request`; a source that does not answer with `source-unavailable`. The listener MUST NOT throw to the caller and MUST NOT log the number asked for.

#### Scenario: the administrator switched the source off
- GIVEN the `sbb` source with isEnabled false
- WHEN learniq asks for any number
- THEN the event is refused with `source-disabled`, and learniq records the check as pending
- @e2e exclude covered by `tests/Unit/EventListener/TrainingCompanyLookupRequestedListenerTest.php::testMissingDisabledUnknownAndEmptyAreNamedRefusals` (phpunit); refused with source-disabled and a reason, no answer (learniq's pending record is learniq's side)
