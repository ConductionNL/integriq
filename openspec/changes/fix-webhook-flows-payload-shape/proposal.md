# Webhook flows read the delivery where the trigger puts it

## Why

The live webhook test of 22 Dec 2026 (Jira, Tempo and GitHub through a tunnel to a local Nextcloud) found that none of the shipped webhook flows could handle a real delivery:

1. **The flows read `json.body.*`.** OpenRegister's webhook trigger makes the delivery's JSON the run's item and puts the request (method, path, query, headers, body) at `context.request`. `jira-webhook`, `tempo-webhook`, `github-webhook` and the `github-comment-to-note` mapping read `body.*`, so every route, filter and template saw nothing. GitHub's event name is a header, which is not in the item at all.
2. **Jira events the flow does not handle failed the run.** The Jira webhook subscribes to comments, links and worklogs besides issues. `event-route` only split off `jira:issue_deleted`, so a worklog or link event reached `issue-read` with no issue id, rendered `id = ` and Jira answered 400.
3. **A case's status history was written as a list.** dossiq declares `statusHistory` a string (JSON text), and has since the case schema was written. The package's `jsonToArray` cast made every case write fail validation ("should be type 'string or null' but is 'array'").

## What changes

- `jira-webhook`: routes on `json.webhookEvent` and requires `json.issue.id`. `jira:issue_deleted` marks the case; `jira:issue_created/updated` and `comment_created/updated/deleted` read the issue back and run `jira-issue-upsert`, which files the issue's comments as synced notes keyed by the Jira comment id (so a comment becomes exactly one note). Every other event, and any delivery without an issue id, ends the run without a step. The JQL is `id = {{issue.id}}` and is never sent empty. The delivery's own fields are removed before the upsert.
- `jira-cloud`: the webhook no longer subscribes to `worklog_*`; Tempo's webhook carries worklogs.
- `tempo-webhook`: filters on `json.eventType` and requires `json.payload.tempoWorklogId`; reads `/worklogs/{{payload.tempoWorklogId}}`.
- `github-webhook`: routes on `context.request.headers.x-github-event`; the issue and repository come from the item's root. `github-comment-to-note` reads `comment` and `sender` at the root.
- `jira-issue-to-case`: `statusHistory` is written as JSON text, matching dossiq's schema; no type change on the synced property.
- New package test `WebhookFlowPayloadTest` runs each flow's routing, filter, templates and mappings on deliveries in the vendors' shape (synthetic values).

## Impact

- Installations that imported the package before this change keep the old flows until the package is imported again (the flows import as new versions).
