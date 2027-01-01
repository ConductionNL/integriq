# document-cms-connectors Specification

## Purpose

Document/CMS vendors (SharePoint, OneDrive, Google Drive, Alfresco, Box, etc.)
register as `IntegrationProvider`s under `lib/Service/Adapter/DocumentCms/`,
each extending the shared `AbstractCategoryAdapterProvider`
(`lib/Service/Adapter/AbstractCategoryAdapterProvider.php`).
`SharePointOnlineAdapter` (`lib/Service/Adapter/DocumentCms/SharePointOnlineAdapter.php`)
is the reference implementation, proving `document-list`/`document-fetch`
against Microsoft Graph's `drive` API. To add the next vendor: create a new
class extending `AbstractCategoryAdapterProvider`, implement the
`IntegrationProvider` metadata methods plus vendor-specific document
list/fetch methods via `brokeredRequest()`, and register it in
`Application::registerIntegrationProviders()`.

KNOWN GAP: the reference adapter persists fetched documents into Nextcloud's
own Files storage (`IRootFolder`), not into a dedicated docudesk
attachment-ingestion endpoint — no such public route currently exists in the
docudesk app. Wiring a real docudesk hand-off is deferred as a follow-up, not
invented against a route that doesn't exist. The remaining named vendors
stay explicit backlog (see
`openspec/changes/archive/2026-09-29-connector-category-adapter-scaffolding`).

## Requirements

### Requirement: Document/CMS connector adapters SHALL register through the integration registry per ADR-019 and target EXTERNAL document systems only (REQ-DCC-001)

Document/CMS connector adapters MUST register through the integration
registry per ADR-019 and target external document systems only.
Every adapter for an external document-management or
content-management system — Microsoft SharePoint Online,
SharePoint Server, Microsoft OneDrive (business + consumer),
Google Drive (workspace + consumer), Alfresco, OpenText
Documentum, M-Files, Box, Hyland OnBase, Nuxeo, and the
NL government surfaces VIP-files (per VNG GEMMA) and NLX
brokered document services — MUST be implemented as an
`IntegrationProvider` registered through OR's integration
registry per ADR-019. Adapter classes MUST live under
`lib/Service/Adapter/DocumentCms/`.

This spec scopes EXTERNAL DMS connectors only. Any document
storage on the Conduction side MUST be consumed from docudesk
per ADR-022; integriq MUST NOT re-implement file storage,
metadata indexing, or retention. A document fetched from
SharePoint and persisted on the Conduction side lands as a
docudesk attachment via the existing docudesk file API; the
DCC adapter is the transport, docudesk is the home.

#### Scenario: Reviewer confirms no Conduction-side document store in integriq

- **GIVEN** the integriq codebase under
  `lib/Service/Adapter/DocumentCms/`
- **WHEN** scanned for persistence calls into
  `OCP\Files\IRootFolder`, `OCA\OpenRegister\Db\FileMapper`,
  or any locally authored `Document*Mapper` class
- **THEN** no such calls SHALL exist; documents that need to
  land on the Conduction side MUST go through docudesk's file
  API (per ADR-022).
- @e2e exclude a review checklist, not a behaviour. It asks a REVIEWER to confirm something about SIBLING APPS' source, which is neither a DOM behaviour nor even a fact about this repository

#### Scenario: Reviewer confirms no per-app DMS HTTP client in sibling apps

- **GIVEN** any sibling app's `lib/Service/` tree
- **WHEN** scanned for `Microsoft\Graph\\*`, `Google\Service\Drive`,
  `Box\\*`, `Alfresco\\*`, or any SharePoint REST client
- **THEN** no such imports SHALL exist; DMS access MUST route
  through integriq by integration slot slug.
- @e2e exclude a review checklist, not a behaviour. It asks a REVIEWER to confirm something about SIBLING APPS' source, which is neither a DOM behaviour nor even a fact about this repository

### Requirement: Each DCC adapter manifest entry SHALL declare the four canonical capabilities — file-crud, metadata-sync, search-federation, acl-bridging — with explicit support flags (REQ-DCC-002)

Every DCC adapter MUST publish a manifest entry per ADR-024
(extending the REQ-DIC-002 shape) with `category: document-cms`
and a `capabilities[]` array drawn from the canonical set:

