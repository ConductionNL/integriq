# accounting-source-pull (delta)

## ADDED Requirements

### Requirement: A sibling app's accounting-source pull runs the linked source's pull flow (REQ-ASP-001)

integriq MUST answer the typed command `OCA\Integriq\Event\AccountingSourcePullRequestedEvent`
(ADR-041) without provider code: it resolves the app's declared connection to its linked source,
refuses a disabled source or one without `configuration.pullFlow`, and otherwise starts a normal,
inspectable run of that flow with the pull (`app`, `connection`, `cursor`, `periodFrom`, `periodTo`,
`pageLimit` when the caller bounds its page, and `masterData` false for a later page of a batch that
already holds the ledgers and relations)
in the run context under `pull` (a flow reads it with `set-fields` `compute` `{"var": "context.pull"}`). The answer is the object the run leaves at `answer` on its token, else at `answer` on its last item (no flow step can write the token, and a finished run's items are its last step's output):
the `AuditfileParser` exchange shape plus `nextCursor`, `complete`, `balances` and `findings`. A run
that fails, or ends without an answer, refuses with `pull-failed` or `no-answer`; the sibling app
then records a finding and posts nothing.

#### Scenario: The pull answers with what the flow left on its token
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testThePullAnswersWithWhatTheFlowLeftOnItsToken` (phpunit)
- GIVEN a connection linked to an enabled source whose `configuration.pullFlow` names a flow
- WHEN shillinq dispatches the pull with cursor 10 for January
- THEN integriq runs that flow with `pull.cursor` 10 and the period in its context
- AND answers with the run's `token.answer`
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testThePullAnswersWithWhatTheFlowLeftOnItsToken` (phpunit); the run gets the pull in its context and its token answer is the answer

#### Scenario: The pull answers with the run's last item
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testThePullAnswersWithTheRunsLastItem` (phpunit)
- GIVEN the pull flow ends with one item carrying `answer` and leaves its token empty
- WHEN shillinq dispatches the pull
- THEN integriq answers with that item's `answer`
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testThePullAnswersWithTheRunsLastItem` (phpunit); an empty token falls back to the last item's answer

#### Scenario: A package names its pull flow by slug
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testAPackageNamesItsPullFlowBySlug` and `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testASlugThatResolvesToNoFlowEndsThePullAsFailed` (phpunit)
- GIVEN a source whose `configuration.pullFlow` is the slug `eboekhouden-pull`, as the package ships it
- WHEN shillinq dispatches the pull
- THEN integriq resolves that slug to the imported flow's uuid in the source's organisation and runs that flow
- AND a slug that resolves to no flow ends the pull with `pull-failed`, never another flow
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testAPackageNamesItsPullFlowBySlug`; `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testASlugThatResolvesToNoFlowEndsThePullAsFailed` (phpunit); a slug resolves to the imported flow, an unresolved one ends as pull-failed

#### Scenario: A source without a pull flow refuses
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testRefusalsRunNoFlow` (phpunit)
- GIVEN a connection linked to a source without `configuration.pullFlow`
- WHEN shillinq dispatches the pull
- THEN the command is refused with `no-pull-flow` and no flow runs
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testRefusalsRunNoFlow` (phpunit); no pull flow refuses without running a flow

#### Scenario: A failed run refuses
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testAFailedRunRefuses` (phpunit)
- GIVEN the pull flow's run fails
- WHEN shillinq dispatches the pull
- THEN the command is refused with `pull-failed`
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testAFailedRunRefuses` (phpunit); a failed run refuses with pull-failed

#### Scenario: A bounded pull hands its page limit to the flow
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testABoundedPullHandsItsPageLimitToTheFlow` and `tests/Unit/Configuration/EBoekhoudenShillinqPackageTest.php::testThePullsPageLimitSizesTheMutationPage` (phpunit)
- GIVEN shillinq dispatches the pull with cursor 500 and page limit 25
- WHEN integriq runs the pull flow
- THEN the run context holds `pull.pageLimit` 25
- AND the e-Boekhouden pull flow reads one mutation page of at most 25 after cursor 500
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testABoundedPullHandsItsPageLimitToTheFlow`; the flow reading one page of at most the limit by `tests/Unit/Configuration/EBoekhoudenShillinqPackageTest.php::testThePullsPageLimitSizesTheMutationPage` (phpunit); pull.pageLimit reaches the run context and sizes the mutation page

#### Scenario: A direct run without a pull ends as an error
- @e2e exclude covered by `tests/Unit/Configuration/EBoekhoudenShillinqPackageTest.php::testARunWithoutAPullEndsAsAnError` (phpunit)
- GIVEN the e-Boekhouden pull flow is started directly, without `context.pull`
- WHEN it runs
- THEN it ends as a failed run whose message says it needs `context.pull`
- AND it reads its settings and calls the source not at all
- @e2e exclude covered by `tests/Unit/Configuration/EBoekhoudenShillinqPackageTest.php::testARunWithoutAPullEndsAsAnError` (phpunit); the flow routes a missing context.pull to an error end naming it, before any read

