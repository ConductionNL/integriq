---
status: done
---

# ori-public-serving Specification

## Purpose

integriq serves the public ORI 1.4 API (`/api/ori/v1/*`) on decidesk's
behalf: 10 anonymous, read-only Endpoint configurations that read decidesk's
OpenRegister data and project it into ORI/Popolo JSON-LD, reproducing
decidesk's current `OriController`/`OriSerializer` observable behaviour as
declarative configuration rather than a bespoke controller. decidesk retains
ownership of the underlying data and of the configuration content; this
capability describes the serving contract integriq fulfils.

## Requirements

### Requirement: Anonymous ORI resource dispatch (REQ-ORIPUB-001)

The system MUST serve `GET /api/ori/v1/{resource}` and
`GET /api/ori/v1/{resource}/{id}` for each of the 10 ORI resources
(`organizations`, `persons`, `memberships`, `events`, `agendaitems`,
`motions`, `amendments`, `voteevents`, `votes`, `reports`, `publications`) as
integriq Endpoint configurations carrying no `authentication` rule, so
the requests are dispatched without any authentication check, matching
decidesk's current `#[PublicPage]` posture.

#### Scenario: An anonymous caller reads the events list without credentials

- **GIVEN** no `Authorization` header or Nextcloud session on the request
- **WHEN** an anonymous caller sends `GET /api/ori/v1/events`
- **THEN** the request is dispatched and a 200 response is returned
- **AND** no authentication challenge (401) is issued
- @e2e exclude covered by `tests/Unit/Service/OriPublicEndpointsTest.php::testElevenAnonymousEndpointsCarryOriControllersFilters` (phpunit; the events endpoint carries only mapping rules, no authentication rule, so no challenge is issued) and `tests/Unit/Service/OriPublicEndpointsTest.php::testTheEventsListReachesDecidiqsMeetingsAndOnlyPublishedOnes` (phpunit; the list is dispatched to decidiq's meetings and answers 200)

#### Scenario: Unknown resource slug returns 404

- **GIVEN** a request to `GET /api/ori/v1/not-a-real-resource`
- **WHEN** the path/method is resolved against the registered Endpoints
- **THEN** the response is HTTP 404 (no matching Endpoint), matching
  `endpoint-runtime` REQ-EP-001's generic "no matching endpoint" behaviour
- @e2e exclude covered by `tests/Unit/Controller/EndpointsControllerHandlePathTest.php::testAnUnknownOriResourceSlugAnswers404` (phpunit); the GET on an unknown ORI slug finds no endpoint and answers the generic 404 problem, nothing is served

### Requirement: Fixed per-resource filter injection (REQ-ORIPUB-002)

The system MUST apply each resource's fixed filter set (lifecycle gate for
lifecycle-bearing resources, `isPublished`+`decisionType` for the
`decision`-schema resources `motions`/`amendments`, no filter for the
lifecycle-free `persons`/`memberships` resources, RBAC-only for
`publications`) to every list request for that resource, regardless of any
filter supplied by the caller, so that unpublished/draft/wrongly-typed
objects never appear in a collection response.

#### Scenario: Draft meetings are excluded from the events list

- **GIVEN** decidesk holds both `published` and `draft` `Meeting` objects
- **WHEN** an anonymous caller requests `GET /api/ori/v1/events`
- **THEN** only `published` meetings appear in `items`
- @e2e exclude covered by `tests/Unit/Service/OriPublicEndpointsTest.php::testTheEventsListReachesDecidiqsMeetingsAndOnlyPublishedOnes` and `tests/Unit/Service/OriPublicEndpointsTest.php::testElevenAnonymousEndpointsCarryOriControllersFilters` (phpunit); the events endpoint's fixed filter lifecycle published wins over a caller asking for drafts, so only published meetings are read

#### Scenario: motions and amendments are discriminated by decisionType on list

- **GIVEN** decidesk holds `Decision` objects with `decisionType: motion` and
  `decisionType: amendment`
- **WHEN** an anonymous caller requests `GET /api/ori/v1/motions`
- **THEN** only `decisionType: motion` objects with `isPublished: public`
  appear in `items`
- **AND** a request to `GET /api/ori/v1/amendments` returns only
  `decisionType: amendment` objects under the same `isPublished` gate
- @e2e exclude covered by `tests/Unit/Service/OriPublicEndpointsTest.php::testElevenAnonymousEndpointsCarryOriControllersFilters` (phpunit); the motions endpoint is fixed to isPublished public and decisionType motion, the amendments endpoint to isPublished public and decisionType amendment, and fixed filters win over the caller's

