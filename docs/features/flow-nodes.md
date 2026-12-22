# Flow nodes

## Overview

OpenRegister runs the fleet's one flow engine. Integriq does not run its own graphs. It contributes step types, so a flow can do what Integriq is good at: call an API, run a synchronization, apply a mapping, ask a person, emit an event.

You build the flow in OpenRegister's flow editor. The Integriq steps appear in the palette when both apps are enabled.

| Node | What the step does |
|------|--------------------|
| `openconnector.source-call` | Make one governed API call per item through a configured Source |
| `openconnector.source-probe` | Check per item whether a Source answers, how fast, and when its certificate ends |
| `openconnector.synchronization-run` | Run a configured Synchronization and hand each synchronised object onward |
| `openconnector.source-paginate` | Fetch one page of objects from a Source |
| `openconnector.apply-mapping` | Apply a configured Mapping to every item |
| `openconnector.contract` / `contract-commit` / `contract-sweep` | The decomposed synchronization's contract steps |
| `openconnector.fetch-file` | Fetch a file referenced by an item |
| `openconnector.approval-request` | Pause the run until someone approves or rejects |
| `openconnector.event-emit` | Emit a CloudEvent for every item |

## Call an API from a flow

Add a `source-call` step. Pick a Source, give it a path and a method:

```json
{
  "id": "step-apply-label",
  "type": "openconnector.source-call",
  "config": {
    "source": "demo-forge-api",
    "endpoint": "/issues/{{issue.number}}/labels",
    "method": "POST",
    "body": { "labels": ["{{triage.proposedLabel}}"] },
    "output": "labelResult"
  }
}
```

The step runs once per item. `{{dotted.path}}` placeholders resolve from each item's record, and the response lands under the key you name in `output`. The call goes through `CallService`, so the Source's enablement, host guard, rate limits and call logging all apply unchanged.

Every response also carries `latencyMs`: how long the call took, as the call log measured it.

## Check that a source answers

Add a `source-probe` step. It makes the same governed call as `source-call`, but a source that does not answer is a finding, not a failed run:

```json
{
  "id": "workplace",
  "type": "openconnector.source-probe",
  "config": {
    "source": "zuiddrecht-public",
    "endpoint": "/status.php",
    "output": "probe"
  }
}
```

Each item gets `probe.up`, `probe.status`, `probe.latencyMs`, `probe.body`, `probe.error`, `probe.certificateValidUntil` and `probe.checkedAt`. A 503 or a refused connection gives `up: false` and the run goes on. The certificate end comes from the host of the source's own base URL, also when the certificate has expired. Set `certificate` to `false` to skip that read.

The Store has two templates for Nextcloud instances: `nextcloud-instance` signs in with an app password and reads apps, storage and users; `nextcloud-public` reads `status.php` and capabilities without signing in. Stackiq's environment status feed uses both.

Integriq also ships the mappings stackiq's environment flows apply. You find them under Mappings once the register is imported:

| Mapping | What it writes in stackiq |
|---------|---------------------------|
| `environment-instance-inventory` | The version, apps and users of an instance you run |
| `environment-selfhosted-version` | The version of an instance a client runs itself |
| `environment-workplace-check` | Whether the instance answered, and how fast |
| `environment-certificate-check` | Whether the certificate is still good |
| `environment-certificate` | The end date of the certificate |

A mapping never writes the client, the package or the hosting party: staff fill those in stackiq. A new instance arrives as planned, without a client.

## Keep a source's webhook registered

A provider that pushes changes (an issue tracker, a time tracker, a code host) needs a webhook registered at its side. The source declares how, under `configuration.webhook`, and the `integriq.source-webhook-ensure` step keeps it in step. Run it from a daily flow, or press **Register webhook** on the source in the Sources list.

```json
{
  "id": "ensure",
  "type": "integriq.source-webhook-ensure",
  "config": { "source": "tracker-cloud", "output": "webhook" }
}
```