#### Scenario: A later page of a batch skips the ledgers and relations
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testALaterPageSaysItHoldsTheMasterData` and `tests/Unit/Configuration/EBoekhoudenShillinqPackageTest.php::testALaterPageSkipsTheMasterData` (phpunit)
- GIVEN shillinq has read the first page of a batch
- WHEN it dispatches the next page with `reads` `mutations`
- THEN the run context holds `pull.masterData` false
- AND the e-Boekhouden pull flow reads the ledger list only for the ledger codes, maps no ledger, reads no relation and no relation detail
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testALaterPageSaysItHoldsTheMasterData`; the flow side by `tests/Unit/Configuration/EBoekhoudenShillinqPackageTest.php::testALaterPageSkipsTheMasterData` (phpunit); masterData false reaches the context and the flow skips the master data

#### Scenario: The pull carries the linked source's pull settings
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testThePullCarriesTheLinkedSourcesPullSettings` (phpunit)
- GIVEN the linked source's `configuration.pullSettings` holds `administration` `4711`
- WHEN a sibling app pulls
- THEN the run context holds `pull.sourceSettings.administration` `4711`
- AND a source without pull settings adds no `sourceSettings`
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testThePullCarriesTheLinkedSourcesPullSettings` (phpunit); sourceSettings reaches the context

#### Scenario: The e-Boekhouden pull refuses to read without an administration
- @e2e exclude covered by `tests/Unit/Configuration/EBoekhoudenShillinqPackageTest.php::testTheAdministrationComesFromTheSourceOrTheRunRefuses` (phpunit)
- GIVEN neither the linked source's pull settings nor the overlay name an administration
- WHEN the e-Boekhouden pull flow runs
- THEN it ends at `no-administration` (`openregister.end`, error) before any call to the source
- AND no source reference is stamped with a placeholder administration
- @e2e exclude covered by `tests/Unit/Configuration/EBoekhoudenShillinqPackageTest.php::testTheAdministrationComesFromTheSourceOrTheRunRefuses` (phpunit); no administration ends the flow as an error before any read

#### Scenario: A mutation without an entry number keeps its id as transaction id
- @e2e exclude covered by `tests/Unit/Configuration/EBoekhoudenShillinqPackageTest.php::testTheTransactionIdFallsBackToTheMutationId` (phpunit)
- GIVEN an e-Boekhouden mutation whose `entryNumber` is an empty string
- WHEN it is mapped
- THEN its `transactionId` is the mutation `id`
- AND a mutation with an entry number keeps the entry number
- @e2e exclude covered by `tests/Unit/Configuration/EBoekhoudenShillinqPackageTest.php::testTheTransactionIdFallsBackToTheMutationId` (phpunit); an empty entry number falls back to the mutation id

#### Scenario: The pull carries the records the caller already holds
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testThePullCarriesTheRecordsTheCallerHolds` (phpunit)
- GIVEN shillinq dispatches the pull with `known` `{"e-boekhouden:4711:relation:201": "<hash>"}`
- WHEN integriq runs the pull flow
- THEN the run context holds `pull.known` with that entry
- AND an entry whose reference or hash is not a non-empty string is left out, and an empty map adds no `known`
- @e2e exclude covered by `tests/Unit/Service/AccountingSource/AccountingSourcePullServiceTest.php::testThePullCarriesTheRecordsTheCallerHolds` (phpunit); known reaches the context, malformed entries and an empty map add nothing

#### Scenario: The e-Boekhouden pull reads a relation's detail only when it is new or changed
- @e2e exclude covered by `tests/Unit/Configuration/EBoekhoudenShillinqPackageTest.php::testOnlyNewOrChangedRelationsAreRead` and `tests/Unit/Configuration/EBoekhoudenShillinqPackageTest.php::testARelationCarriesItsListHash` (phpunit)
- GIVEN the relation list holds relations 201 and 202, and the pull's `known` holds 201 with the hash of its list item
- WHEN the e-Boekhouden pull flow runs
- THEN it reads the detail of 202 only, and the answered relation carries `listHash`, the hash of its list item
- AND a relation whose list item changed since, or that the caller does not hold, has its detail read
- AND when every relation is known the flow takes the empty-relations route and still answers
- @e2e exclude covered by `tests/Unit/Configuration/EBoekhoudenShillinqPackageTest.php::testOnlyNewOrChangedRelationsAreRead`; `tests/Unit/Configuration/EBoekhoudenShillinqPackageTest.php::testARelationCarriesItsListHash`; `tests/Unit/Configuration/EBoekhoudenShillinqPackageTest.php::testThePullFlowReadsOnlyTheRelationsToRead` (phpunit); only new or changed relations are read, each carries its list hash, an all-known page takes the empty route
