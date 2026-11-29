# klantcontacten-served

## Why

pipelinq's capability row `gov-klantinteracties` promises that stored contact
moments can be read in the VNG Klantinteracties format. Integriq ships the
Klantinteracties dialect as a configuration set (`configuration/vng-klantinteracties.oas.json`),
but nothing imports it, and its list endpoint targets every pipelinq ticket
instead of only the contact moments. So no instance answers `GET klantcontacten`.

Decided 28 Nov 2026 (coordinator, delegated by Ruben; pipelinq
specify-capability-rows 15.1): integriq serves `GET klantcontacten`, mapped from
pipelinq's contact moments through an in-process seam next to its existing KISS
push. pipelinq keeps the mapping and adds no PHP API surface of its own.

## What changes

- A typed query event `CustomerContactsQueryEvent` (ADR-041): integriq asks, an app
  that holds contact moments answers with klantcontacten and a total. Integriq
  never reads another app's store.
- `GET /klantinteracties/api/v1/klantcontacten` (paged, VNG envelope `count`,
  `next`, `previous`, `results`) and `GET /klantinteracties/api/v1/klantcontacten/{uuid}`.
  Each klantcontact gets its self `url` here.
- The routes need a signed-in Nextcloud account (session or app password).
  The answering app reads with that account's own access checks, so the endpoint
  shows nobody more than the app itself would. A token-based consumer guard, as the
  Objecten facade has, is a later step and is not part of this change.
- Read only: no write route is added.

## Impact

Two new routes, one new event. No schema, migration or setting.
