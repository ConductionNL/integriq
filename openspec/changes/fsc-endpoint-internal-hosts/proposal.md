# Proposal: fsc-endpoint-internal-hosts

## Why

`fsc-endpoint-https` made the FSC client call only https endpoints without credentials. An
https endpoint can still name a host inside the network (`https://169.254.169.254/`,
`https://localhost/brp`), so a tampered directory answer could send the call, and the
source's token, to a service that is not reachable from outside. Story
ConductionNL/integriq#5797.

## What changes

- An endpoint is also refused when its host is `localhost`, a loopback, link-local, private or
  reserved address, or a name under `.local`, `.localhost`, `.internal`, `.test`, `.lan` or
  `.home`, or has no dot. The check is `PublicUrl::isPublic()`, the one the provider app
  registration already uses. Refusal is the same as before: `resolveService()` says the
  directory response carried no usable endpoint, and `call()` raises before a request is sent.

## Decision: no switch to allow an internal host

A test stack can use a public https name; a switch that lets an administrator allow an internal
host would be the setting a tampered answer needs. So there is none in this change. If a
deployment genuinely needs one, it is a later story with an explicit, audited allow-list.

## Out of scope

- Resolving the host name: a public name that resolves to a private address is not caught
  here (the host is judged as written).