The webhook is registered while the source and the flow it delivers to are both enabled and the run is not a dry run. It is removed as soon as one of them is switched off, or when the step sets `active` to `false`. Each item gets `webhook.outcome`: `registered`, `kept`, `refreshed`, `removed`, `absent`, `dry-run`, or why nothing was done (`not-configured`, `no-secret`, `no-hook-url`, `register-failed`, `remove-failed`, `secret-store-failed`, `flow-unreadable`). `flow-unreadable` means OpenRegister's flow catalogue could not be read: the cause is in the Nextcloud log, nothing is sent and the kept registration stays as it was, because an unreadable catalogue is not a missing flow.

The source configuration names everything provider specific:

```json
"webhook": {
  "flow": "<uuid of the flow with the webhook trigger>",
  "variables": { "projects": ["ALPHA", "BETA"] },
  "secret": { "credentialRef": { "credentialId": "<uuid>" } },
  "registration": {
    "create": {
      "method": "POST",
      "path": "/rest/webhooks/1.0/webhook",
      "body": {
        "url": "{{ hookUrl }}",
        "events": ["jira:issue_created", "jira:issue_updated"],
        "filters": { "issue-related-events-section": "{% if variables.projects|length > 0 %}project in (\"{{ variables.projects|sort|join('\", \"') }}\"){% endif %}" },
        "secret": "{{ secret }}"
      }
    },
    "idPath": "self",
    "idPattern": "#/webhook/([0-9]+)$#",
    "delete": { "method": "DELETE", "path": "/rest/webhooks/1.0/webhook/{{ id }}" }
  }
}
```

| Field | Meaning |
|---|---|
| `flow` | The flow whose webhook trigger address is registered, as `{{ hookUrl }}`. `url` gives a fixed address instead. |
| `variables` | Values the templates use, such as a project list. |
| `secret` | A credential whose secret the templates send as `{{ secret }}`. |
| `registration.create`, `delete` | The requests that register and remove. Every text in them is a template. |
| `registration.idPath`, `idPattern` | Where the create answer holds the id, and a pattern whose first group is the id. |
| `registration.perEvent` | One registration per event, `{{ event }}` in the requests. |
| `registration.perValue` | A context path to a list, such as `variables.repositories`: one registration per value, `{{ key }}` in the requests (the delete and read requests also get `variables`). An empty list registers nothing and answers `no-targets`. |
| `registration.read`, `refresh` | Read a kept registration, and refresh it when `refresh.when` (`{path, equals}`) holds on the answer. |
| `registration.secretFrom` | `{path, credentialRef}`: a secret the provider answers is written to that credential. Per event, the credential holds a JSON object of secrets by event. |
| `registration.fingerprint` | The template values whose change registers again. By default any change in the rendered create request does, a rotated secret included. |

The step writes `webhook.state` (the ids and a fingerprint) back onto the source. A secret never appears in the source, the state, the call log or the run.

## Read a YAML or base64 file

By default the step reads JSON. Set `decode` to read anything else:

| `decode` | Reads |
|---|---|
| `auto` | JSON, and YAML when the server sends a YAML content type. This is the default. |
| `yaml` | A YAML file, such as a raw `publiccode.yml` from GitHub. |
| `base64+yaml` | A file API answer with the file base64-encoded in `content`, such as GitHub's contents API. |
| `base64+json` | The same, for a JSON file. |
| `json` | JSON, and fail when it is not. |
| `text` | The body as text, unparsed. |

Fetch each `publiccode.yml` a code search found:

```json
{
  "id": "step-fetch-publiccode",
  "type": "openconnector.source-call",
  "config": {
    "source": "github-raw",
    "endpoint": "/{{repository.full_name}}/HEAD/{{path}}",
    "decode": "yaml",
    "output": "publiccode",
    "onError": "continue"
  }
}
```

