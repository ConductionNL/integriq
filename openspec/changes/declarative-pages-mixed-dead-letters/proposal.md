# The dead letters page is manifest config

The `DeadLetters` page on `/dead-letters` was a routed `type: "custom"` page (`DeadLettersPage`) that switched between two hand-written views. It is now an index page with two tabs, one per queue: the event deliveries read `GET /apps/integriq/api/events/dead-letter`, the synchronization items read `GET /apps/integriq/api/sync-dead-letter`. Both endpoints stay admin only and a refusal shows the tab's `refusedText` in place of the rows.

- Replay and Discard are row actions (`api-call`, confirmed, POST) on the queue's own verb routes. The page reads the tab again afterwards.
- Each tab has its own columns. The event tab opens on the failed and abandoned messages, the sync tab on the failed items.
- `DeadLettersPage.vue`, its `kind: 'page'` registration and its two specs are removed.
- `@conduction/nextcloud-vue` is bumped to `2.313.0-dev.106`, which carries the index tab that reads its own endpoint (ConductionNL/nextcloud-vue#4031).

What the hand-written views offered that this page does not yet: bulk Replay and Discard over a selection, the status, subscription and synchronization filters, the Nextcloud-event switch, and the per-row detail dialog. `EventDeliveriesPage` and `SyncDeadLetterPage` stay in the repository with their modals and tests, so that work can move over in follow-up stories.

Story: ConductionNL/integriq#6272.