| Capability | Meaning | Typical underlying API |
|---|---|---|
| `file-crud` | Create, read, update, delete files in the remote DMS | SharePoint Files API, Drive Files API, Alfresco CMIS |
| `file-versioning` | Read version history; read previous versions; create new versions | DMS-native version endpoints |
| `metadata-sync` | Read + write document properties (title, author, tags, content type, custom fields) | DMS property/property-bag APIs |
| `search-federation` | Issue federated search queries against the remote DMS and return normalised hits | DMS search APIs (KQL, Drive query, CMIS Query Language) |
| `acl-bridging` | Read remote ACLs and surface them as OR RBAC subjects/groups; OPTIONALLY translate Conduction-side RBAC writes into remote ACL changes when the operator opts in | DMS permission APIs |
| `event-subscribe` | Subscribe to remote change events (file added/modified/deleted/permission-changed) | Graph change-notifications, Drive push, CMIS browser events |
| `checkin-checkout` | Acquire/release editing locks on remote files | DMS lock/unlock endpoints |

Capabilities a given DMS does not support MUST be omitted —
adapters MUST NOT claim a capability they cannot fulfil. The
manifest validator MUST reject any unknown capability literal.

#### Scenario: A SharePoint adapter declares the full canonical capability set

- **GIVEN** the SharePoint adapter manifest entry
- **WHEN** inspected
- **THEN** `capabilities[]` SHALL include `file-crud`,
- @e2e exclude a static or manifest-shape assertion, not a DOM behaviour
  `file-versioning`, `metadata-sync`, `search-federation`,
  `acl-bridging`, `event-subscribe`, `checkin-checkout`.

#### Scenario: An NLX-brokered adapter omits capabilities it cannot fulfil

- **GIVEN** the NLX adapter manifest entry, which fronts a
  read-only brokered service
- **WHEN** inspected
- **THEN** `capabilities[]` SHALL include `file-crud` (read
  only — verified by the adapter's REQ-DCC-005 read-only flag),
  `metadata-sync` (read only), `search-federation`; and MUST
  NOT include `acl-bridging` (NLX does not surface upstream
  ACLs) or `checkin-checkout`.
- @e2e exclude the adapter this names does not exist. Verified 2026-09-07: each connector family ships exactly ONE reference adapter (Saas: Microsoft365Adapter, DocumentCms: SharePointOnlineAdapter, EndpointWorkspace: AzureVirtualDesktopAdapter, DataInfra: S3Adapter), and no file under lib/ carries the adapter named here. The scenario is forward-looking rather than unmet

### Requirement: ACL bridging SHALL be read-by-default; write-side ACL propagation is opt-in per source (REQ-DCC-003)

ACL bridging MUST be read-by-default. Per ADR-005 (security) and ADR-022 (apps consume OR
abstractions), ACL bridging MUST default to read-only — the
adapter surfaces remote ACLs as OR RBAC subjects so a sibling
app can render "Jan has read access in SharePoint" without
modifying the remote DMS. Write-side propagation
(Conduction-side RBAC change → remote ACL change) is OPT-IN
per `Source` record via an `aclWriteBack: boolean` setting on
the source's configuration JSON (stored in integriq, not
in any sibling app).

When `aclWriteBack: false` (the default), any caller invoking
the adapter's `setRemoteAcl()` method MUST receive a
`AclWriteDisabledException` and the call MUST NOT mutate
remote state. The adapter MUST log the rejected attempt
through integriq's existing CallLog.

#### Scenario: Default source rejects ACL write-back

- **GIVEN** a freshly configured SharePoint source with no
  `aclWriteBack` override
- **WHEN** a sibling app invokes `setRemoteAcl(...)` via the
  adapter
- **THEN** the call MUST throw `AclWriteDisabledException`;
  **AND** an entry MUST land in the existing integriq
  `CallLog` table with outcome `rejected-acl-write-disabled`.
- @e2e exclude driving this needs the external SaaS tenant the adapter talks to. The e2e instance has no such credentials and no such account, so the call cannot be made from a browser session

#### Scenario: Operator opts in and ACL write-back succeeds

