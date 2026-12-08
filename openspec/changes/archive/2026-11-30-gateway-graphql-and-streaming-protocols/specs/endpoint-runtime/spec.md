## Purpose

GraphQL traffic is governed per operation, and WebSocket, gRPC and MQTT connections are allowed or refused by integriq while the web server or broker carries them. Rows `integriq:gw-graphql` and `integriq:gw-protocols`.

## ADDED Requirements

### Requirement: A GraphQL API is proxied with operation-aware policies (REQ-GQLP-001)

Integriq MUST offer an endpoint `targetType` of `graphql` that forwards GraphQL over HTTP to a source. It MUST parse the request to find the operation type and name, MUST refuse an operation outside a configured allowlist or deeper than a configured depth before calling the source, MUST apply per-operation rate limits per consumer, and MUST record the operation in the call log.

#### Scenario: an unlisted operation never reaches the source
- GIVEN a `graphql` endpoint that allows only `zaakDetails` and `zakenLijst`
- WHEN a consumer sends a mutation named `verwijderZaak`
- THEN the answer is 403 with a GraphQL error, and the source receives nothing
- @e2e exclude protocol handling; covered by PHPUnit

#### Scenario: an administrator finds the slow operation
- GIVEN calls of two operations through one endpoint
- WHEN the administrator filters the call log by operation `zakenLijst`
- THEN only those calls are listed with their durations
- e2e: `tests/e2e/graphql-call-log.spec.ts`

### Requirement: A web server or broker asks integriq who may connect (REQ-GQLP-002)

Integriq MUST serve a connection authorization route that a web server or MQTT broker calls before it opens a WebSocket, gRPC or MQTT connection. The route MUST accept only calls carrying the configured server secret, MUST resolve the client's credential to a consumer, MUST check the scopes of the matching stream endpoint and a connection rate limit, MUST log the connection, and MUST answer 200 with the consumer id or refuse with 401 or 429.

#### Scenario: a WebSocket client without a key is refused
- GIVEN nginx configured with the documented `auth_request` to integriq and a stream endpoint `ws/meldingen`
- WHEN one client connects with a valid key and another without
- THEN only the first connection opens, and the call log shows one allowed and one refused connection
- @e2e exclude needs a real web server; walked once against nginx in the dev compose

#### Scenario: an MQTT subscription is checked by its filter
- GIVEN an MQTT stream endpoint on `meldingen/#` and Mosquitto asking integriq through mosquitto-go-auth
- WHEN a client subscribes to `meldingen/#` and another to `elders/#`
- THEN the first subscription is admitted, because every topic its filter names is covered by the endpoint's filter, and the second is refused
- @e2e exclude needs a real MQTT broker; walked once against Mosquitto in the dev compose

### Requirement: WebSocket, gRPC and MQTT traffic reaches the upstream through a documented server (REQ-GQLP-003)

Integriq MUST ship a tested web server configuration for WebSocket and gRPC and a tested broker configuration for MQTT. Each configuration MUST carry the traffic between the client and the upstream service, and MUST ask integriq's connection authorization route before it opens a connection. Integriq MUST NOT hold the long-lived connection itself.

#### Scenario: a gRPC call passes to the upstream
- GIVEN the documented nginx configuration and a stream endpoint for a gRPC service
- WHEN a consumer with a valid key calls a method of that service
- THEN the call reaches the upstream service and the answer returns to the consumer
- AND the call log shows the allowed connection
- @e2e exclude needs a real web server; walked once against nginx in the dev compose

#### Scenario: an MQTT client publishes through the broker
- GIVEN the documented Mosquitto configuration and a stream endpoint for a topic
- WHEN a consumer with a valid key publishes on that topic
- THEN a subscriber on the upstream side receives the message
- AND a client without a key cannot connect to the broker
- @e2e exclude needs a real broker; walked once against Mosquitto in the dev compose

