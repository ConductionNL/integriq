# source-read-only-guard

## Why

Conduction will read its live bookkeeping administration into shillinq as a parallel run
(lane iafc-eboekhouden, the e-Boekhouden package). The only token there is for the LIVE
administration: one write would change real books. A flow is configuration that an
administrator can edit after import, a node can set any request method, and a source can
remap a method through `createMethod`/`updateMethod`/`destroyMethod`/`listMethod`/
`readMethod`. Nothing in the call engine stopped a write to a source that must only be
read.

## What changes

- A source gains `readOnly` (boolean, default false) and `readOnlyAllow` (a list of
  `{method, endpoint}`): the exact non-GET calls it may still send, such as its session
  login and logout.
- The call engine judges every call to a read-only source after the method is decided
  (every override applied) and BEFORE any credential is resolved or any request is built.
  Passes: GET, and an exact declared call (method in any case, endpoint path without its
  query string or fragment). Refused: every other method (POST, PUT, PATCH, DELETE, HEAD,
  OPTIONS, anything), and a GET that carries a method-override header
  (`X-HTTP-Method-Override`, `X-HTTP-Method`, `X-Method-Override`).
- The guard reads the source AS STORED (the engine's raw re-read), never the call
  configuration, so a flow node or caller cannot lift it. The switch fails closed (ADR-102):
  any value but absent, null or `false` switches it on.
- A refusal sends nothing, logs a warning naming the source and `METHOD /path`, and is
  recorded as a 403 call log whose status message says why. call(), callAsync() and
  relay() share the one preparation path, so all three are guarded.
- Generic and named by what it does: no provider code.

## Impact

Two new source properties (register fragment `source-read-only-guard.json`), no
migration; an existing source has no `readOnly` and is unchanged. No route change.
Out of scope: authentication helpers that log in with their own HTTP client (OAuth token
requests); a read-only source declares its login in `readOnlyAllow` and logs in through
the engine.