- **GIVEN** an operator sets `aclWriteBack: true` on the source
- **WHEN** the same `setRemoteAcl(...)` call runs
- **THEN** the remote DMS MUST receive the ACL change; **AND**
- @e2e exclude driving this needs the external SaaS tenant the adapter talks to. The e2e instance has no such credentials and no such account, so the call cannot be made from a browser session
  the audit trail on the source MUST record the operator who
  enabled write-back and the date of enablement.

### Requirement: Search federation SHALL normalise hits into a shared result envelope so multiple DMS can be queried side-by-side (REQ-DCC-004)

Search federation MUST normalise hits into a shared result envelope.
A sibling app issuing a federated search against multiple DMS
sources at once MUST receive a uniform result shape regardless
of underlying API. Each hit MUST carry:

| Field | Type | Purpose |
|---|---|---|
| `sourceSlug` | string | Which integriq source returned the hit |
| `remoteId` | string | The DMS's native identifier |
| `title` | string | Document title |
| `mimeType` | string | Normalised MIME type |
| `sizeBytes` | integer or null | File size when known |
| `modifiedAt` | date-time | Remote last-modified timestamp |
| `modifiedByLabel` | string or null | Best-available actor label (display name); MUST NOT contain a credential |
| `path` | string or null | Remote path/folder reference (best-effort) |
| `previewUrl` | string (URL) or null | URL into the remote DMS for preview |
| `snippet` | string or null | Search-engine-generated excerpt |
| `score` | number (0..1) | Normalised relevance score across sources |

Adapter authors MUST implement the per-DMS hit-to-envelope
mapping; consuming apps MUST consume only this normalised
shape. Per ADR-022, the normalisation logic lives in
integriq (one place per DMS) — sibling apps MUST NOT
reach into DMS-native response shapes.

#### Scenario: Federated query across two DMS returns one merged envelope shape

- **GIVEN** an operator has configured both a SharePoint and an
  Alfresco source
- **WHEN** a sibling app issues a federated search for
  `"contract addendum"` across both
- **THEN** every returned hit MUST conform to the envelope
  above regardless of source; `sourceSlug` MUST distinguish
  the two; `score` MUST be normalised to `0..1` so the
  caller can merge-sort.
- @e2e exclude driving this needs the external SaaS tenant the adapter talks to. The e2e instance has no such credentials and no such account, so the call cannot be made from a browser session

### Requirement: Each adapter SHALL declare a `readOnly` posture per source so reviewers can audit blast radius (REQ-DCC-005)

Per ADR-005, the adapter manifest entry MUST declare a
`defaultReadOnly: boolean` field. Per-source overrides live on
the integriq source record's configuration JSON. When
`readOnly: true`, the adapter MUST reject every method whose
effect on the remote system is mutative
(`createFile`, `updateFile`, `deleteFile`, `setMetadata`,
`setRemoteAcl`, `checkOut`, `checkIn`, `subscribe` when the
subscribe creates remote state) with a
`ReadOnlySourceException`.

This gives operators a one-line audit answer: "what is the
blast radius of this source?" If `readOnly: true`, the answer
is "nothing — read-only by construction." If `readOnly: false`,
the answer is the list of mutative methods the adapter exposes,
which is itself derivable from the manifest's `capabilities[]`.

#### Scenario: A read-only NLX source rejects write attempts

- **GIVEN** an NLX source configured with `readOnly: true`
  (the default for NLX adapters)
- **WHEN** any caller invokes `createFile(...)` via the adapter
- **THEN** the call MUST throw `ReadOnlySourceException`; **AND**
  no remote-side state SHALL change; **AND** the rejection MUST
  land in CallLog.
- @e2e exclude the adapter this names does not exist. Verified 2026-09-07: each connector family ships exactly ONE reference adapter (Saas: Microsoft365Adapter, DocumentCms: SharePointOnlineAdapter, EndpointWorkspace: AzureVirtualDesktopAdapter, DataInfra: S3Adapter), and no file under lib/ carries the adapter named here. The scenario is forward-looking rather than unmet

### Requirement: Documents persisted on the Conduction side from a DCC adapter SHALL land as docudesk attachments referenced by URI, never as integriq-owned files (REQ-DCC-006)

