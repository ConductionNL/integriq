---
kind: code
depends_on: []
---

# Proposal: sources-sbb-training-company-lookup

## Summary

Integriq answers a sibling app's question "is this company a recognised training company (leerbedrijf), and until when?" from an `sbb` source. The source ships in mock mode with the example training companies, so the check works without an SBB data agreement and nothing leaves the instance.

## Why

learniq's change `workplace-leerbedrijf-check-through-integriq` (merged on learniq `development`) built the learniq half: `IntegriqLeerbedrijfVerification` dispatches `OCA\Integriq\Event\TrainingCompanyLookupRequestedEvent(sourceApp, {source: "sbb", number})` and reads `{found, erkenningNumber, endDate}` or a refusal `{code, reason}` (its design D4). Integriq has no such event and no SBB source, so every learniq check ends `pending` with "integriq has no SBB source configured", and its live task 4.1 (verified, rejected, pending against integriq's SBB source in mock mode) cannot run. Its design names integriq row `con-sbb`.

## What changes

- `OCA\Integriq\Event\TrainingCompanyLookupRequestedEvent`: the typed command (ADR-041), with `answer()`/`refuse()` and `isHandled()`, `getAnswer()`, `getRefusal()` as learniq reads them.
- `TrainingCompanyLookupService` + `TrainingCompanyLookupRequestedListener`: resolve the `sbb` source, read `GET /leerbedrijven` with `kvkNummer` (eight digits) or `erkenningsnummer` through `RegistrySourceGateway` (mock mode answers from the shipped response), and pick the company from the answer's `leerbedrijven` list.
- `lib/Settings/register.d/sbb-training-company-source.json`: the `sbb` source in mock mode.

## Out of scope

The real SBB wire format and credential: an administrator with an SBB data agreement sets the source's location and credential and removes mock mode. Bulk import of the SBB register.
