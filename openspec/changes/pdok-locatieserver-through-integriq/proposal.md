---
kind: code
depends_on: []
---

# Proposal: pdok-locatieserver-through-integriq

## Summary

Integriq ships a `pdok-locatieserver` source, so dossiq's address search can reach
the PDOK Locatieserver through integriq and hold no connection code of its own.

## Why

Story ConductionNL/dossiq#11321, split from ConductionNL/dossiq#10456. The BRK and
WOZ reads already go through integriq; the address search still carries its own
HTTP client.

## What changes

- The register seeds a public source `pdok-locatieserver` (PDOK Locatieserver
  v3_1, no key, 100 calls per minute).

## Out of scope

- The dossiq side (it calls this source through integriq's CallService and drops
  its HTTP client) is a separate PR in ConductionNL/dossiq.
