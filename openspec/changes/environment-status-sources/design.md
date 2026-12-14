# Design: environment-status-sources

## The probe delegates the call

`SourceProbeNode` builds a source-call configuration (`GET`, the step's source
and endpoint, `onError: continue`, output under an internal key) and runs
`SourceCallNode` with it. The run context's step policy is set to `continue`
for that call only, because the context outranks the config in
`FlowNodeSupport::onErrorPolicy()`. The probe then turns each item into a
result:

| Call outcome | `up` | `status` | `latencyMs` | `error` |
| --- | --- | --- | --- | --- |
| 2xx | true | the status | from the call log | null |
| non-2xx (for example 503 in maintenance) | false | the status | null | the call's message |
| transport failure (DNS, refused, TLS) | false | null | null | the call's message |

The internal call key and, for a down item, the error state are removed from
the item. A source that cannot be resolved, or an endpoint that escapes the
source, still fails the step: those are configuration errors, not findings.

## The certificate is read from the source's own host

The certificate end is read once per source per step, from the host and port
of the source's `location`, the same base URL `CallService` already allows.
The handshake does not verify the chain, so an expired or self-signed
certificate still reports its end date. Nothing is sent over the connection.
`certificate: false` switches the read off. A location that is not https has
no certificate end.

## Templates

| Template | Auth | Used by |
| --- | --- | --- |
| `nextcloud-instance` | basic, app password of a dedicated admin account via `credentialRef` | S2 inventory: `status.php`, OCS app list and per-app versions, serverinfo |
| `nextcloud-public` | none | S3 probe of `status.php` and the certificate; the self-hosted pull of `status.php` and `/ocs/v2.php/cloud/capabilities` |

Templates are Store cards; a source exists only after an administrator
instantiates one. They never carry a credential.

## Intervals

The intervals are stackiq's (its flows carry the cron): inventory every 60
minutes, probe every 5 minutes, self-hosted pull daily. Integriq sets none.

## Mappings and synchronizations

`lib/Settings/register.d/environment-status-feeds.json` seeds five mappings and
three synchronizations, the same split as the service desk set: integriq holds
the presets, stackiq's flows apply them by slug and write the result.

| Mapping | Input (assembled by stackiq's flow) | Writes |
| --- | --- | --- |
| `environment-instance-inventory` | `_source` (id, location), `status` (status.php), `apps` (OCS app details), `serverinfo` | environment: sourceRef, host, versions, apps, usersTotal, usersActive30d |
| `environment-selfhosted-version` | `_source`, `status`, `capabilities` | environment: sourceRef, host, version, edition |
| `environment-workplace-check` | `probe` (source-probe output), `_environment.id` | environmentCheck `workplace` |
| `environment-certificate-check` | `probe`, `_environment.id` | environmentCheck `certificate` |
| `environment-certificate` | `probe`, `_environment.id` | environment: certificateValidUntil |

| Synchronization | Contracts keyed on |
| --- | --- |
| `environment-instance-inventory` | the integriq source id (sourceRef) |
| `environment-probe` | the environment and the service checked |
| `environment-selfhosted-pull` | the integriq source id |

The synchronizations have no source: one source exists per instance, and the
flow names it per step. They only hold the contracts, so a second run updates.

### Ownership

Every mapping declares an owner per field (`MappingOwnership`). `name`, `kind`,
`source` and `status` are owned by `stackiq`: written on create only, so a new
environment arrives as `planned`, named after its host, and staff can change
all four afterwards. `client`, `clientName`, `packageName`, `subscription`,
`supportTier` and `hostingParty` are never mapped, so no run can write them.

### Choices

- **Storage in use is not mapped.** serverinfo v1 reports free space and file
  counts, not bytes used. Writing free space under a used-bytes name would be
  wrong. Stays empty until a source reports it.
- **Active users** read `activeUsers.last1month` when serverinfo reports it,
  and are left out otherwise. The 24-hour figure is never written as a 30-day
  one (stackiq design Q12).
- **Workplace state.** 2xx is `ok`, 2xx with `maintenance: true` is `warning`,
  anything else `failed`.
- **Certificate state.** More than 14 days left is `ok`, 14 or fewer `warning`
  (an automatic renewal starts at 30 days, so this means it failed), expired
  `failed`, not read `unknown`. A failed read leaves `certificateValidUntil`
  as it was.
- **Self-hosted report source** is `status-pull`. Stackiq has no limit under
  that name, so it falls back to the kind and judges it by the self-hosted
  limit (8 days). Apps are not written: the public endpoints do not list them,
  and a self-hosted report's app list stays.