Documents persisted on the Conduction side MUST land as docudesk attachments.
When a sibling app's workflow needs to retain a document
fetched from an external DMS (rather than streaming on demand),
the persistence MUST go through docudesk's existing file API
per ADR-022. The DCC adapter's job ends at returning the file
contents + the normalised metadata envelope; persistence is the
caller's choice and the caller routes it through docudesk.

The OR object that retained the document MUST reference the
docudesk attachment by URI; the DCC adapter MUST NOT store the
bytes anywhere itself beyond the request-scoped transfer buffer.

#### Scenario: A workflow stores a SharePoint contract as a docudesk attachment

- **GIVEN** a workflow that fetches a contract PDF from
  SharePoint via the adapter
- **WHEN** the workflow persists the file
- **THEN** the file bytes MUST be POSTed to docudesk's file
  endpoint; the OR object MUST carry a docudesk URI; no file
  bytes SHALL be written under integriq's app data or
  any integriq-owned table.
- @e2e exclude driving this needs the external SaaS tenant the adapter talks to. The e2e instance has no such credentials and no such account, so the call cannot be made from a browser session

### Requirement: Individual per-DMS adapters are explicitly out of scope for this spec — each adapter MUST ship in its own `add-openconnector-{slug}-adapter` change (REQ-DCC-007)

Individual per-DMS adapter implementations MUST be out of scope for this spec.
Per the same pattern as REQ-DIC-007, individual DMS adapter
implementations (e.g. SharePoint, Alfresco, NLX, VIP-files)
MUST land as separate openspec changes named
`add-openconnector-{slug}-adapter`, each consuming this spec
by REQ reference. Per-adapter changes MUST cite REQ-DCC-001
through REQ-DCC-006 in their proposal and MUST NOT re-derive
the category-level contract.

#### Scenario: A new SharePoint adapter change references this spec

- **GIVEN** a new change folder
  `openspec/changes/add-openconnector-sharepoint-adapter/`
- **WHEN** its proposal.md is inspected
- **THEN** the `Depends on` line MUST include
  `document-cms-connectors (integriq)` and
  `docudesk` (for the persistence path); the proposal MUST
  cite REQ-DCC-002 (capabilities), REQ-DCC-004 (search
  envelope), and REQ-DCC-006 (docudesk persistence) by REQ id.
- @e2e exclude a review checklist, not a behaviour. It asks a reviewer to read the proposal.md of a change folder that does not exist (`add-openconnector-sharepoint-adapter`), so there is no code path or screen to drive. Checked 2026-12-30: SharePoint work landed as the archived change `2026-11-24-connectors-sharepoint-publication-intake`, not under that name

### Requirement: An administrator sets up SharePoint to publication intake from the Store (REQ-SPPI-001)

The SharePoint card in the Marketplace MUST offer a setup that picks a brokered
credential, a site found by search, a document library, a folder and an
OpenCatalogi catalogue, each loaded live from Graph or OpenRegister. Saving
MUST create one source, one synchronization and one mapping from the
`sharepoint-publications` set, and MUST NOT store a secret in any of them.

#### Scenario: a Woo coordinator's library is connected
@e2e tests/e2e/sharepoint-publications.spec.ts
- GIVEN an administrator with a brokered Graph credential and a SharePoint site "Woo verzoeken"
- WHEN they open the SharePoint card, choose "Route to publications", search "Woo", pick the site, the "Dossiers" library, its "Gereed" folder and the Woo catalogue, and save
- THEN a source, a synchronization and a mapping exist, and the source holds a broker reference and no secret
- e2e: `tests/e2e/sharepoint-publications.spec.ts`

#### Scenario: Graph refuses the site search
@e2e tests/e2e/sharepoint-publications.spec.ts
- GIVEN a credential without permission to list sites
- WHEN the administrator searches for a site
- THEN the dialog names the missing Graph permission and creates nothing
- e2e: `tests/e2e/sharepoint-publications.spec.ts`

### Requirement: Each dossier folder becomes a draft publication with its documents (REQ-SPPI-002)

A run MUST write one OpenCatalogi `publication` per subfolder of the chosen
folder, with `title` from the dossier's title column or the folder name, and
MUST attach every file in the subfolder to that publication object. The
mapping MUST NOT write `publicationDate`. The origin identity MUST be the
SharePoint item id, so a renamed folder updates the same publication.

