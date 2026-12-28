# Design: jira-attachments

## What the engine already offers

- `openconnector.fetch-file` runs one `fetch_file` rule per item, through `SynchronizationService`. A raw binary response (no `contentPath` or `filenamePath`) is streamed into a `php://temp` stream and handed to OpenRegister's `FileService` as a stream (spec `synchronization-files`, first requirement). This meets the 512 MB scenario without new code.
- Concurrency and an in-flight byte budget are set per source in `source.configuration` (`resolveFetchConcurrency`).
- A fetch is fire-and-forget: a green step means the fetch was dispatched, not that the file is present (`FetchFileNode` header). The reconcile pass therefore checks for the file, not for a green run.

## Decisions

### D1. One attachment per fetch, never the multi-file path

A `fetch_file` endpoint that is a list goes through `processMultipleFilesWithCleanup`, which deletes every file of the object whose name is not in the list (`cleanupOrphanedFiles`). A case also holds files that people added in dossiq, so that path would delete their work. The sub-flow explodes the attachments and passes one endpoint per item, which takes the single-file path (`fetchFileSafely`) and never cleans up.

### D2. Stored once, decided by a contract

The Jira attachment id is an external id, and Conduction core objects hold none: it belongs on the integriq contract, not on the case or its file. So every attachment gets a contract on the `jira-attachments` synchronization, matched by the attachment id. `contract-commit` writes the case uuid as `targetId`, the file name as `originKey`, the Jira address as `originUrl` and who added it when as `note` (mapping `jira-attachment-contract`). The file itself carries its Jira file name and the plain tag `jira-attachment`, nothing else.

The origin hash is taken over the attachment id alone (a Jira attachment never changes), so a committed contract decides `skip` on every later sync and the attachment is not fetched again. Reading `@self.files` of the case, the earlier plan, is no longer needed.

A `fetch_file` rule swallows a file's failure so its siblings go on, so a green fetch step does not prove a file arrived. The fetch step therefore sets `requireSaved`: it reads the service's file tally around each fetch and fails the item when no file was saved. `contract-commit` then records that error on the contract (`lastError`) instead of committing it, and the next sync fetches the attachment again. `requireSaved` needs a source that fetches inline; `jira-cloud` sets no `fileFetchMode`, so it does.

### D3. The endpoint

The attachment's `content` field is an absolute URL on the Jira site (`/rest/api/3/attachment/content/<id>`). The rule takes the path relative to the `jira-cloud` source so the source's credentials apply; Jira answers with a redirect to its media host and a `Content-Disposition` file name, which the streaming path reads.

### D4. Inline media

`[media:<id>]` was what the text converter wrote for a media node in a comment: the id is the Jira media id, not the attachment id, and the attachment API does not return media ids, so the id cannot be joined to an attachment. The description already went through the markdown converter, which writes `[attachment: <name>]` from the media's alt text. Jira writes the attachment's file name as that alt text, and the file is stored with its case under that same name (`jira-attachment-file` uses `attachment.filename`). So the text converter now writes `[attachment: <name>]` as well, for `media` and `mediaInline`, and both a description and a note name the stored file of the case instead of a Jira id. A media node without alt text falls back to its id, then its url, exactly as in the markdown converter, so a gap stays visible rather than silently dropped.

### D5. Volume first

Task 1 measures the attachment count and size per project over the `jira-cloud` source before the backfill runs, and reports it on the story, so the cloud disk can be checked first.
<<<<<<< HEAD

### D6. The backfill reads the attachment issues, not the cases

The backfill (`jira-attachments-backfill`, run by hand) reads the `jira-attachments` synchronization, which asks Jira only for the issues that have attachments, with only their attachments and restrictions. Reading the cases instead would ask Jira once per case, also for the many cases without attachments. Each issue gets its case uuid from `jira-issue-facts`, the same deterministic uuid the upsert writes, so no lookup table is needed. A restricted issue is skipped as the upsert skips it, and so is an issue whose case was never written, so no file is fetched for a case that does not exist. The rest go to `jira-issue-attachments`, which skips every attachment with a committed contract; that makes a replayed slice and a second backfill fetch nothing. The read runs in slices of at most 10 pages or 600 seconds, as the issue poll does, so a run of any size holds one page at a time.
=======
>>>>>>> origin/main
