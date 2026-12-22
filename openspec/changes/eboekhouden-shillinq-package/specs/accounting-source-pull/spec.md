# accounting-source-pull (delta)

## ADDED Requirements

### Requirement: A sibling app's accounting-source pull runs the linked source's pull flow (REQ-ASP-001)

integriq MUST answer the typed command `OCA\Integriq\Event\AccountingSourcePullRequestedEvent`
(ADR-041) without provider code: it resolves the app's declared connection to its linked source,
refuses a disabled source or one without `configuration.pullFlow`, and otherwise starts a normal,
inspectable run of that flow with the pull (`app`, `connection`, `cursor`, `periodFrom`, `periodTo`)
in the run context under `pull` (a flow reads it with `set-fields` `compute` `{"var": "context.pull"}`). The answer is the object the run leaves at `answer` on its token, else at `answer` on its last item (no flow step can write the token, and a finished run's items are its last step's output):
the `AuditfileParser` exchange shape plus `nextCursor`, `complete`, `balances` and `findings`. A run
that fails, or ends without an answer, refuses with `pull-failed` or `no-answer`; the sibling app
then records a finding and posts nothing.

#### Scenario: The pull answers with what the flow left on its token
- GIVEN a connection linked to an enabled source whose `configuration.pullFlow` names a flow
- WHEN shillinq dispatches the pull with cursor 10 for January
- THEN integriq runs that flow with `pull.cursor` 10 and the period in its context
- AND answers with the run's `token.answer`

#### Scenario: The pull answers with the run's last item
- GIVEN the pull flow ends with one item carrying `answer` and leaves its token empty
- WHEN shillinq dispatches the pull
- THEN integriq answers with that item's `answer`

#### Scenario: A package names its pull flow by slug
- GIVEN a source whose `configuration.pullFlow` is the slug `eboekhouden-pull`, as the package ships it
- WHEN shillinq dispatches the pull
- THEN integriq resolves that slug to the imported flow's uuid in the source's organisation and runs that flow
- AND a slug that resolves to no flow ends the pull with `pull-failed`, never another flow

#### Scenario: A source without a pull flow refuses
- GIVEN a connection linked to a source without `configuration.pullFlow`
- WHEN shillinq dispatches the pull
- THEN the command is refused with `no-pull-flow` and no flow runs

#### Scenario: A failed run refuses
- GIVEN the pull flow's run fails
- WHEN shillinq dispatches the pull
- THEN the command is refused with `pull-failed`
