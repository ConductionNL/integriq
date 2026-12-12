# A public endpoint on a schema without a read rule is warned

## Why

Reading integriq's `#[PublicPage]` routes for OpenRegister's `rbac-default-authenticated` Task 3 left one case the flip empties by design: an endpoint an administrator published with `isPublic` on a schema that has no read rule. Its anonymous callers read under OpenRegister's default today and read nothing after the flip. Integriq cannot mark someone else's schema public on their behalf, but it can tell the administrator which endpoints are affected before the upgrade, as `ConsumerUserCheck` (REQ-009) does for consumers without a user.

## What changes

A setup check, "Integriq: public endpoints", names each such endpoint and says to give the schema or its register a read rule for the group `public`. It reads the endpoints with the app's authority and resolves each target's schema and register; a target that no longer resolves is skipped (the endpoint answers 404 already).