### Requirement: Field projection to ORI/Popolo JSON-LD shape (REQ-ORIPUB-003)

The system MUST project each returned object's fields onto the ORI vocabulary
(`name`, `start_date`, `end_date`, `location`, `status`, `classification`,
`text`, `email` as its scenario limits it, and the `publications`-specific
field set), using the first present source property per target key, and MUST wrap
responses in the ORI envelope its scenario shows, not integriq's default
`{count, results, next, previous}` pagination envelope.

#### Scenario: title maps to name when name is absent

- **GIVEN** a `Meeting` object with `title: "Raadsvergadering"` and no `name`
  property
- **WHEN** the event is projected
- **THEN** the output carries `"name": "Raadsvergadering"`
- **AND** the first-present-source rule matches `OriSerializer::FIELD_RULES`/`PAYLOAD_FIELD_RULES` semantics
- @e2e exclude covered by `tests/Unit/Service/OriPublicEndpointsTest.php::testAListAnswersInTheOriShape` (phpunit); backend behaviour with no browser surface

#### Scenario: email is present only for Organization/Person types

- **GIVEN** a `GovernanceBody` object (`@type: Organization`) and a `Meeting`
  object (`@type: Event`), both carrying an `email` source field
- **WHEN** each is projected
- **THEN** the `Organization` output carries `email`
- **AND** the `Event` output does not carry `email`: `email` is projected for `Organization`/`Person`-typed resources only
- @e2e exclude covered by `tests/Unit/Service/OriPublicEndpointsTest.php::testOnlyOrganizationsCarryAnEmail` (phpunit); through the shipped after-rules an organisation keeps its email and an events (@type Event) item drops it; a person drops it too, as decidiq's OriController publishes no person email

#### Scenario: Collection envelope shape matches ORI, not the default pagination envelope

- **GIVEN** a list request that would normally return
  `{count, results, next, previous}`
- **WHEN** it is served through an ORI Endpoint
- **THEN** the response is `{"@context": "https://argu.co/ns/core", "@type": "<resource type>", "count": <n>, "items": [...]}`
- **AND** a single-item response is `{"@context", "@type", ...fields}`
- @e2e exclude covered by `tests/Unit/Service/OriPublicEndpointsTest.php::testAListAnswersInTheOriShape` and `tests/Unit/Service/OriPublicEndpointsTest.php::testOneObjectAnswersTheItemWithoutTheListEnvelope` (phpunit); backend behaviour with no browser surface

### Requirement: Single-item 404 non-disclosure across discriminator, lifecycle, and publish-window gates (REQ-ORIPUB-004)

The system MUST return HTTP 404 (never 403, never 200 with the raw object)
for `GET /api/ori/v1/{resource}/{id}` when the object at `{id}` exists but
belongs to the wrong discriminated sub-type for that resource, fails the
resource's lifecycle gate, or (for `publications`) falls outside the
publish/depublish window, so that an anonymous caller cannot distinguish
"exists but hidden" from "does not exist" (design.md Gap 2, closed through
`endpoint-runtime` REQ-EP-010).

#### Scenario: Fetching an amendment via the motions path 404s

- **GIVEN** a `Decision` object with `decisionType: amendment` at id `X`
- **WHEN** a caller requests `GET /api/ori/v1/motions/X`
- **THEN** the response is HTTP 404, not the amendment object
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTest.php::testASingleObjectFailingTheEndpointsFixedFiltersAnswersNotFound` (phpunit); GET motions/obj-1 on an endpoint fixed to decisionType motion, where obj-1 is an amendment, answers 404 not found without naming the amendment

#### Scenario: Fetching a draft meeting by id 404s

- **GIVEN** a `Meeting` object with `lifecycle: draft` at id `Y`
- **WHEN** a caller requests `GET /api/ori/v1/events/Y`
- **THEN** the response is HTTP 404
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTest.php::testADraftAnswersTheSameNotFoundAsAMissingObject` (phpunit); GET meetings/obj-1 on a published-only endpoint, where obj-1 is a draft, answers the same 404 as a missing object

#### Scenario: Fetching a future-dated publication payload by id 404s

- **GIVEN** a `PublicationPayload` object at id `Z` with `publicationDate` in
  the future
- **WHEN** a caller requests `GET /api/ori/v1/publications/Z`
- **THEN** the response is HTTP 404

