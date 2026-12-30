# Proposal: fsc-endpoint-https

## Why

`FscDirectoryClient` calls whatever endpoint the FSC Directory names for a service, and
whatever endpoint a stored resolution carries, with the source's token in the request.
Psalm's taint analysis reports this as a server-side request forgery path (two entries in
`psalm-baseline.xml`, story ConductionNL/integriq#5609). A tampered directory answer
could point the call, and its token, at a plain-http or `file://` URL. FSC traffic runs
over TLS, so a legitimate endpoint is always https.

## What changes

- An endpoint is called only when it is an https URL with a host and no user or password
  in it. Anything else is refused with `FscConnectivityException` before a request is sent:
  in `resolveService()` as an unusable endpoint, in `call()` with its own message.
- The two methods that return the endpoint are marked `@psalm-taint-escape ssrf`, and the
  `FscDirectoryClient` and `MtlsTransportService` entries leave the psalm baseline.

## Out of scope

- Restricting endpoints to an allow-list of hosts; FSC endpoints may live on any host.
- The other SSRF baseline entries (`EbmsAdapterClient`, `FtpsSession`, `CallService`).
