# A refused page token resumes the read by date

A body-token source such as Jira stops accepting a `nextPageToken` that was kept for hours between slices and answers 400. The page read failed and the run started over from the beginning (integriq#5501).

The cursor of a read now also carries `resumeFrom`, the highest `cursorField` value read so far. When a page that was read from a token answers 400, the read starts again on a first page whose window begins at `resumeFrom` (the synchronization's `cursorOverlap` applies), without the token.

Out of scope: sources without a `cursorField`, and failures other than a refused token.
