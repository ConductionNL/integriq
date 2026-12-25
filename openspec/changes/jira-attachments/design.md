# Design: jira-attachments

## What the engine already offers

- `openconnector.fetch-file` runs one `fetch_file` rule per item, through `SynchronizationService`. A raw binary response (no `contentPath` or `filenamePath`) is streamed into a `php://temp` stream and handed to OpenRegister's `FileService` as a stream (spec `synchronization-files`, first requirement). This meets the 512 MB scenario without new code.
- Concurrency and an in-flight byte budget are set per source in `source.configuration` (`resolveFetchConcurrency`).
- A fetch is fire-and-forget: a green step means the fetch was dispatched, not that the file is present (`FetchFileNode` header). The reconcile pass therefore checks for the file, not for a green run.

## Decisions

### D1. One attachment per fetch, never the multi-file path

A `fetch_file` endpoint that is a list goes through `processMultipleFilesWithCleanup`, which deletes every file of the object whose name is not in the list (`cleanupOrphanedFiles`). A case also holds files that people added in dossiq, so that path would delete their work. The sub-flow explodes the attachments and passes one endpoint per item, which takes the single-file path (`fetchFileSafely`) and never cleans up.

### D2. Stored once, decided by a tag

Each stored file carries the tag `jira-attachment:<attachment id>`. The sub-flow leaves out an attachment whose tag is already on a file of the case, so a second sync downloads nothing. The rule's `tags` carry the id; the author and created date go in tags as well (`jira-author:<accountId>`, `jira-created:<date>`), because a file has no other metadata slot the rule can write.

Open point for the build: no flow node is documented to list an object's files. `object-read` returns the object array, whose `@self` carries `files` (`ObjectEntity::ownershipArray`), but whether that list holds the files' tags has to be checked on a running stack first. If it does, a filter on the exploded attachments against `@self.files` is enough. If it does not, the build either asks OpenRegister for that (a small OpenRegister story, outside this change) or records the stored attachment ids on the `jira-issues` synchronization contract.

### D3. The endpoint

The attachment's `content` field is an absolute URL on the Jira site (`/rest/api/3/attachment/content/<id>`). The rule takes the path relative to the `jira-cloud` source so the source's credentials apply; Jira answers with a redirect to its media host and a `Content-Disposition` file name, which the streaming path reads.

### D4. Inline media

`[media:<id>]` was what the text converter wrote for a media node in a comment: the id is the Jira media id, not the attachment id, and the attachment API does not return media ids, so the id cannot be joined to an attachment. The description already went through the markdown converter, which writes `[attachment: <name>]` from the media's alt text. Jira writes the attachment's file name as that alt text, and the file is stored with its case under that same name (`jira-attachment-file` uses `attachment.filename`). So the text converter now writes `[attachment: <name>]` as well, for `media` and `mediaInline`, and both a description and a note name the stored file of the case instead of a Jira id. A media node without alt text falls back to its id, then its url, exactly as in the markdown converter, so a gap stays visible rather than silently dropped.

### D5. Volume first

Task 1 measures the attachment count and size per project over the `jira-cloud` source before the backfill runs, and reports it on the story, so the cloud disk can be checked first.
