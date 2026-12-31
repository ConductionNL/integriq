# Contract links

## ADDED Requirements

### Requirement: A core object is found by the outside key its contract holds

Integriq MUST answer, for an outside key, the uuids of the core objects that the synchronization
contracts holding that key as `originKey` link, kept to the objects the caller may read under
OpenRegister's rights. A key no contract holds, or one that links only objects the caller may not
read, MUST answer an empty list with status 200.

#### Scenario: A key finds the case its contract links

- GIVEN a `jira-issues` contract with `originKey` CON-1845 and `targetId` a case uuid
- WHEN `GET /api/contracts/by-key/CON-1845` is called by a user who may read the case
- THEN the answer lists that case uuid

#### Scenario: A case the caller may not read is left out

- GIVEN a key whose contracts link a case the caller may not read
- WHEN the key is looked up
- THEN that case is not in the answer
