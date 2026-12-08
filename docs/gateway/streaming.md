# WebSocket, gRPC and MQTT through integriq

A WebSocket or MQTT connection can stay open for hours, and a gRPC stream needs HTTP/2 end to end. A Nextcloud PHP worker can do neither, so integriq does not carry these connections. A web server or a broker carries them, and before it opens one it asks integriq one question: may this client connect here?

Integriq answers that question at `GET|POST /index.php/apps/integriq/api/gateway/authorize`:

- **200**: the connection opens. The `X-Integriq-Consumer` header carries the consumer's uuid, which the server passes to the upstream service.
- **401**: no key, a wrong key, a consumer the endpoint does not admit, or a path or topic no stream endpoint covers.
- **429**: the consumer went over the endpoint's `connectionRateLimit`. `Retry-After` says when it may try again.

Each answer is written to the call log as one row, with `protocol` and `connectionId`. The one exception is a call with a wrong server secret: that call is not a connection, so integriq logs nothing.

Two ready configurations are in this folder:

| File | Carries |
| --- | --- |
| [`streaming/nginx-websocket-grpc.conf`](streaming/nginx-websocket-grpc.conf) | WebSocket and gRPC via nginx `auth_request`. It also holds the local listener the MQTT broker asks through |
| [`streaming/mosquitto.conf`](streaming/mosquitto.conf) | MQTT via Mosquitto 2 with the mosquitto-go-auth HTTP backend |

## 1. The server secret

Only a server that holds the gateway server secret can ask the route; any other caller gets 401. The secret lives in OpenRegister's credential broker, and integriq's app config holds only its id:

1. In OpenRegister, create a credential with provider `generic-apikey` and scope organisation. Allow the app `integriq`, and set a long random value as the secret, for example from `openssl rand -hex 32`.
2. Point integriq at it:

   ```sh
   occ config:app:set integriq gateway_authorize_credential --value=<credential id>
   occ config:app:set integriq gateway_authorize_organisation --value=<organisation uuid>
   ```

3. Put the same value in place of `CHANGE-ME` in the nginx configuration (it appears in three places).

If no credential is configured, the route refuses every call.

## 2. Describe each route as a stream endpoint

Create an endpoint with `targetType` `stream` for each public path or topic:

| Field | WebSocket | gRPC | MQTT |
| --- | --- | --- | --- |
| `streamProtocol` | `websocket` | `grpc` | `mqtt` |
| `streamRoute` | `/ws/meldingen` (a trailing `*` matches everything below it) | `/zaken.v1.Zaken/*` | `meldingen/#` (MQTT filters: `+` and `#`) |

You can also set `allowedConsumers`, `requiredScopes` and `connectionRateLimit` (`{"requestsPerWindow": 20, "windowSeconds": 60}`) on the endpoint. For the rate limit to hold across requests, Nextcloud needs a distributed cache (`memcache.distributed`, such as Redis or APCu); without one, the limiter has nowhere to keep its counter.

## 3. WebSocket and gRPC: nginx

Copy `nginx-websocket-grpc.conf` into nginx's `http {}` block, then replace the host names, the certificate and the two upstream addresses. Add one `location` for each WebSocket path and each gRPC service.

A client sends its consumer key in one of three ways:

- the `X-Api-Key` header;
- `?key=` on the URL, for browsers, which cannot set headers on a WebSocket. A key in the URL shows up in access logs and is passed on to the upstream service in the URL, so use the header where you can;
- an `Authorization: Bearer <JWT>` header, for consumers with a JWT credential.

nginx sends integriq the key, the original path, the client address and a request id, which integriq stores as the `connectionId`. nginx never sends the client's own `Authorization` or cookies, because Nextcloud would treat them as a login. The upstream service gets `X-Integriq-Consumer` and never the key.

`auth_request` understands only 2xx, 401 and 403. Any other answer, integriq's 429 included, reaches the client as a 500. The configuration therefore reads the status of the authorization subrequest and maps 429 back, with `Retry-After`. A gRPC client gets a gRPC status instead of an HTTP error: `UNAUTHENTICATED` (16) for a refusal and `RESOURCE_EXHAUSTED` (8) for the rate limit.

## 4. MQTT: Mosquitto with mosquitto-go-auth

Mosquitto has no HTTP authentication of its own. The configuration uses the [mosquitto-go-auth](https://github.com/iegomez/mosquitto-go-auth) plugin (MIT licence) with its HTTP backend, which asks two kinds of question:

- **on connect** it sends `username`, `password` and `clientid`, with no topic. Integriq admits a consumer that some MQTT stream endpoint admits, and counts the connection against that endpoint's `connectionRateLimit`;
- **for each topic** a client publishes or subscribes on, it sends `username`, `clientid`, `topic` and `acc`, with no password. Integriq finds the stream endpoint whose filter covers the topic. A topic check is not a new connection, so it does not count against the rate limit.

The topic check carries no password, so **an MQTT client connects with its consumer key as the username, and with the same key as the password**. The password cannot stay empty: mosquitto-go-auth refuses a connection without one before it asks integriq. Nor can it be anything else: integriq reads a password as the key, so a placeholder password is a wrong key. A service on the upstream side that subscribes to the topics connects the same way, with its own consumer key.

A subscription asks about its filter, not about one topic. Integriq admits a filter when every topic it can name is covered by the endpoint's filter: under `meldingen/#`, a subscription to `meldingen/#` or `meldingen/+/1` is admitted, and under `meldingen/straat/#` a subscription to `meldingen/#` is refused, because it reaches topics the endpoint does not cover.

The plugin cannot add a header, so it asks a local nginx listener on `127.0.0.1:9180`, defined at the end of `nginx-websocket-grpc.conf`. That listener adds the server secret and the protocol. Keep it on loopback: anything that can reach the port asks with the server's secret.

The plugin caches answers for 60 seconds, so a client that publishes often does not cause one call to integriq, and one call log row, per message. A key you revoke keeps working until its cached answer expires.

## Verified

The nginx configuration was tested on Nextcloud 34.0.6 with MariaDB and APCu, nginx 1.24 and TLS:

- WebSocket: a key in the header or in `?key=` opens the connection, and the upstream sees `X-Integriq-Consumer` but not the key. No key, a wrong key, or a path with no stream endpoint gets 401. The connection after the limit gets 429 with `Retry-After`.
- gRPC: `grpc.health.v1.Health/Check` with a key returns `SERVING`. Without a key or with a wrong one it fails with `UNAUTHENTICATED`, and over the limit with `RESOURCE_EXHAUSTED`.
- The call log has one row for each of these connections, with `protocol`, `connectionId`, the endpoint and, when one was found, the consumer.
- MQTT: Mosquitto 2.0.15 with mosquitto-go-auth, asking through the local listener of the nginx configuration. A client with its key as username and password connects; a subscriber to `meldingen/#` receives what a second client publishes on `meldingen/straat/1`; a publish on a topic outside the endpoint's filter is refused at the topic check; a wrong key is refused at connect. The superuser check gets 403. Every check the plugin did not answer from its cache is one call log row with `protocol` mqtt and the MQTT client id as `connectionId`.
