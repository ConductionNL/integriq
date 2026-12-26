# Contract links

## ADDED Requirements

### Requirement: The outside links of a core object are read from its contracts

Integriq MUST answer, for a core object a caller may read, one entry per synchronization
contract that targets it, carrying the synchronization's name, the source system,
`originId`, `originKey` and `originUrl`. The endpoint and the PHP service MUST give the
same entries. An object the caller may not read MUST answer 404.

#### Scenario: A linked object returns its links

- GIVEN a case uuid that is the `targetId` of one or more contracts
- WHEN `GET /api/contracts/links/{uuid}` is called by a user who may read the case
- THEN the answer lists, per contract, the synchronization's name, the source system, `originId`, `originKey` and `originUrl`

#### Scenario: An unlinked object returns an empty list

- GIVEN a uuid no contract targets
- THEN the answer is an empty list with status 200

#### Scenario: The PHP read gives the same answer

- GIVEN the same uuid
- WHEN a service calls `ContractLinks::forTarget($uuid)`
- THEN it gets the same entries
