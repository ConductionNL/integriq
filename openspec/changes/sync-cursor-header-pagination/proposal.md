# A synchronization follows a next-page cursor from a response header

## Why

The synchronization engine pages by page number, offset, a `next` link, a body token or the
`Link` header (`PageNavigation`). OpenBesluitvorming's `/api/export/snapshot` and
`/api/export/changes` give their next position only as the `X-Next-Cursor` header, with
`X-Has-More` saying whether there is one. A run therefore reads one page of a council's
meetings or motions and stops.

## What changes

- A source configuration can name `cursorHeader`, `cursorParameter` and `hasMoreHeader`. When it
  does, `PageNavigation` answers a new mode, `cursorheader`: the next request sends the cursor
  header's value as the `cursorParameter` query parameter, and reading stops when the has-more
  header is false or absent.
- The synchronization stores the last cursor it read, so a run that stopped at `maxPages` or a
  JSONL batch limit resumes from it on the next run.
- The two OpenBesluitvorming export synchronizations in `configurations/decidesk-ris-import/`
  carry the three keys, and the bundle README drops its "Known limit" paragraph.
