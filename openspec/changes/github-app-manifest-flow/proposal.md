# Proposal: one-click "Create GitHub App"

## Why
Ruben, 20 Dec 2026: "people should just press Create app and go". Setting up the GitHub App
connection (REQ-GHA-001..004) is a page of copy-paste: App id, installation id, a `.pem` pasted
into JSON. A hand-made manifest page with `redirect_url: https://cloud.conduction.nl/` lost the
`?code=` because Nextcloud redirects `/` to the default app and drops the query string, so the
App was created but its key and webhook secret were never collected.

## What changes
- integriq builds a GitHub App manifest from the consumers it knows (issue sync: Issues
  read & write, Metadata read; events issues, issue_comment, label) and posts it to GitHub with
  a one-hour nonce bound to the administrator who started it.
- Every URL GitHub sends the browser to is an absolute integriq route
  (`IURLGenerator::linkToRouteAbsolute`), never the instance root.
- The callback exchanges the code, stores the key, webhook secret and client secret straight in
  the OpenRegister credential broker and sends the administrator on to install the App; the setup
  callback records the installation id and runs the connection test.
- An instance URL that GitHub cannot reach (localhost, a private address, `.local`) creates the
  App with its webhook switched off and says so.
- A manual fallback ("I already have an App") stores App id, installation id and a `.pem` upload.

## Impact
New routes under `/api/github-app/manifest*` and `/api/github-app/connection*`, all admin-only.
No change to how consumers read the connection.
