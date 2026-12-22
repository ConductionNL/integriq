# Tasks

- [x] 1. jira-webhook: route on the delivery's root, comments through the issue read-back, other events end, no empty JQL.
- [x] 2. jira-cloud: drop `worklog_*` from the registration.
- [x] 3. tempo-webhook and github-webhook (header from `context.request`), github-comment-to-note at the root.
- [x] 4. jira-issue-to-case: `statusHistory` as JSON text.
- [x] 5. WebhookFlowPayloadTest on synthetic deliveries; parity tests follow the string shape.
- [x] 6. Live: Jira comment, Tempo worklog and GitHub comment through the tunnel on a local Nextcloud.
