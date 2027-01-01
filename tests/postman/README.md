
## Authentication: an app password, not the account password

Every collection signs the admin in with an app password: its first request takes one
from `GET /ocs/v2.php/core/getapppassword` with the account password and keeps it in
`admin_token`, and its last request revokes it. A request sent with the account password
measures Nextcloud's login, not the route: Nextcloud verifies the password hash (twice:
at login and against the user's stored tokens) and opens a new session on every request
that carries no session cookie. Measured 28 Dec 2026 on NC 35 + PG16 (integriq#5783): a
400 from `POST /api/kiss/klantcontacten` took 351 ms with the account password and 78 ms
with an app password, and over a whole run 58% of the time of every request slower than
250 ms was `OC\Security\Hasher::verify`; `integriq-api-create-validation` went from a 652
ms median (52 of 52 over the 300 ms budget) to 75 ms (none over). Each test user that
signs in gets an app password right after it is created. The OCS user and group create
and delete requests keep the account password, which password confirmation requires,
and send no cookies, and `AO.4` keeps it because it tests the gateway's own basic-auth
check.

## integriq-api-read and integriq-api-write-guards (route reach)

These two collections call every `/api` route in `appinfo/routes.php` (358 of 358)
plus the non-page routes outside `/api` (`.well-known`, the ZGW catalogi and
klantinteracties APIs, short links, unsubscribe, the Outlook manifest); the SPA page
routes are left out. Measured 7 Dec 2026 on a clean NC34 + PG16 with openregister
main, seeded by `SEED_SCOPE=register tests/e2e/ci-seed.sh`. `00 setup` creates the
non-admin user `newman-reach-user` and an app password per user; `99 teardown`
revokes them. Per route:

- **read (GET)**: the admin answer (status and body shape; a made-up id gives the
  404/400 error path), an anonymous call that must be refused (401/403) and return
  no data (public routes assert their anonymous answer), and the non-admin answer
  (403 where admin-only).
- **write (POST, PUT, PATCH, DELETE, OPTIONS)**: an anonymous call with an empty
  body that must be refused, or the public route's 400/404/503 (the inbound
  webhooks answer 503 while their source is not configured); a non-admin call with
  an empty body (403, or its 400/404); and, where the route takes an id, the admin
  call with a made-up id asserting the error path (made twice, same answer). A
  write without an id is never called as admin, and a write that succeeded when
  probed is left out.

Regenerate both from a probe of a live instance rather than editing them by hand.

### Bugs found and fixed (7 Dec 2026)

The 12 admin calls that answered 500/502 to a made-up id now answer 404 and are
in the collections: `ApiContractMiddleware::afterException` answers an unknown
OpenRegister object (`DoesNotExistException`) on the API with a 404 problem
response instead of Nextcloud's HTML 500 page; the catch-alls in the document
generation and Open Formulieren controllers let it through instead of turning it
into a 500/502; an unknown PSD2 connection is a missing record (404), not an
aggregator failure (502). No call in `integriq-api-read` or
`integriq-api-write-guards` answers 500 on a clean instance.

For a made-up id, `PUT /api/events/subscriptions/{subscriptionId}` upserted a new
subscription past `subscribe()`'s checks, the `DELETE` on the same path then answered 200,
and `POST /api/outbound/messages/{id}/retry` answered 200 with a failed item. All three now
answer 404 and their admin calls are in `integriq-api-write-guards` (the DELETE runs after the
PUT, so it also proves the PUT created nothing). `POST /api/configurations/{id}/export` still
answers 200 with empty components: a configuration id is a tag on the components, not a
record, so an unused tag is an empty configuration, not a missing one.

## integriq-scim-paging (#2116)

Pages the SCIM list routes the way a real client does. Setup seeds five accounts over the
provisioning API, creates a consumer with the `scim` scope and issues it an API key. It then
asks `count=0` for the real `totalResults` and reads `/Users` two at a time with `startIndex`
until that total is read, asserting every account comes back exactly once and a
`startIndex` past the end answers an empty page. It also checks a filtered count probe,
`/Groups` paging, `attributes` / `excludedAttributes`, the 400 `invalidValue` for a
non-numeric `count`, and the three discovery routes with and without a credential.
Teardown deletes the consumer and the accounts.

