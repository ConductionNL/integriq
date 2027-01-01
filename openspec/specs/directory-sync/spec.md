# directory-sync Specification

## Purpose
Integriq keeps Nextcloud's users and groups in step with the customer's
directory, continuously rather than at login, so a membership that ends
somewhere else ends here. Round 4 discovery cluster 33, candidates
C-access-and-privacy-82 (matrix hole), C-integrations-34 and C-integrations-21,
number 7 of the twenty-five loudest.

## Requirements

### Requirement: A directory connection synchronises users and groups (REQ-DS-001)

Integriq MUST offer a directory connection as a source, with a scheduled run
and an on-demand run, that reads users and groups and writes the resulting
memberships through `IGroupManager`. A membership absent from the directory
MUST be removed. Integriq MUST NOT create a user store of its own and MUST
NOT hold a password.

#### Scenario: a membership that ended in the directory ends here
@e2e tests/e2e/directory-sync.spec.ts
- GIVEN a user in the `behandelaars` group and a directory that no longer lists them in it
- WHEN the sync runs
- THEN the Nextcloud membership is removed and the removal is recorded with its run id
- e2e: `tests/e2e/directory-sync.spec.ts`

#### Scenario: a new member arrives without a manual step
@e2e tests/e2e/directory-sync.spec.ts
- GIVEN a directory group that gains a member
- WHEN the scheduled run executes
- THEN the member is in the mapped Nextcloud group and no administrator acted
- e2e: `tests/e2e/directory-sync.spec.ts`

