## ADDED Requirements

### Requirement: An import gives a flow trigger the importing administrator as run-as user

An import SHALL set a flow node's empty `runAs` to the importing user, so the imported flow can be published.

#### Scenario: Import fills an empty runAs
- **GIVEN** a package whose webhook trigger has `runAs` empty and an administrator `admin` importing it
- **WHEN** the configuration is imported
- **THEN** the flow reaches OpenRegister with `runAs` set to `admin`

#### Scenario: Import keeps a named runAs
- **GIVEN** a trigger that names `svc-flows` as `runAs`
- **WHEN** the configuration is imported
- **THEN** `runAs` stays `svc-flows`

#### Scenario: Import without a user leaves runAs empty
- **GIVEN** an import with no signed-in user
- **WHEN** the configuration is imported
- **THEN** `runAs` stays empty and the administrator sets it before publishing
