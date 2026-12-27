---
kind: code
depends_on: []
---

# Proposal: class-roster-vendor-sources

## Summary

A school whose student administration serves no OneRoster endpoint still wants
learniq's class lists to follow it. This change lets a `class-roster` import job
read its classes from Magister's or Somtoday's own API, and lets the job run
every day on its own instead of once per request.

## Why

Story ConductionNL/integriq#5343, moved out of the OneRoster change
(integriq#5164, task 3b). Ruben decided on 27 Dec 2026: build both vendor sources
from their published API documentation with recorded fixtures, untested against
a live tenant, and include the recurring run.

## What changes

- A `class-roster` import job may carry `recurrence: daily` in its scope. Integriq
  then stores it as a job that keeps running (`singleRun` false, `interval`
  86,400 seconds), and a finished run does not stop the next one. Any other
  recurrence, or a recurrence on another target, is refused with
  `recurrence-unsupported`.
- Not yet: a Magister or Somtoday source. Neither vendor publishes the API a
  class-roster read needs (classes and their members for a partner); the only
  public descriptions are unofficial, reverse-engineered docs of the pupil-facing
  apps. The readers are added to this change once the story's question on which
  API to build against is decided.

## Out of scope

- Onboarding a school with Magister or Somtoday: each vendor grants API access
  only after the institution onboards the connector. The readers are built and
  tested against recorded fixtures of the published documentation.
- Changes in learniq: learniq opts in by adding `recurrence: daily` to the scope
  of the class-roster job it already requests.

## Impact

- New `ExchangeRecurrence` in `lib/Service/Exchange/`; `ExchangeJobService`
  (validation and job fields) and `ExchangeRunRules::notQueued()`.
- Later in this change: Magister and Somtoday class-roster readers next to
  `OneRosterClassRosterRead`.
