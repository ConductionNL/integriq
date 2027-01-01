# Declarative pages, group 2

## Why

Six pages in integriq are hand-written Vue views registered as `type: "custom"`: the notification subscriptions, the developer portal, the approvals list and detail, the trace detail and the egress destinations. The shared page types now cover them (nextcloud-vue 3820 adds confirm, reason and preview to `api-call` actions), so each becomes manifest config and loses its own header, table and buttons.

## What changes

This change delivers the Approvals pair first. `Approvals` becomes an index page over the approvals endpoint with status quick filters. `ApprovalDetail` becomes a detail page over the approval endpoint with Approve and Reject header actions, an audit facts widget and the existing change set section as a body widget. The two Vue views, their error helper and the specs that mounted them are removed. The other four pages follow in later slices of integriq#5873.

## Impact

`@conduction/nextcloud-vue` moves to 2.313.0-dev.44, the first dev build that carries the endpoint verb actions.
