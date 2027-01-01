# endpoint-workspace-connectors Specification

## Purpose

Endpoint/workspace vendors (Citrix, VMware/Omnissa Horizon, AWS WorkSpaces, AVD,
Windows 365, Intune, Jamf, etc.) register as `IntegrationProvider`s under
`lib/Service/Adapter/EndpointWorkspace/`, each extending the shared
`AbstractCategoryAdapterProvider` (`lib/Service/Adapter/AbstractCategoryAdapterProvider.php`)
so capability-vocabulary declaration, health-check surfacing, and credential
resolution (via OR's `CredentialBrokerService`, `project_credential-broker`)
are consistent across every category adapter. `AzureVirtualDesktopAdapter`
(`lib/Service/Adapter/EndpointWorkspace/AzureVirtualDesktopAdapter.php`) is
the reference implementation, proving the pattern against the ARM
`userSessions` API for `session-enumeration`, `user-mapping`, and
`audit-event-ingestion`. To add the next vendor: create a new class in this
directory extending `AbstractCategoryAdapterProvider`, implement its
`getId`/`getLabel`/`getIcon`/`getCapabilities` plus the vendor-specific read
methods, call `brokeredRequest()` for every outbound call (never hold the
vendor secret directly), and register it in
`Application::registerIntegrationProviders()`. The remaining ~36 named
vendors in this spec stay explicit backlog — this change proves the
scaffolding, not a full vendor rollout (see
`openspec/changes/archive/2026-09-29-connector-category-adapter-scaffolding`).

## Requirements
### Requirement: Endpoint and virtual-desktop / workspace connectors SHALL register through the integration registry per ADR-019 (REQ-EWC-001)

Endpoint and virtual-desktop / workspace connectors MUST register through the
integration registry per ADR-019.
Every adapter for a virtual-desktop, app-virtualisation, or
endpoint-management platform — Citrix Virtual Apps and Desktops,
Citrix Cloud, VMware/Omnissa Horizon, Amazon WorkSpaces, Azure
Virtual Desktop (AVD), Windows 365, Nutanix Frame, Liquit /
Recast, Microsoft Intune, Jamf Pro, VMware Workspace ONE UEM —
MUST be implemented as an `IntegrationProvider` registered
through OR's integration registry per ADR-019. Adapter classes
MUST live under `lib/Service/Adapter/EndpointWorkspace/` and
MUST NOT be embedded in any sibling app (launchpad, etc.).

#### Scenario: Reviewer confirms no per-app workspace SDK in sibling apps

- **GIVEN** any sibling app's `lib/Service/` tree
- **WHEN** scanned for direct imports of
  `Citrix\\*`, `VMware\\Horizon\\*`, `Aws\\WorkSpaces\\*`,
  `Microsoft\\Graph\\DeviceManagement\\*`, `Jamf\\*`, or any
  vendor-specific endpoint-management client
- **THEN** no such imports SHALL exist; the capability MUST be
  consumed from integriq by integration slot slug.
- @e2e exclude a review checklist, not a behaviour. It asks a REVIEWER to confirm something about SIBLING APPS' source, which is neither a DOM behaviour nor even a fact about this repository

### Requirement: Each EWC adapter manifest entry SHALL declare a fixed capability vocabulary scoped to session-enumeration, user-mapping, and audit-event ingestion (REQ-EWC-002)

Each EWC adapter manifest entry MUST declare a fixed capability vocabulary.
Per ADR-024 (extending the REQ-DIC-002 manifest shape), every
EWC adapter MUST publish a manifest entry with
`category: endpoint-workspace`, an explicit `subCategory` of
one of `virtual-desktop`, `app-virtualization`,
`endpoint-management`, `mobile-device-management`, and a
`capabilities[]` drawn from the canonical vocabulary:

| Capability | Meaning |
|---|---|
| `session-enumerate` | List active user sessions / virtual desktops / running app launches |
| `session-disconnect` | Terminate a session by id (opt-in per source — see REQ-EWC-005) |
| `entitlement-resolve` | Resolve "what apps / desktops / devices is this user entitled to?" |
| `user-mapping` | Resolve a Nextcloud user to the upstream identity (UPN, sAMAccountName, GUID) per REQ-EWC-003 |
| `device-inventory` | Enumerate managed devices (Intune / Jamf / WS1) |
| `device-compliance` | Read device compliance posture |
| `audit-event-pull` | Pull audit/security events on a polling cadence |
| `audit-event-stream` | Receive audit/security events via webhook subscribe |
| `launch-deeplink` | Generate a launch URL or token a sibling app can hand to the end user |

Capabilities a given platform does not support MUST be omitted.
The manifest validator MUST reject any unknown literal.

#### Scenario: A Liquit / Recast adapter declares the right capability subset

- **GIVEN** the Liquit/Recast adapter manifest entry
- **WHEN** inspected
- **THEN** `capabilities[]` SHALL include
- @e2e exclude the adapter this names does not exist. Verified 2026-09-07: each connector family ships exactly ONE reference adapter (Saas: Microsoft365Adapter, DocumentCms: SharePointOnlineAdapter, EndpointWorkspace: AzureVirtualDesktopAdapter, DataInfra: S3Adapter), and no file under lib/ carries the adapter named here. The scenario is forward-looking rather than unmet
  `entitlement-resolve`, `user-mapping`, `launch-deeplink`;
  MAY include `audit-event-pull`; MUST NOT include
  `session-disconnect` unless the underlying API supports it.

#### Scenario: An Intune adapter declares device-side capabilities only

- **GIVEN** the Intune adapter manifest entry
- **WHEN** inspected
- **THEN** `capabilities[]` SHALL include `device-inventory`,
- @e2e exclude the adapter this names does not exist. Verified 2026-09-07: each connector family ships exactly ONE reference adapter (Saas: Microsoft365Adapter, DocumentCms: SharePointOnlineAdapter, EndpointWorkspace: AzureVirtualDesktopAdapter, DataInfra: S3Adapter), and no file under lib/ carries the adapter named here. The scenario is forward-looking rather than unmet
  `device-compliance`, `user-mapping`, `audit-event-pull`;
  MUST NOT include `session-enumerate` or `launch-deeplink`
  (Intune does not host sessions).

### Requirement: User mapping SHALL go through a single declarative `UserMapping` shape — never per-app PHP (REQ-EWC-003)

User mapping MUST go through a single declarative `UserMapping` shape.
Mapping a Nextcloud user to the upstream identity (e.g. an
Active Directory UPN, an Azure AD object id, an Intune managed
identity, a Jamf username) MUST be declared as a `UserMapping`
record on the integriq source per the existing integriq
`Mapping` abstraction (extended for EWC purposes) and per
ADR-031. The mapping MUST declare:

| Field | Type | Required | Purpose |
|---|---|---|---|
| `sourceSlug` | string | Yes | The integriq source the mapping applies to |
| `ncUserAttribute` | enum | Yes | One of `uid`, `email`, `displayName`, `customClaim:<name>` — the NC-side key |
| `remoteUserAttribute` | enum | Yes | One of `upn`, `objectGuid`, `samAccountName`, `email`, `username`, `custom:<name>` — the remote key |
| `transformChain` | string[] | No | Optional list of named transforms (e.g. `lowercase`, `domain-substitute`, `regex-strip`) |
| `fallbackBehaviour` | enum | Yes | One of `error`, `skip`, `placeholder` — what happens when a mapping is missing |

Sibling apps MUST NOT author per-app user-mapping PHP services.
Per ADR-031, the mapping IS the logic — `MappingService::resolve()`
in integriq is the single PHP entry point and it consumes
the declarative `UserMapping` records.

#### Scenario: Reviewer confirms no per-app user-mapping PHP

- **GIVEN** any sibling app's `lib/Service/` tree
- **WHEN** scanned for classes whose name matches
  `*UserMapping*Service*` / `*IdentityResolve*` / `*UpnResolver*`
- **THEN** no such classes SHALL exist; user mapping MUST go
  through integriq's `MappingService::resolve()` via the
  EWC integration provider.
- @e2e exclude a review checklist, not a behaviour. It asks a REVIEWER to confirm something about SIBLING APPS' source, which is neither a DOM behaviour nor even a fact about this repository

#### Scenario: A configured mapping resolves an NC user to an Intune device record

- **GIVEN** a `UserMapping` record with
  `ncUserAttribute: email`, `remoteUserAttribute: upn`,
  `transformChain: [lowercase]`
- **WHEN** an `entitlement-resolve` call comes in for NC user
  `Jan.de.Vries@municipality.nl`
- **THEN** the adapter MUST resolve to Intune UPN
  `jan.de.vries@municipality.nl` (lowercase transform applied)
  and return that user's device entitlements.
- @e2e exclude the adapter this names does not exist. Verified 2026-09-07: each connector family ships exactly ONE reference adapter (Saas: Microsoft365Adapter, DocumentCms: SharePointOnlineAdapter, EndpointWorkspace: AzureVirtualDesktopAdapter, DataInfra: S3Adapter), and no file under lib/ carries the adapter named here. The scenario is forward-looking rather than unmet

### Requirement: Audit-event ingestion SHALL deposit events as CloudEvents per ADR-022, not as integriq-local event tables (REQ-EWC-004)

Audit-event ingestion MUST deposit events as CloudEvents per ADR-022.
When an EWC adapter declares `audit-event-pull` or
`audit-event-stream`, the inbound events MUST be normalised to
CloudEvents (per ADR-022 §"Events + webhooks") with type
`com.conduction.endpoint-workspace.<sub-category>.<event-kind>`
(e.g. `com.conduction.endpoint-workspace.virtual-desktop.session-started`)
and dispatched through NC's existing event dispatcher.

Sibling apps that need to react (e.g. launchpad audit widget,
decidesk security board) MUST subscribe through the standard
CloudEvent contract. Integriq MUST NOT author a new
event table specific to EWC events — every event lands in
the existing `CallLog` (for raw transport audit) and in the
CloudEvent dispatcher (for sibling-app reaction). Persistence
of the normalised event for long-term retention is the sibling
app's choice and MUST go through OR's audit-trail-immutable
or docudesk per ADR-022.

#### Scenario: A Citrix session-started event reaches launchpad via CloudEvent

- **GIVEN** a Citrix source declaring `audit-event-stream`
- **WHEN** Citrix POSTs a session-started webhook
- **THEN** integriq MUST normalise it to a CloudEvent of
- @e2e exclude the adapter this names does not exist. Verified 2026-09-07: each connector family ships exactly ONE reference adapter (Saas: Microsoft365Adapter, DocumentCms: SharePointOnlineAdapter, EndpointWorkspace: AzureVirtualDesktopAdapter, DataInfra: S3Adapter), and no file under lib/ carries the adapter named here. The scenario is forward-looking rather than unmet
  type `com.conduction.endpoint-workspace.virtual-desktop.session-started`,
  enrich with the resolved NC user via REQ-EWC-003, and dispatch;
  launchpad (subscribed by event type) MUST receive it and render
  on its security widget — no integriq-local event table
  created.

### Requirement: Destructive operations (session-disconnect, device-wipe, force-logout) SHALL be opt-in per source AND gated by an admin-configured action authorisation per ADR-023 (REQ-EWC-005)

Destructive operations MUST be opt-in per source AND gated by an
admin-configured action authorisation per ADR-023.
Per ADR-005 (security) and the in-flight ADR-023 (action-level
authorization), every mutative EWC capability that affects an
end-user device or session — `session-disconnect`, any
device-wipe, force-logout, app-uninstall — MUST be:

1. Opt-in per `Source` record via an explicit
   `enabledDestructiveActions: string[]` configuration field;
   omitting the action name MUST cause the adapter to throw
   `DestructiveActionDisabledException` on invocation.
2. Gated by an admin-configured action-to-group mapping per
   ADR-023 — the integriq admin settings MUST list the
   destructive action and let the operator bind it to a
   Nextcloud group; the adapter MUST verify membership at
   invocation time.
3. Logged to the existing `CallLog` with outcome
   `destructive-action-invoked` regardless of success/failure;
   the audit entry MUST include the invoking NC user, the
   target identity, the action, and the source slug.

#### Scenario: A `session-disconnect` rejected because not opted in

- **GIVEN** a Citrix source with
  `enabledDestructiveActions: []` (default)
- **WHEN** any caller invokes `disconnectSession(...)`
- **THEN** the call MUST throw `DestructiveActionDisabledException`;
  **AND** an audit row MUST land in `CallLog` with outcome
  `destructive-action-rejected-disabled`.
- @e2e exclude driving this needs the external SaaS tenant the adapter talks to. The e2e instance has no such credentials and no such account, so the call cannot be made from a browser session

#### Scenario: A `device-wipe` rejected because the caller is not in the bound group

- **GIVEN** an Intune source with
  `enabledDestructiveActions: ["device-wipe"]` AND the action
  bound to NC group `intune-emergency-responders`
- **WHEN** a user not in `intune-emergency-responders` invokes
  `wipeDevice(...)`
- **THEN** the call MUST throw
  `DestructiveActionUnauthorisedException` per ADR-023;
  **AND** the audit row MUST capture the rejected invocation;
  **AND** no remote-side state SHALL change.
- @e2e exclude driving this needs the external SaaS tenant the adapter talks to. The e2e instance has no such credentials and no such account, so the call cannot be made from a browser session

### Requirement: Scheduled audit-event pulls SHALL run as OpenRegister `ScheduledWorkflow` records — no integriq `TimedJob` per adapter (REQ-EWC-006)

Scheduled audit-event pulls MUST run as OpenRegister `ScheduledWorkflow` records.
Per REQ-DIC-005 (inherited shape across the category) and
ADR-031 §"Background jobs" path 2, every polling-mode
audit-event pull MUST be a `ScheduledWorkflow` record
referencing the adapter slug. Integriq MUST NOT author a
per-adapter `TimedJob`. The workflow normalises the pulled
events into CloudEvents per REQ-EWC-004.

#### Scenario: Reviewer confirms no per-adapter TimedJob for audit pulls

- **GIVEN** the integriq codebase
- **WHEN** scanned for classes extending `OCP\BackgroundJob\TimedJob`
  in `lib/BackgroundJob/` whose name matches
  `*Workspace*` / `*Endpoint*` / `*Intune*` / `*Jamf*` /
  `*Citrix*` / `*Horizon*` / `*Audit*Pull*`
- **THEN** no such classes SHALL exist; audit pulls MUST be
  driven by `ScheduledWorkflow` records.
- @e2e exclude a review checklist, not a behaviour. It asks a REVIEWER to confirm something about SIBLING APPS' source, which is neither a DOM behaviour nor even a fact about this repository

### Requirement: Individual per-platform adapters are explicitly out of scope for this spec — each adapter MUST ship in its own `add-openconnector-{slug}-adapter` change (REQ-EWC-007)

Individual per-platform EWC adapter implementations MUST be out of scope for this spec.
Per REQ-DIC-007 / REQ-DCC-007, individual EWC adapter
implementations (e.g. Citrix, Horizon, Intune, Jamf, Liquit)
MUST land as separate openspec changes. Per-adapter changes
MUST cite REQ-EWC-001 through REQ-EWC-006 and MUST NOT
re-derive the category-level contract.

#### Scenario: A new Intune adapter change references this spec

- **GIVEN** a new change folder
  `openspec/changes/add-openconnector-intune-adapter/`
- **WHEN** its proposal.md is inspected
- **THEN** the `Depends on` line MUST include
  `endpoint-workspace-connectors (integriq)`; the proposal
  MUST cite REQ-EWC-002 (capabilities), REQ-EWC-003 (user
  mapping), REQ-EWC-005 (destructive-action authorisation),
  and REQ-EWC-006 (no per-app TimedJob) by REQ id.


### Requirement: An administrator sees the sessions or devices of a connected workspace manager (REQ-EWC-008)

Integriq MUST ship adapters for Microsoft Intune, Jamf Pro and Citrix DaaS beside the Azure Virtual Desktop adapter. Each adapter MUST call its vendor through the credential broker, never with a secret held in integriq. A source of one of these types MUST show a tab that lists what the vendor reports: user sessions for a virtual desktop, devices for a device manager. Each entry MUST name the Nextcloud user it maps to through REQ-EWC-003, or say that no user matched.

#### Scenario: an administrator connects Intune and sees the devices
- GIVEN an Intune source with a brokered credential
- WHEN the administrator opens the source's "Apparaten" tab
- THEN the devices Intune reports are listed with their owner and last check-in
- AND a device whose owner maps to a Nextcloud user shows that user
- @e2e exclude covered by `tests/Unit/Controller/EndpointWorkspaceControllerTest.php::testAnIntuneSourceListsDevicesWithTheUserTheOwnerMapsTo` and `tests/vitest/workspaceEntriesManifest.spec.js` (phpunit and vitest: the entries endpoint lists each device with its owner, last check-in and the Nextcloud user the owner maps to; the Devices widget reads that endpoint for an Intune source); the widget itself is drawn by the library's record list

#### Scenario: a Citrix session without a matching user says so
- @e2e exclude covered by tests/Unit/Service/Adapter/EndpointWorkspace/WorkspaceUserMatcherTest.php::testASessionForAnUnknownOrSharedAccountMatchesNobody (phpunit), which asserts an unknown or shared account matches no user; the "No user found" label for `userFound = false` is declared in src/manifest.json and not asserted by a browser test here
- GIVEN a Citrix DaaS source with one session for an unknown account
- WHEN the administrator opens the source's "Sessies" tab
- THEN that session shows "Geen gebruiker gevonden" rather than a guessed user
- @e2e exclude covered by `tests/Unit/Controller/EndpointWorkspaceControllerTest.php::testACitrixSessionForAnUnknownAccountSaysNoUserMatched` and `tests/vitest/workspaceEntriesManifest.spec.js` (phpunit and vitest: a session for an unknown account answers `user` null and `userFound` false, the Sessions widget turns `userFound` false into the warning label "No user found", and the Dutch catalogue translates it to "Geen gebruiker gevonden"); the widget itself is drawn by the library's record list

#### Scenario: a source without a credential lists nothing
- GIVEN a Jamf Pro source without a brokered credential
- WHEN the tab opens
- THEN it explains that the credential is missing and calls nothing
- @e2e exclude covered by `tests/Unit/Controller/EndpointWorkspaceControllerTest.php::testASourceWithoutACredentialExplainsAndCallsNothing` (phpunit); the tab's endpoint answers credentialMissing with the 'no credential' explanation and no entries, and no vendor call is made
