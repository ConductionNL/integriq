# Tasks: flow-mapping-functions-and-sync-nodes

Kind: code. Work package 4 of `integrations-as-flow-configuration` (gaps G-I5, G-I6, G-I8, G-I9, G-I11).

## Implementation tasks

### Task 1: `uuidFor` with a namespace
- **spec_ref**: `openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-derive-deterministic-ids-under-a-chosen-namespace-req-fss-001`
- **files**: `lib/Twig/MappingRuntime.php`
- **acceptance_criteria**:
  - GIVEN `jira:<kind>:<id>` and `url` WHEN `uuidFor` runs THEN the uuid equals `JiraIds::uuid(kind, id)`
  - GIVEN no namespace WHEN `uuidFor` runs THEN the pinned uuid is unchanged
- [x] Implement
- [x] Test (`MappingRuntimeUuidForTest`: Python uuid5 vectors; `Parity/MappingFunctionParityTest`: JiraIds vectors and worklog part ids)

### Task 2: `convertFormat` and the ADF converters
- **spec_ref**: `openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002`
- **files**: `lib/Twig/Format/*`, `lib/Twig/MappingTransformRuntime.php`, `lib/Twig/MappingFunctionRegistrationListener.php`
- **acceptance_criteria**:
  - GIVEN the ADF fixture WHEN converted to markdown THEN the output equals the fixture
  - GIVEN any document WHEN converted THEN the output equals AdfMarkdown's and AdfText's
- [x] Implement
- [x] Test (`Twig/Format/*Test`, the fixture moved along; `Parity/MappingFunctionParityTest`)

### Task 3: Text and number helpers
- **spec_ref**: `openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-split-text-and-quantities-req-fss-003`
- **files**: `lib/Twig/MappingTransformRuntime.php`
- **acceptance_criteria**:
  - GIVEN the comment-parts fixture WHEN `textChunks` runs at size 990 THEN the parts equal CommentParts' messages
  - GIVEN worklog durations around the cap WHEN `splitQuantity(hours, 24, 2, 0.01)` runs THEN the parts equal TempoWorklogMapper's hours
- [x] Implement
- [x] Test (`Twig/MappingTransformRuntimeTest`; `Parity/MappingFunctionParityTest`)

### Task 4: The content-scrub node
- **spec_ref**: `openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004`
- **files**: `lib/Flow/ContentScrubNode.php`, `lib/Service/OutboundContentGuard/ScrubProfile.php`, `lib/Service/OutboundContentGuard/OutboundContentGuard.php`, `lib/Service/OutboundContentGuard/PersonalDataDetector.php`, `lib/Service/OutboundContentGuard/PersonalDateDetector.php`, `lib/Flow/FlowNodeListener.php`, `lib/Kernel/FlowNodeIds.php`
- **acceptance_criteria**:
  - GIVEN every Scrub fixture text WHEN the step runs with the private profile THEN text and counts equal PrivateScrub's
  - GIVEN mode block WHEN a finding is made THEN the field is untouched and the proposal is on the item
- [x] Implement
- [x] Test (`Flow/ContentScrubNodeTest`, `Service/OutboundContentGuard/ScrubProfileTest`, `Parity/ContentScrubParityTest`)

### Task 5: The contract-merge node
- **spec_ref**: `openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-three-way-field-merge-decides-which-side-wins-req-fss-006`
- **files**: `lib/Flow/ContractMergeNode.php`, `lib/Service/Synchronization/FieldMerge.php`, `lib/Flow/FlowNodeListener.php`, `lib/Kernel/FlowNodeIds.php`
- **acceptance_criteria**:
  - GIVEN the FieldReconciler fixtures WHEN FieldMerge runs with issue as source and case as target THEN every decision equals FieldReconciler's
  - GIVEN both sides changed WHEN the node runs THEN the later wins and `sync.conflict` is audited on the target
- [x] Implement
- [x] Test (`Service/Synchronization/FieldMergeTest`, `Flow/ContractMergeNodeTest` with the contract read stubbed, `Parity/FieldMergeParityTest`)

## Follow-up (other work packages)

- WP3 adds `fieldHashes` to the contract schema and lets contract-commit store `_merge.fieldHashes`.
- WP6 ships the private scrub profile (design D4) in the Jira configuration package.
- WP7 deletes the JiraTempoSync and IssueTrackerSync classes and `tests/Unit/Parity/`.