Measured 9 Dec 2026 on NC 34.0.6 + PostgreSQL 16 with openregister main: 33 requests,
75 assertions, 0 failed. With `requestedStartIndex()` patched to answer 1 (the bug #2116
started from) the same run fails 15 assertions, so the regression cannot come back silently.

`MAX_PAGE_SIZE` (200) stays: with paging it bounds one page, not the estate, and
`/ServiceProviderConfig` advertises it as `filter.maxResults`.

## integriq-api-route-gaps

This collection covers routes that the reach collections could not reach, because their made-up parameters fail the route requirements (`[a-z]+` providers, `zgw-[a-z]+` slugs), or never called:

- **SCIM discovery** (`ServiceProviderConfig`, `ResourceTypes`, `Schemas`) with a consumer key. It is refused with a wrong key, with a Nextcloud login and anonymously.
- **Office intake**: no file gives 400, and a user without the grant gets 403.
- **The public SMS status callback**: a provider without a connection answers 503.
- **The IdP broker** start and callbacks: without a broker session or signed state they answer a 400 refusal page and do not redirect.
- **Served endpoints**: the PUT, PATCH and DELETE verbs.
- **The PDOK lookup by query**: a missing query gives 400, and a non-admin gets 403.
- **The ZGW set install**: an unpackaged set is refused, a non-admin gets 403 and anonymous gets 401.

The collection seeds its own user, consumer and key. Teardown removes them and checks that the key stops working.

## integriq-api-parameter-range

