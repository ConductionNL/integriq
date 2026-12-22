# Tasks: source-read-only-guard

- [x] `CallRequestLine`: method upper case, endpoint path without query string or fragment; a declared entry is `{method, endpoint}`, anything else declares nothing.
- [x] `ReadOnlySource`: the switch fails closed (any value but absent, null or false applies); GET passes unless it carries a method-override header; a non-GET passes only as an exact declared call.
- [x] `CallService::prepareCall()` phase 7a': judged on the decided method, on the stored source, before credentials and before the request is built; warning + 403 call log; nothing sent.
- [x] Register fragment `source-read-only-guard.json` (`readOnly`, `readOnlyAllow`).
- [x] Tests: POST, PUT, PATCH, DELETE, HEAD refused through call(); a flow edited after import (method overrides on the call and on the source, a call configuration that tries to lift the guard, method-override headers) refused; callAsync() and relay() guarded; GET and the declared login/logout sent; a source that is not read-only unchanged.
- [ ] The e-Boekhouden package source sets `readOnly: true` with its session login and logout (lane iafc-eboekhouden, next PR).
