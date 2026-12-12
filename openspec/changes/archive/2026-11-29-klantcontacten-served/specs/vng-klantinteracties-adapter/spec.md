# vng-klantinteracties-adapter delta

## ADDED Requirements

### Requirement: Klantcontacten are served from the apps that hold contact moments (REQ-005)

The system SHALL serve `GET /klantinteracties/api/v1/klantcontacten` and
`GET /klantinteracties/api/v1/klantcontacten/{uuid}` in the VNG Klantinteracties
shape. It SHALL obtain the klantcontacten by dispatching `CustomerContactsQueryEvent`
and SHALL NOT read another app's store itself. The routes SHALL require a signed-in
Nextcloud account; the answering app reads with that account's access checks.

@e2e exclude backend read endpoint over an in-process event — covered by PHPUnit; the live read is pipelinq specify-capability-rows 15.1

#### Scenario: A listed klantcontact carries its self url
- GIVEN an app answers the query with one klantcontact with uuid `abc` and a total of 1
- WHEN `GET /klantinteracties/api/v1/klantcontacten` is called
- THEN the answer is `{count: 1, next: null, previous: null, results: [...]}`
- AND the klantcontact's `url` ends in `/klantcontacten/abc`

#### Scenario: Paging follows the total
- GIVEN the answering apps report a total of 250 and the page size is 100
- WHEN page 2 is asked
- THEN `next` names page 3 and `previous` names page 1

#### Scenario: An unknown klantcontact is a 404
- GIVEN no app answers for uuid `missing`
- WHEN `GET /klantinteracties/api/v1/klantcontacten/missing` is called
- THEN the answer is 404 with a problem body