#### Scenario: no second account store
- GIVEN a synchronised user
- WHEN the user record is read
- THEN it is a Nextcloud account and integriq holds no credential for it
- @e2e exclude covered by `tests/Unit/Directory/ScimProvisioningServiceTest.php::testASynchronisedUserIsANextcloudAccountWithNoCredentialKept` (phpunit: the generated password goes to the account manager's `createUser` and nowhere else, the service has no store of its own, and neither the upsert answer nor a later read of the user carries a credential field)

### Requirement: The directory-to-group mapping is declared, not coded (REQ-DS-002)

The mapping from directory groups and attributes onto Nextcloud groups MUST
be configuration on the connection, editable without a release. A mapping
naming a Nextcloud group that does not exist MUST either create it or fail
naming it, according to a declared setting, and MUST NOT silently drop the
membership.

#### Scenario: an administrator maps two directory groups onto one Nextcloud group
@e2e tests/e2e/directory-sync.spec.ts
- GIVEN `OU=Vergunningen` and `OU=Toezicht` mapped onto `behandelaars`
- WHEN the sync runs
- THEN members of both are in `behandelaars` and the mapping is readable on the connection
- e2e: `tests/e2e/directory-sync.spec.ts`

#### Scenario: an unknown target group never fails silently
- GIVEN a mapping onto a Nextcloud group that does not exist and creation turned off
- WHEN the sync runs
- THEN the run fails naming the group, and no membership is dropped
- @e2e exclude covered by `tests/Unit/Directory/GroupMappingResolverTest.php::testUnknownTargetGroupRefusesNamingTheGroup` (phpunit); backend behaviour with no browser surface

### Requirement: SCIM provisioning creates, changes and deactivates accounts (REQ-DS-003)

Integriq MUST expose a SCIM 2.0 endpoint for `Users` and `Groups` that an
identity system calls to create, change and deactivate accounts, gated by its
own credential and rejecting an unauthenticated call before any read. An
authenticated call MUST additionally be authorised for what it writes: holding a
valid credential MUST NOT by itself permit a membership write, and REQ-DS-008 and
REQ-DS-009 constrain every such write. A deactivation MUST disable the Nextcloud
account and MUST NOT delete it.

#### Scenario: a leaver is deactivated the same day
- GIVEN an identity system that sends a SCIM deactivation for a user
- WHEN the call is processed
- THEN the Nextcloud account is disabled, remains present, and the act is recorded
- @e2e exclude covered by `tests/Unit/Directory/ScimProvisioningServiceTest.php::testADeactivationDisablesAndNeverDeletes` and `tests/Unit/Directory/ScimProvisioningServiceTest.php::testADeactivationIsRecorded` (phpunit); backend behaviour with no browser surface

#### Scenario: an unauthenticated SCIM call reads nothing
- GIVEN a SCIM request with no valid credential
- WHEN it arrives
- THEN it is rejected before any user is read and the rejection is logged
- @e2e exclude covered by `tests/Unit/Controller/ScimControllerTest.php::testAnUnauthenticatedCallReadsNothing` (phpunit); backend behaviour with no browser surface

#### Scenario: a valid credential is not by itself permission to write a group
- GIVEN a SCIM request presenting the valid API key of a registered consumer
- WHEN it sends a membership write that REQ-DS-008 or REQ-DS-009 refuses
- THEN the call is refused although the credential is valid
- AND the refusal is distinguishable in the log from an authentication failure
- @e2e exclude covered by `tests/Unit/Controller/ScimControllerTest.php::testAValidCredentialIsNotByItselfPermissionToWriteAGroup` (phpunit); a valid key whose admin-group write is refused answers 403 and logs one refusal line naming the consumer, with none of the credential-failure lines

#### Scenario: a SCIM client pages past the first page (#2116)
- GIVEN 242 accounts and a client that lists `/Users?startIndex=201&count=200`
- THEN the ListResponse carries accounts 201 to 242, `startIndex` 201 and `totalResults` 242
- AND `count=0` answers no resources with `totalResults` 242, the RFC 7644 count probe
- AND a `startIndex` below 1 or not a number is read as 1
- AND a blank `count` takes the default page size, while a `count` that is no number answers 400 with `scimType` `invalidValue`
- @e2e exclude covered by `tests/Unit/Controller/ScimControllerTest.php::testAListPagesWithStartIndexAndCountsEveryMatch` (phpunit); startIndex 201 reaches the list as offset 200 with totalResults 242 (one ScimQuery pages /Users and /Groups), count=0 answers no resources with the total, startIndex abc or 0 reads as 1, a blank count takes the default 100 and count=many answers 400 invalidValue

#### Scenario: a SCIM client leaves out an expensive attribute (#2116)
- GIVEN a client that lists `/Groups?excludedAttributes=members`
- THEN every group resource carries its `id`, `schemas` and `displayName`, and no `members`
- AND `attributes=displayName` returns only `id`, `schemas` and `displayName`, and wins over `excludedAttributes`
- @e2e exclude covered by `tests/Unit/Controller/ScimControllerTest.php::testAttributesAndExcludedAttributesSelectWhatIsReturned` (phpunit); excludedAttributes=members answers id, schemas and displayName only, and attributes=displayName wins over excludedAttributes=displayName

#### Scenario: a SCIM client discovers what the server supports (#2116)
- GIVEN an authorized consumer
- WHEN it reads `/ServiceProviderConfig`, `/ResourceTypes` and `/Schemas`
- THEN it learns that PATCH and the exact filter are supported, bulk, sort, ETag and password change are not, the page ceiling, the `/Users` and `/Groups` endpoints and the attributes each carries
- AND an unauthenticated call to any of them answers 401
- @e2e exclude covered by `tests/Unit/Controller/ScimControllerTest.php::testTheDiscoveryEndpointsDescribeTheServer` (phpunit); ServiceProviderConfig says patch and filter yes, bulk, sort, etag and changePassword no, maxResults 200; ResourceTypes lists /Users and /Groups; Schemas lists both with attributes; without a credential all three answer 401 (testTheDiscoveryEndpointsNeedACredential)

### Requirement: A leaver's open work is reported, never silently dropped (REQ-DS-004)

When a synchronisation or a SCIM call deactivates an account or removes its
last mapped group, integriq MUST report what that account still holds, by
asking the registered consumers rather than by reading their data itself. The
report MUST be visible on the run and MUST name the consumer that answered.
Integriq MUST NOT reassign anything.

#### Scenario: a leaver with a live case list is named
@e2e tests/e2e/directory-sync.spec.ts
- GIVEN a deactivated account that dossiq reports as holding open cases
- WHEN the run finishes
- THEN the run report names the account, the count and the consumer that answered
- e2e: `tests/e2e/directory-sync.spec.ts`

#### Scenario: a consumer that does not answer is recorded as unknown
- GIVEN a consumer that is absent or does not implement the query
- WHEN the run finishes
- THEN the report reads `unknown` for that consumer and does not read zero
- @e2e exclude covered by `tests/Unit/Directory/OpenWorkReporterTest.php::testAnAbsentConsumerReadsUnknownAndNotZero` (phpunit); backend behaviour with no browser surface

### Requirement: A run can be previewed, and a large removal is guarded (REQ-DS-005)

A directory sync MUST support a test run that writes nothing and reports what
it would change, per `synchronization-engine` REQ-011. A run whose removals
exceed the configured deletion ratio MUST stop before writing and report why,
per REQ-010. A stopped run MUST be resumable after an explicit confirmation.

#### Scenario: an administrator sees the changes before they happen
@e2e tests/e2e/directory-sync.spec.ts
- GIVEN a directory whose groups changed
- WHEN a test run executes
- THEN the additions and removals are listed and no membership changed
- e2e: `tests/e2e/directory-sync.spec.ts`

#### Scenario: a directory outage does not empty the groups
- GIVEN a directory answering with a fraction of its users
- WHEN the sync runs and the removals exceed the configured ratio
- THEN the run stops before writing, names the ratio it hit, and nothing is removed
- @e2e exclude covered by `tests/Unit/Directory/DirectorySyncServiceTest.php::testRemovalsOverTheRatioAreGuardedAndNamed` (phpunit); backend behaviour with no browser surface

### Requirement: Every run says what it changed (REQ-DS-006)

Each run MUST write a record carrying its start, its end, the counts of users
and groups read, added, changed and removed, and the per-item failures the
engine isolated under `synchronization-engine` REQ-008. A failed item MUST
NOT abort the run, and MUST be readable afterwards with its reason.

#### Scenario: an administrator reads yesterday's run
@e2e tests/e2e/directory-sync.spec.ts
- GIVEN a completed run with two failed items
- WHEN the run is opened
- THEN its counts and both failures with their reasons are shown
- e2e: `tests/e2e/directory-sync.spec.ts`

#### Scenario: one bad record does not stop the run
- GIVEN a directory entry integriq cannot map
- WHEN the sync runs
- THEN the remaining entries are processed and the bad one is captured with its reason
- @e2e exclude covered by `tests/Unit/Directory/DirectorySyncServiceTest.php::testOneBadRecordDoesNotStopTheRun` (phpunit); backend behaviour with no browser surface

### Requirement: A SCIM call is answered as a named consumer (REQ-DS-007)

Integriq MUST resolve the presented SCIM credential to a specific consumer and MUST
make that identity available to the route handling the call. A call that cannot be
resolved to exactly one consumer MUST be refused. Every accepted call and every
refusal MUST be logged naming the resolved consumer, so that an operator can answer
"who did this" from the log alone.

The resolution MUST NOT be reported to the caller in any form that distinguishes one
failure from another — a refusal remains undifferentiated to the caller while being
fully attributed in the log.

#### Scenario: an accepted call names its consumer in the log
- GIVEN a SCIM request presenting the API key of a registered consumer
- WHEN the call is authorised
- THEN the resolved consumer is available to the route
- AND the log line for the call names that consumer
- @e2e exclude covered by `tests/Unit/Controller/ScimControllerTest.php::testAnAcceptedCallNamesItsConsumerToTheService` and `::testARefusedUserWriteLogNamesTheConsumerButTheBodyDoesNot` (phpunit): the route hands the resolved consumer to the service that writes and logs it, and a logged write names the consumer; backend behaviour with no browser surface

#### Scenario: an unresolvable credential is refused without hinting why
- GIVEN a SCIM request presenting a credential matching no consumer
- WHEN it arrives
- THEN it is refused before any account is read
- AND the response body is identical to the body returned for a missing credential
- AND the refusal is logged
- @e2e exclude covered by `tests/Unit/Controller/ScimControllerTest.php::testAnInvalidCredentialReadsNothing` (phpunit); an unmatched key never reaches the provisioning service, logs one warning, and its 401 body equals the missing-credential body

### Requirement: SCIM MUST NOT write the administrator group (REQ-DS-008)

Integriq MUST refuse any SCIM membership write targeting the Nextcloud `admin`
group, whatever credential the caller presents and whatever the instance's
configuration says. This refusal MUST NOT be configurable, MUST be enforced in the
provisioning service rather than in the controller, and MUST take effect before any
membership is read or written.

The refusal MUST cover both directions: adding a member to `admin`, and removing
members from `admin` by omitting them from a reconciling write.

Scope, stated because the implementation's comment previously overstated it: this
requirement governs the SCIM route. The directory-sync route
(`DirectorySyncService::write()`, driven by an admin-gated controller and a system
background job) writes group membership through `IGroupManager` directly and is not
covered by this assertion. That is a narrower exposure — it needs an administrator
or the system — but it is not closed, and a shared assertion both routes call is
tracked separately rather than assumed here.

#### Scenario: a consumer cannot make itself an administrator
- GIVEN a SCIM request presenting a valid consumer API key
- WHEN it sends a membership write naming the `admin` group and listing a user
- THEN the write is refused before any membership is changed
- AND the user is not added to `admin`
- AND the refusal is logged naming the consumer and the group
- @e2e exclude covered by `tests/Unit/Directory/ScimProvisioningServiceTest.php::testAConsumerCannotMakeItselfAnAdministrator` (phpunit); a write naming admin is refused before the group is looked up, and the one warning line names consumer-1 and the group admin

#### Scenario: a consumer cannot empty the administrator group
- GIVEN a SCIM request presenting a valid consumer API key
- GIVEN an `admin` group with at least one member
- WHEN it sends a reconciling membership write naming `admin` with an empty member list
- THEN the write is refused
- AND every existing member of `admin` remains a member
- @e2e exclude covered by `tests/Unit/Directory/ScimProvisioningServiceTest.php::testAConsumerCannotEmptyTheAdministratorGroup` (phpunit); an empty member list for admin is refused (DirectorySyncRefusalException) before the group is even looked up, so no member is removed

### Requirement: SCIM writes only the groups a connection declares it manages (REQ-DS-009)

Integriq MUST confine a SCIM membership write to the groups declared as managed by
the directory connections configured on the instance — the union of
`managedGroups()` across all directory connections. A write naming a group outside
that set MUST be refused before any membership is changed, and the refusal MUST name
the group so that an operator can see which mapping to extend.

This requirement constrains what a valid caller may do; it does not distinguish
between callers. Confining an individual consumer to a subset of the managed set is
out of scope and requires a permission property on the `consumer` schema.

#### Scenario: an unmanaged group is refused and names itself
- GIVEN a directory connection whose mapping declares `vergunningen` as managed
- GIVEN a SCIM request presenting a valid consumer API key
- WHEN it sends a membership write naming the group `finance`
- THEN the write is refused before any membership is changed
- AND the refusal names `finance`
- AND the refusal is logged naming the consumer
- @e2e exclude covered by `tests/Unit/Directory/ScimProvisioningServiceTest.php::testAnUnmanagedGroupIsRefusedAndNamed` (phpunit); with only vergunningen managed, a write to finance is refused before the group is looked up, and the refusal's group, consumer and detail name finance

#### Scenario: a managed group is written normally
- GIVEN a directory connection whose mapping declares `vergunningen` as managed
- GIVEN a SCIM request presenting a valid consumer API key
- WHEN it sends a membership write naming `vergunningen`
- THEN the membership is reconciled as before this change
- @e2e exclude covered by `tests/Unit/Directory/ScimProvisioningServiceTest.php::testAManagedGroupIsWrittenNormally` (phpunit); with vergunningen declared managed the write reconciles: dana is added, nobody removed, and the write reports true

#### Scenario: no configured connection means no writable group
- GIVEN an instance with no directory connection configured
- GIVEN a SCIM request presenting a valid consumer API key
- WHEN it sends any membership write
- THEN the write is refused
- AND no group is created or modified
- @e2e exclude covered by `tests/Unit/Directory/ScimProvisioningServiceTest.php::testNoConfiguredConnectionRefusesEveryWrite` (phpunit); with no managed group declared the write is refused before any group is looked up
