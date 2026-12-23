# Proposal: integriq's flow page on the full canvas

## Why

Ruben approved the redesigned flow boards on 21 December 2026 (design-system PR #1587) to use them in integriq for the Jira and GitHub syncs. @conduction/nextcloud-vue builds them as `CnFlowBoard` `layout: "full"` (nextcloud-vue#3641); OpenRegister switches its own flow page in openregister#16650.

## What changes

1. Page `FlowDetail` in `src/manifest.json`: `config.look: "board"` and `config.layout: "full"`; `listMode`, `testPayload` and the load-bearing `app: "openconnector"` stay. `sidebarComponent: "FlowDetailSidebar"` goes.
2. `src/views/Flow/FlowDetailSidebar.vue` is deleted with its registry entry.

Every place integriq opens a flow already goes through this page: the Flows index (`rowRoute: "FlowDetail"`), the FlowRuns row actions (`/flows/:id?run=`), `runTargets.js` (`{ name: 'FlowDetail' }`) and `actionHandlers.js` (`/flows/:flowId`). So package flows, source webhook flows and run links all open the full canvas with this one change.

## Impact

Needs the nextcloud-vue release with manifest schema 2.255.0; the pin is bumped by the merge train. This PR stays a draft until then.