#### Scenario: a dossier arrives as a draft with two documents
@e2e tests/e2e/sharepoint-publications.spec.ts
- GIVEN a subfolder "Woo-2026-014" holding a besluit and an inventarislijst
- WHEN the synchronization runs from cron
- THEN one publication titled from the dossier exists in the Woo catalogue with both documents attached and no publication date
- e2e: `tests/e2e/sharepoint-publications.spec.ts`

#### Scenario: nothing goes live without an editor
- GIVEN a SharePoint dossier with a filled "publicatiedatum" column
- WHEN it is imported
- THEN the publication has no `publicationDate`, and it is not visible on the public catalogue
- @e2e exclude covered by `tests/Unit/Service/Adapter/SharePointPublicationSetTest.php::testTwoDossiersBecomeTwoDraftPublications` (phpunit); the fixture dossier's publicatiedatum column is filled and the mapped publication carries neither publicationDate nor published, so it stays a draft off the public catalogue

#### Scenario: a cron run keeps the files
- GIVEN a synchronization run with no signed-in user
- WHEN it fetches the documents
- THEN every document is attached to its publication, and none is written to a person's Files folder
- @e2e exclude a cron-context run; covered by an integration test on the synchronization

### Requirement: The legacy SharePoint Woo template is marked deprecated (REQ-SPPI-003)

The configuration import MUST mark every entry from
`configurations/sharepoint-woo/` as deprecated, name the
`sharepoint-publications` set as its replacement, and warn before importing
it.

#### Scenario: an administrator is steered to the new set
@e2e tests/e2e/sharepoint-publications.spec.ts
- GIVEN the configuration import screen
- WHEN an administrator selects the SharePoint Woo template
- THEN the import warns that it is deprecated and names the SharePoint to publication set
- e2e: `tests/e2e/sharepoint-publications.spec.ts`

### Requirement: A fetched chat message comes with its conversation (REQ-DCC-010)

A fetch of a chat message hit SHALL answer, besides the message, a `thread`
with `platform`, `conversation` (`id`, `name`, `kind`), `participants` (each
`id` and `label`) and `messages` (each `id`, `at`, `actorLabel`, `text`,
`isHit`), holding up to `context` messages before and after the hit (default
5, maximum 25, a larger value refused). The `content` SHALL be a plain text
transcript of that thread with the hit marked. The thread SHALL be read with
the same grant as the hit.

#### Scenario: a Teams channel message keeps its conversation
- GIVEN a Teams channel hit "Stationsplein: planning aanbesteding" with 8 messages before it and 3 after it
- WHEN dossiq fetches it with context 5
- THEN the answer carries the channel name, its members, the 5 messages before, the 3 after and the hit marked, and the content is a transcript in that order
- @e2e exclude covered by `tests/Unit/Service/Adapter/Microsoft365AdapterThreadTest.php::testAChannelHitComesWithItsThread` (phpunit); the recorded Stationsplein channel thread with context 5 answers the channel, its three members, nine messages (5 before, the hit marked, 3 after) in time order, and a text/plain transcript; backend behaviour with no browser surface

#### Scenario: system and deleted messages stay out
- GIVEN a chat whose neighbouring messages include a member-added event and a deleted message
- WHEN the hit is fetched
- THEN neither appears in `messages`: system messages and deleted messages are never part of a thread
- @e2e exclude covered by `tests/Unit/Service/Adapter/Microsoft365AdapterThreadTest.php::testSystemAndDeletedMessagesAreDropped` (phpunit); backend behaviour with no browser surface

#### Scenario: an oversized context is refused
- GIVEN a fetch with context 100
- WHEN it is dispatched
- THEN the result is the error `context-too-large` naming the maximum 25, and nothing is fetched
- @e2e exclude a validation; covered by PHPUnit `DocumentFetchRequestedListenerTest::testAContextAboveTheMaximumIsRefused`

### Requirement: Nextcloud Talk is a searchable source, as the requesting person (REQ-DCC-011)

When Talk is installed, `DocumentSearchRequestedEvent` SHALL search Talk
messages as the requesting person through Talk's unified search provider, so
only conversations that person is in can match, and answer them as REQ-DCC-004
hits with `entityType` `chatMessage`, `platform` `nextcloud-talk`,
`conversationId` and a handle. A fetch of a Talk hit SHALL first confirm
through Talk that the person is still a participant, and SHALL answer
`not-a-participant` with no messages when they are not.

