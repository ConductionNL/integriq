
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

### Bugs found (left out until fixed)

| Route | Answer to a made-up id | Caller |
|---|---|---|
| `GET /api/dso/verzoeken/{id}` | 500 | admin |
| `GET /api/notifynl/messages/{id}` | 500 | admin |
| `GET /api/open-formulieren/submissions/{id}` | 500 | admin |
| `GET /api/document-generation/sources/{sourceId}/templates` | 500 | admin |
| `GET /api/sources/{id}/database/schema` | 500 | admin |
| `POST /api/dso/verzoeken/{id}/status` | 500 | admin |
| `POST /api/outbound/messages/{id}/withdraw` | 500 | admin |
| `POST /api/open-formulieren/submissions/{id}/handoff` | 502 | admin |
| `POST /api/psd2/connections/{connectionId}/accounts` | 502 | admin |
| `POST /api/document-generation/sources/{sourceId}/activate` | 500 | admin |
| `POST /api/sources/{id}/database/statements/{name}/test` | 500 | admin |
| `POST /api/products/{productId}/design-check` | 500 | admin |

Also: for a made-up id, `PUT /api/events/subscriptions/{subscriptionId}`,
`DELETE` on the same path, `POST /api/outbound/messages/{id}/retry` and
`POST /api/configurations/{id}/export` answer 200 instead of 404 (the PUT
upserts; the DELETE then answers 404 on a second call). They are left out.
