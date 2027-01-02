# Tasks: fsc-endpoint-internal-hosts

- [x] Decide how an administrator allows an internal FSC host on purpose: no switch in this change (see the proposal)
- [x] `FscDirectoryClient::isCallableEndpoint()` also requires a public host (`PublicUrl::isPublic()`)
- [x] Unit tests per scenario: loopback, link-local, private, IPv6 loopback, localhost and a local-only name, for `resolveService()` and `call()`
