# Proposal: portable flows in a configuration

Work package 10 of `integrations-as-flow-configuration`. Builds on `source-sync-generics` (#4987), which added flows to the configuration export, and on OpenRegister's `portable-flows` change.

## Problem

- The export picked a configuration's flows by what their nodes reference, and the import matched them by app and name. Neither survives a rename, and a flow that references nothing of the configuration (a helper or a sub-flow) was left out (finding 7).
- `occ integriq:config:*` cannot read or write flows: occ has no user, and a flow is read and written as a user in an organisation (finding 8). Ruben decided (21 Dec 2026) that flows move through the UI and the API, not through occ.
- An import that changed a published flow was refused with `FlowLifecycleRefused` (finding 9).

## Change

- The export asks OpenRegister's FlowPortability for the flows whose `configuration` is the exported configuration, in portable form (uuid, slug, app, configuration, definition). Node references are still written as slugs.
- The import and its preview go through FlowPortability: match by uuid, then app and slug; a new flow arrives as a disabled draft; a changed graph on a published flow becomes a new draft version an administrator publishes. A flow from an older export takes its key as slug and the document's configuration as membership.
- The import preview (screen and API) lists per flow whether it is new, changed, unchanged or failed and which draft version it ends up on; the import answer lists what it did.
- `integriq:config:export` writes no flows and `integriq:config:import` skips them, and both say where flows go instead. Command help and `docs/administrators/configuration-in-git.md` say so.

## Requires

OpenRegister with `OCA\OpenRegister\Service\Flow\FlowPortability` (openregister `portable-flows`). Without it a configuration exports no flows, and an import that carries flows fails loudly.