#### Scenario: an officer finds a Talk discussion about a project
- GIVEN Talk installed, and the officer in a conversation "Project Stationsplein" with a message "offerte Stationsplein ontvangen"
- WHEN she searches "Stationsplein"
- THEN a hit with platform `nextcloud-talk`, the conversation name and the message time comes back, and fetching it returns the conversation's participants and the messages around it as REQ-DCC-010 describes
- @e2e exclude covered by `tests/Unit/Service/Chat/TalkMessageSourceInstalledTest.php::testAnOfficerFindsATalkDiscussionAboutAProject` (phpunit, Talk doubled); the search answers a hit with platform nextcloud-talk, the conversation name and the message time, and fetching it gives both participants and the messages on each side of the hit. `TalkMessageSourceTest::testATalkHitIsFoundAndFetchedWithItsThread` asserts the same against the real Talk classes where Talk is installed

#### Scenario: a conversation the officer left is not read
- GIVEN a Talk hit in a conversation the officer has since left
- WHEN she fetches it
- THEN the answer is `not-a-participant` and carries no messages
- @e2e exclude covered by `tests/Unit/Service/Chat/TalkMessageSourceInstalledTest.php::testAPersonWhoLeftIsRefusedBeforeAnyMessageIsRead` (phpunit); answer not-a-participant, no comment is read

#### Scenario: Talk is not installed
- GIVEN Talk not installed
- WHEN dossiq searches both platforms
- THEN the Talk part answers the notice `talk-not-installed` and no hits, and the Teams hits come back unaffected
- @e2e exclude covered by `tests/Unit/Service/Chat/TalkMessageSourceTest.php::testTalkAbsentGivesANotice` (phpunit); notice talk-not-installed, no Talk hits, the Teams hits come back unchanged

### Requirement: A Microsoft 365 source answers a document search across files, mail and chat (REQ-DCC-008)

A Microsoft 365 source MUST answer a search for terms in a date range over drive items, mail and chat messages, as REQ-DCC-004 hits with `entityType` and a handle that fetches the hit. It MUST search files with the source's application grant and mail and chat with the person's delegated grant, with a notice when that person has none. It MUST answer at most the requested number of hits plus a count of the rest, and `not-permitted` naming the missing permission when Microsoft 365 refuses.

#### Scenario: a Woo officer searches for a project name
- GIVEN a Microsoft 365 source with an application grant and the officer's own delegated grant
- WHEN she searches "Stationsplein" from 2025-01-01 to 2026-06-30
- THEN she gets a SharePoint document, a mail and a Teams message as hits with name, location, date and snippet, each with a fetch handle
- @e2e exclude covered by `tests/Unit/Service/Adapter/Microsoft365DelegatedSearchTest.php::testAPersonWithAGrantGetsFileMailAndChatHits` (phpunit); file, mail and chat hits come back with handles

#### Scenario: no delegated grant
- GIVEN an officer who never connected her own Microsoft account
- WHEN she searches
- THEN she gets file hits and a notice that mail and chat need her own grant
- @e2e exclude covered by `tests/Unit/Service/Adapter/Microsoft365DelegatedSearchTest.php::testAPersonWithoutAGrantGetsFileHitsAndTheNotice` (phpunit); file hits and the notice `delegated-grant-missing`

### Requirement: A sibling app searches and fetches through typed commands (REQ-DCC-009)

Integriq MUST offer `DocumentSearchRequestedEvent` and `DocumentFetchRequestedEvent` that resolve the calling app's linked Microsoft 365 connection, run for a named person, and answer in the result slot without a Nextcloud session. A fetch MUST return the file name, type and content of the hit, and integriq MUST keep no copy.

#### Scenario: dossiq adds a found document to the case
- GIVEN dossiq's search returned a SharePoint document hit
- WHEN dossiq dispatches the fetch with that handle
- THEN it receives the document's name, type and content, and no file remains in integriq
- @e2e exclude covered by `tests/Unit/EventListener/DocumentSearchAndFetchListenerTest.php::testAFetchHandsOverTheFileAndLeavesAnUnknownHandleUnhandled` (phpunit); the fetch hands over the file