The parsed file lands in `publiccode.body`. A file that does not parse fails its own item: with `onError: continue` the item carries `__error` with kind `decode` and the parser's line number, and has no `publiccode` key. It never turns into an empty object.

YAML is read without PHP object, constant or custom tags. Dates stay text, so `releaseDate: 2024-01-31` reads as `"2024-01-31"`.

## Try it on a fresh install

Integriq seeds three demo Sources so the step has something to call. All three point at `example.org` and hold no secret. Each says it is demo data and is safe to delete.

| Source | State | Use |
| --- | --- | --- |
| `demo-echo-api` | enabled | An echo endpoint: `GET /get` returns what you sent |
| `demo-forge-api` | disabled | An issue tracker that needs a credential: create the credential `demo-forge-token`, then enable the Source |
| `demo-registry-api` | enabled | A read-only register to enrich an item from |

To see a call land on an item, make a flow with a manual trigger in the flow builder, add a `source-call` step with `source` set to `demo-echo-api`, `endpoint` set to `/get` and `output` set to `echo`, and run it. The seeded hosts do not answer, so on a fresh install the step reports the failed call; point `demo-echo-api` at an echo service you run to see a response.

## Why there is no raw-URL node

You cannot type a URL into a flow step. The step names a Source, and the endpoint is a path inside that Source's location. An absolute URL, a `//host` path or a `../` escape is rejected before any request goes out.

This is the whole security model, not a missing convenience. A Source is where an administrator decides which hosts may be called, how often, and with which credential. A URL field in a flow document would hand that decision to every flow author and turn the editor into a request forger. If a host is worth calling, give it a Source first.

Credentials follow the same line. A step has no token field. Authentication comes from the Source's `credentialRef`, resolved by the credential broker at call time. No secret ever sits in a flow document.

## Why an unattributed run fails closed

Every call runs as the flow run's owner, read from the run context. When no owner resolves, the step refuses and raises. There is no fallback to an admin, to the Source's creator, or to nobody.

An anonymous authenticated outbound call is the failure we refuse to ship. A loud error names the gap; a silent fallback hides it behind someone else's identity.

## Ask a person: the approval step

`openconnector.approval-request` parks the run and creates a pending approval request. The approvers see it on the Pending approvals page and in their shared task list, like every other Integriq approval.

```json
{
  "id": "approve-publish",
  "type": "openconnector.approval-request",
  "config": {
    "question": "Publish this dataset?",
    "approverGroup": "data-stewards",
    "ttlSeconds": 86400
  }
}
```

- **Approved.** The run resumes. The decision, the approver and the comment land on every item under `approval`, so a later step can route on them.
- **Rejected.** By default the run continues and your reject edge reads `approval.decision`. Set `failOnReject: true` when a no should fail the run.
- **Expired.** The run fails. An approval nobody answered never counts as answered.

An answer wakes the run immediately. If that wake-up is ever lost, the step re-checks the approval request itself on its next heartbeat, so a decision is never stranded.

## Emit an event

`openconnector.event-emit` sends one CloudEvent per item through the existing event pipeline. Name a `type` and a `source`, and subscriptions pick it up exactly as they would for any other Integriq event.

## Migrate old step-list flows

Flows built in Integriq's earlier step-list editor still exist as ordered `steps[]`. One command translates them onto the engine's graph shape:

```bash
occ integriq:flow:steps-to-graph            # dry run: reports what would happen
occ integriq:flow:steps-to-graph --apply    # writes nodes/edges onto each flow
```

The migration is additive and repeatable. `steps` stays on the object, a flow that already carries `nodes` is skipped, and a flow the translator cannot express faithfully is refused with the reasons listed. The same pass also runs automatically on upgrade.

Changed your mind? Roll it back:

```bash
occ integriq:flow:steps-to-graph --rollback --apply
```

## Next steps

Create a [Source](sources.md) for the API you want to call, then open OpenRegister's flow editor and add a `source-call` step against it.
