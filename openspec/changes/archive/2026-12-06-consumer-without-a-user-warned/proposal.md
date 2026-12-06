# A consumer without a user is named to the administrator

## Why

OpenRegister's change `rbac-default-authenticated` makes a schema without its own rule readable by signed-in callers only; its Task 3 (the flip) waits on integriq's self-authenticating endpoints. Measured on development 321feaf: a credentialed call is checked by OpenRegister's AuthorizationService through `OpenRegisterCredentialBridge`, which makes the consumer's user act for the request, and a signed webhook runs as its connection's account and is refused when that account is missing (`WebhookGate`, REQ-CM-020). So the credentialed path reads as nobody only for a consumer without a usable user. 157 of integriq's 214 schemas carry no `authorization`.

## What changes

- A setup check, "Integriq: API consumers", names each such consumer. It warns, it never refuses a call.
- Requirement REQ-009 in `authorization-jwt`.

## Impact

Integriq's consumer half of the migration path before the flip. Not covered: the `#[PublicPage]` routes that answer without any credential (health, metadata, OpenAPI documents, well-known), which have to be read one by one against the unmarked schemas they touch.
