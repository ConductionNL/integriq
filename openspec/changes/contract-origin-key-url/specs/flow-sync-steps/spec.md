# flow-sync-steps: delta for contract-origin-key-url

## ADDED Requirements

### Requirement: A contract keeps the origin record's key and URL (REQ-FSS-008)

The `openconnector.contract-commit` step MUST accept the optional dot-paths `originKeyPosition` and `originUrlPosition`. When a path reads a non-empty scalar on an item, the step MUST store it, trimmed, on that item's contract as `originKey` or `originUrl`. When a path is not set or reads nothing, the step MUST store the value the contract already holds, which the `openconnector.contract` step hands on in its decision. A step without either path, on a contract that holds neither value, MUST write a contract without `originKey` and `originUrl`. A blank path MUST be refused when the flow is saved.

#### Scenario: The commit step writes key and URL

- GIVEN a flow whose contract-commit step sets `originKeyPosition` to `issue.key` and `originUrlPosition` to `issue.url`
- WHEN the step commits an item whose `issue.key` is `CX-123` and whose `issue.url` is the issue's address
- THEN the contract holds `originKey` `CX-123` and that `originUrl`, next to `originId`

#### Scenario: A flow without the new options is unchanged

- GIVEN a contract-commit step without `originKeyPosition` and `originUrlPosition`
- WHEN it commits an item whose contract holds no key or URL
- THEN the contract is written exactly as before, without `originKey` and `originUrl`

#### Scenario: A stored key and URL are kept

- GIVEN a contract that holds `originKey` `CX-123` and an `originUrl`
- WHEN a later run commits it with no paths set, or with paths that read nothing
- THEN the contract still holds the same `originKey` and `originUrl`
