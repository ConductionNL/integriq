## ADDED Requirements

### Requirement: An object type is bound to a publication category (REQ-WOOM-004)

Integriq MUST hold administrator-filled bindings of a publishable object type, named by schema slug or by a payload discriminator, to a Woo informatiecategorie and its label. It MUST answer a sibling app's request for the category of a type through `MappingExecutionRequestedEvent`, but only for apps in the binding's `callableBy`. A type with no active binding MUST be refused with code `not-found`, never answered with a default category.

#### Scenario: decidiq asks for the category of a decision
- GIVEN an active binding of decidiq's `decision` schema to informatiecategorie `besluiten` with `callableBy` containing `decidiq`
- WHEN decidiq asks for the category of an object of schema `decision`
- THEN the answer carries `besluiten` and its label

#### Scenario: an unbound type gets no category
- GIVEN no active binding for schema `motion`
- WHEN decidiq asks for its category
- THEN the request is refused with code `not-found`

### Requirement: A governance body is bound to its national organisation identifier (REQ-WOOM-005)

Integriq MUST hold at most one active binding per governance body to its TOOI organisation identifier, and MUST answer it through the same event. A second active binding for one body MUST be refused.

#### Scenario: a publication names its body
- GIVEN the council body bound to identifier `gm0000`
- WHEN decidiq asks for the body's identifier
- THEN the answer carries `gm0000`

#### Scenario: one body, one identifier
- GIVEN an active binding for the council body
- WHEN an administrator saves a second active binding for the same body
- THEN the save is refused and names the existing binding

### Requirement: A delivery package carries sealed document versions to the national register (REQ-WOOM-006)

Integriq MUST build a delivery package only from sealed governing-document versions that the caller references, and MUST record the package's lifecycle (draft, built, delivered, refused), its validation errors and the remote reference the register returns. A package that references no sealed version MUST be refused at build.

#### Scenario: a package without a sealed version is refused
- GIVEN a draft package that references an unsealed version
- WHEN it is built
- THEN the build is refused with a validation error that names the version

#### Scenario: a delivered package keeps the remote reference
- GIVEN a built package and a configured delivery source
- WHEN it is delivered and the register accepts it
- THEN the package is `delivered` and carries the register's reference

### Requirement: decidiq's retired rows are read across once (REQ-WOOM-007)

Integriq MUST copy decidiq's retired `WooCategorieMapping`, `WooBestuursorgaan` and `RegelingExportPackage` rows into its own bindings and packages, keyed on the source uuid. A second run MUST write nothing, and a row an administrator has edited in integriq MUST NOT be overwritten.

#### Scenario: the read-across is idempotent
- GIVEN the read-across has run once
- WHEN it runs again
- THEN no binding or package is written
