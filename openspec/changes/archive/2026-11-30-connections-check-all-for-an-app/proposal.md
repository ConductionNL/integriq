---
kind: code
depends_on: []
---

# Proposal: connections-check-all-for-an-app

## Summary

An app's settings page lists its connections from integriq's registry (stackiq's Integrations card on the Exchange tab, board SkSettingsExchange). The board draws an "Alles controleren" (Check all) button beside Add integration. Integriq only probes linked sources from the hourly health job, at most 25 per run, oldest first, so an administrator who just fixed a source waits up to an hour to see it work. This change lets an administrator probe one app's linked connections now.

## What changes

- `ConnectionProbeService::probeApp(app)` probes the linked, switched-on connections of one app at once (at most 25), then re-resolves the app's rows without a stamp, so rows without a source pick up a changed setting too. It writes `lastProbe` and the resolved status exactly as the health job does.
- `POST /api/connections/probe` with `app` runs it for an administrator and answers `{app, probed}`; a missing app is refused with 400.

## Not in this change

- Probing connections without a linked source: there is nothing to call. Their status stays what the declaration and the app's reports say.
- A button on integriq's own Connections page; the apps call the route from their settings pages.
