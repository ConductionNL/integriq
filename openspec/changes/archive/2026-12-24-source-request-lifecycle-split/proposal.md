# source-request-lifecycle-split

## Why

Plan `integrations-as-flow-configuration`, work package 12, flow engine finding 15. The call
engine merged every key of a source's `configuration` into the Guzzle request options, rendered
it as Twig and logged it with the call. A source's configuration also holds settings that are
not part of a request: its webhook and app registration (WP5), its connection probe and probe
steps (WP3), its pace, an adapter's settings, a mock answer. Each new lifecycle setting had to
be removed from the request by name in `CallService`, and a setting nobody removed leaked into
every call, its Twig rendering and its call log.

## What changes

- `Service/Call/SourceConfiguration` declares what a request option is: every Guzzle request
  option and the call engine's own call settings (`authentication`, `location`, the method
  overrides, `preRequest`/`postRequest`, `logFields`, `retryPolicy`, `pagination`), at the top of
  the configuration as today, plus anything under the new `configuration.request` sub-object.
  Every other key is a lifecycle setting.
- `CallService::mergeSourceConfiguration()` merges only the request options. No lifecycle key is
  named in the call engine any more, so `configuration.webhook` and `configuration.registration`
  (WP5) and `probeEndpoint`/`probeExpect`/`probeSteps` (WP3) stay out without a strip list.
- `configuration.request` is the structural home for request options. A key there wins over the
  same top-level key. `authentication` and `location` are read from the top only, because the
  credential broker and the base URL resolution read them there.
- Repair step `SeparateSourceRequestOptions` keeps every existing source sending what it sent:
  a key that is neither a declared request option nor a known lifecycle setting is copied into
  `configuration.request` (the top-level key stays, for any reader of it). Runs once, never
  fatal, logs key names only.
- Backwards compatible: a flat configuration keeps working unchanged for every declared key.

## Out of scope

- Moving the declared request options under `request` in stored data. Many readers (the source
  form, the credential broker, the TLS identity guard, the probe) read them at the top of the
  configuration; they stay there.
- A synchronization's per-call `sourceConfig`. It is call data the synchronization passes, not a
  source setting.