An int `limit` outside 1..500 (Nextcloud's dispatcher range check) answers 400
problem-details JSON `{"error": "parameter_out_of_range", "parameter", "value", "min", "max"}`
since #4692, never the HTML 500 page. Asserted on every integriq action that takes one:
`/api/outbound/opt-outs` and `/api/outbound/opt-out-log` (admin: non-admin 403 before
the range), `/api/logs` and `/api/execution-traces` (action rule: the range is checked
first, then non-admin 403) and the public product channel pull (unknown channel 404,
the range checked before the lookup). Bounds 1 and 500, 0/501/1000/-5/abc, success
bodies, non-admin and anonymous. Seeds its own user and removes it. With the
middleware unregistered 36 of 83 assertions fail. Generated by `gen_iq_range.py`
(cov tools on the state branch).

## integriq-api-create-validation

The reach collections never call a write without an id as admin. This one does, with an
empty JSON body, on the 37 POST collection routes that validate their input (payments,
NotifyNL, KISS, iWMO/iJW, ROD, Verzuimloket, OSO, UWLR/Edu-V, StUF-ZKN outbound, FSC,
ZGW translate, PSD2, Notificaties, job schedule preview, mappings, event subscriptions,
OpenAPI import, SharePoint intake, connections probe, configuration import, environments,
promotions, expression sources, mapping lookups, the intake rules, OAuth token). Each must
answer its own 400/422 problem-details JSON: status, title and the exact `detail` naming
what is missing, never a 200 that acted on nothing or the HTML 500 page. Left out: the
inbound webhooks (503 until their register is seeded), routes that change state when
called, and routes Nextcloud's dispatcher refuses before the controller runs.

A second folder goes past the empty body on two side-effect-free routes. The job schedule
preview: weekdays at 07:00 Amsterdam and the `calendar` alias for Saturday 23:30 UTC each
answer five future run times, ascending, on the asked weekdays at the asked local time; a
string, weekday 9, 25:00, an unknown time zone and an unknown `dayOfMonth` each answer 400
naming the field. The disappearance policy check: the four accepted values are echoed as
valid, no policy is the default `delete`, and `mark-ended`, `keep_and_flag` and `bogus`
answer 400 with the key and the accepted list, never read as the default.

Measured 13 Dec 2026 on NC 34 + openregister main: 52 requests, 144 assertions, 0 failed,
twice in a row. Mutations: dropping the required-field check in `KissController` or the
schedule check in `JobsController::schedulePreview` fails 3 assertions each; reading an
unknown policy as `delete` fails 9; dropping the weekday filter in `JobCalendarSchedule`
fails 1. Admin only;
non-admin and anonymous refusals of the same routes are in `integriq-api-write-guards`.
Generated by `gen_iq_create.py` (cov tools on the state branch) from a probe of a live
instance.

## integriq-jira-tempo-flows and integriq-github-issues-flows (configuration packages)

These two collections run the configuration packages as flows: `configurations/atlassian-jira-tempo` against `tests/mocks/atlassian/server.py` and `configurations/github-issues` against `tests/mocks/github/server.py`. Each imports its package through `POST /api/configurations/import`, sets synthetic values in the settings mapping, points the sources at the mock and runs the poll flow three times:

- **dry run**: the run is a dry run, it reports what it would create, no object exists afterwards and the mock received only reads;
- **real run**: the objects appear under the uuids the Python importer gave them (`tests/Unit/Service/JiraTempoSync/fixtures/convergence-ids.json`), with relations, notes, time entries and the merged leave request;
- **second run**: nothing is created or updated.

They need OpenRegister with the flow engine's sync readiness (dry run that reads, object-write outcomes, notes, follows, aggregate) and dossiq and humaniq installed. Start the mock where Nextcloud can reach it and pass its address; without `atlassian_mock_url` or `github_mock_url` the run stops after its first request:

```bash
PORT=18091 python3 tests/mocks/atlassian/server.py &
newman run tests/postman/integriq-jira-tempo-flows.postman_collection.json \
  -e tests/postman/integriq.postman_environment.json --env-var atlassian_mock_url=http://<host>:18091
```

The collections are generated from the packages; regenerate them when a package changes rather than editing them by hand.

On a bare Nextcloud the GitHub collection also needs: PostgreSQL (the flow engine locks rows with `FOR UPDATE`, which SQLite refuses), `allow_local_remote_servers` on, and the mock's host in integriq's egress allow-list (`occ config:app:set integriq egress_allowed_hosts --value=127.0.0.1`). The package import lands its flows as drafts, so the setup publishes the flows the poll calls (G.4a0-G.4d; G.4a0 publishes `github-issue-planning`, which `github-issue-inbound` calls as a sub-flow); a second run finds them published already. The dry run (G.20) is a stored test run (`POST /api/flow-runs/test` with `dryRun: true`), not the `dry-run` preview route: the preview drops the outcomes of the sub-flow inside the `pages` loop, so it would report zero cases. Section 4 (S.50-S.57) covers a story: the mock's `POST /__stories` adds an epic and its story, and the collection checks the story's case (tags, sections, task list, parent case) and that a tick on GitHub reaches it. S.58-S.67 cover the status labels both ways: G.5a picks three open statuses of the case type and G.7 maps `status:ready`, `status:draft` and `status:in-review` to them in `labelStatuses` and `statusLabels`; setting the case to the draft status in dossiq gives the issue `status:draft` instead of `status:ready`, a task ticked in dossiq is ticked in the issue body, and the label changed to `status:in-review` on GitHub moves the case status without a write back. Every status move goes forward through the case type, because its lifecycle refuses a step back (a PATCH to an earlier status answers 422, the poll reports `no_edge_to_status`). The mock applies a `PATCH` to its issue and logs its JSON body, so the collection reads what was written. G.4e switches `github-case-outbound` on: the package lands its object-triggered flows switched off, and an update event only starts an enabled flow. G.4a1 sets the imported draft of `github-case-outbound` to `executionMode: sync` before it is published, on the test instance only: a sync flow runs inside the update that triggers it, so S.60 and S.63 read the write on the mock without waiting for the background worker. The package itself stays asynchronous, because the outbound flow calls GitHub. Section 5 (N.70-N.73) covers notes: G.4b1 and G.4f set `github-note-outbound` to sync and switch it on the same way, a public note added to the story's case in dossiq becomes one comment on its issue with the note's text, and an internal note writes nothing to GitHub. N.74-N.81 cover the third direction, no echo: N.74 stores the webhook secret as the credential `github-issues-webhook-secret`, G.4g switches `github-webhook` on (the package lands it off, and a disabled flow answers 404), N.75 reads the trigger's address token from the published flow, and two `issue_comment` deliveries are posted to `/api/flows/hooks/{token}`, each signed the way GitHub signs it (`X-Hub-Signature-256`, HMAC-SHA256 of the body). A comment by a person lands on the story's case as an internal note and nothing goes back to GitHub (N.76-N.78); a comment by the app's own bot (`botLogins`) files no note and writes nothing (N.79-N.81). The flow takes the case from the trigger's item and the text from the run context's `message`, which OpenRegister's `object.noteAdded` trigger carries. Cases sit on an archival schema, so the teardown cannot delete them: run the collection on a fresh instance, because a second run finds the cases of the first and its dry run reports no new ones.
