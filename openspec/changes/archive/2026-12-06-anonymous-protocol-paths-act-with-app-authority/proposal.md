# Anonymous protocol paths act with the app's authority

## Why

OpenRegister's change `rbac-default-authenticated` makes a schema without its own authorization rule refuse anonymous callers. Its Task 3 cannot flip until every app's anonymous surfaces are read one by one. Integriq's credentialed calls and signed webhooks already act as a user (REQ-006, REQ-CM-020; consumers without a user are named by REQ-009). This change reads the remaining `#[PublicPage]` routes, the ones that answer with no credential and no Nextcloud user.

Measured on integriq development 8d1b6fc: 40 controllers carry `#[PublicPage]`. Of the 400 OpenRegister calls in `lib/` that run RBAC-checked, three groups are reached from those routes as the anonymous caller on a schema without a rule:

- the ZGW notification callback finds its abonnement (`notificaties_abonnement`);
- the EUDI wallet and consumer endpoints write offers, sessions and status lists (`eudi_credential_offer`, `eudi_issuance_session`, `eudi_status_list`), while the same services already read them with `_rbac: false`;
- a public endpoint finds its API product and its GET endpoints (`api_product`, `endpoint`).

Under the flip each would fail: every notification refused, no credential issued, product headers and call logs silently lost.

## What changes

Those calls pass `_rbac: false` and `_multitenancy: false`, as integriq's other reads of its own configuration already do (`EndpointCacheService`, `DsoConnection`, the EUDI reads). For a signed-in caller nothing changes: these schemas have no rule, so a signed-in caller already reads them before and after the flip.

## Not changed

- An endpoint's own target schema (`targetType: register/schema`): a public endpoint on a schema without a rule goes blank under the flip by design; the operator marks that schema public.
- The other routes: gate-wrapped receivers run as their connection's account; credentialed routes act as the consumer's user; the rest (health, OpenAPI, well-known, IdP metadata and login, LTI, unsubscribe links, payments, sandbox checkout, source-destroyed) read only locked schemas, integriq's own tables, or already pass `_rbac: false`.
