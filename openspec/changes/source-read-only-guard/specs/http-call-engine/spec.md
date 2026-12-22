# http-call-engine (delta)

## ADDED Requirements

### Requirement: A read-only source sends only reads (REQ-ROG-001)

A source whose stored `readOnly` is set to anything but absent, null or the boolean `false`
(the switch fails closed) MUST NOT send any request other than
a GET, except the calls it declares in `readOnlyAllow`. Each declared call is a method and
an exact endpoint path; the method matches in any case and the endpoint matches on its path
without query string or fragment. A GET that carries a method-override header
(`X-HTTP-Method-Override`, `X-HTTP-Method` or `X-Method-Override`, any case) MUST be refused
as well.

The engine MUST decide on the method it would send after every override is applied (the
caller's or flow node's method, and `createMethod`, `updateMethod`, `destroyMethod`,
`listMethod` and `readMethod` from the source or the call configuration), and MUST decide
before any credential is resolved and before any request is built. It MUST read `readOnly`
and `readOnlyAllow` from the source as stored, so nothing in a call configuration, a flow
or a synchronization can lift the guard. The same rule MUST hold for synchronous,
asynchronous and relayed calls.

A refused call MUST send nothing. It MUST be logged as a warning naming the source and the
method and path, and recorded as a call log with status 403 whose status message says the
source is read-only.

#### Scenario: A write to a read-only source is refused
- GIVEN a source with `readOnly: true` and `readOnlyAllow` [`POST /v1/session`, `DELETE /v1/session`]
- WHEN a flow node calls it with POST, PUT, PATCH or DELETE on `/v1/mutation`
- THEN no request leaves the process
- AND a 403 call log says the source is read-only

#### Scenario: A flow edited after import cannot write
- GIVEN the same source
- WHEN the call configuration sets `destroyMethod: DELETE`, `readOnly: false`, or a method-override header
- THEN the call is refused as above

#### Scenario: Reads and the declared session calls go out
- GIVEN the same source
- WHEN it is called with GET on `/v1/mutation?limit=2000`, or POST or DELETE on `/v1/session`
- THEN the request is sent with that method

#### Scenario: A source that is not read-only is unchanged
- GIVEN a source without `readOnly`, or with `readOnly` null or `false`
- WHEN it is called with POST
- THEN the request is sent as before
