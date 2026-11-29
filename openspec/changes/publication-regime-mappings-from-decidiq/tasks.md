# Tasks: publication-regime-mappings-from-decidiq

## 1. Bindings

- [x] 1.1 Add the category-binding schema (object type by schema slug or payload discriminator, informatiecategorie, label, isActive) as a register fragment with admin-only writes, and answer it through `MappingExecutionRequestedEvent` for apps in `callableBy`. PHPUnit: a bound type answers its category; an unbound type answers `not-found`.
  - Built: `lib/Settings/register.d/publication-regime-bindings.json` declares `publication_category_binding` (`objectSchema`, `discriminatorField`, `discriminatorValue`, `category`, `label`, `callableBy`, `isActive`; admin-only on every verb, ships no rows). `PublicationBindingTable` reads the active rows as an engine read. `PublicationBindingRequestListener`, registered ahead of `MappingExecutionRequestedListener`, answers the slug `publication-category` with input `{schema, object}` as `{category, label, binding}`: a row naming a discriminator matches on the payload value and wins over a row naming the schema alone. No active row is `not-found`, a row without the asking app in `callableBy` is `not-allowed`. `MappingExecutionRequestedListener` leaves an event already answered or refused. The slug and the input shape are this change's choice: decidiq's `hand-woo-diwoo-to-integriq` names no request contract.
  - PHPUnit: `PublicationBindingTableTest`, `PublicationBindingRequestListenerTest`.
- [x] 1.2 Add the body-identifier binding (governance body reference, TOOI identifier, label), with one active row per body. PHPUnit: a second active row for one body is refused.
  - Built: `organisation_identifier_binding` in the same fragment (`body`, `identifier`, `label`, `callableBy`, `isActive`), answered for the slug `organisation-identifier` with input `{body}` as `{identifier, label, binding}`. `OrganisationIdentifierBindingGuardListener` refuses a second active row for one body on OpenRegister's create and update path with 409 `organisation_identifier_body_taken`, naming the existing binding.
  - PHPUnit: `OrganisationIdentifierBindingGuardListenerTest`, `PublicationBindingRequestListenerTest::testAPublicationNamesItsBody`.

## 2. Delivery package

- [ ] 2.1 Add the delivery-package schema (sealed governing-document version references, lifecycle draft/built/delivered/refused, validation errors, remote reference) and its build step. PHPUnit: a package without a sealed version is refused at build.
- [ ] 2.2 Deliver through a configurable source and stub it in tests. The live delivery waits for an environment with the national endpoint (external, not ticked here).

## 3. Read-across

- [ ] 3.1 A repair step that reads decidiq's retired `WooCategorieMapping`, `WooBestuursorgaan` and `RegelingExportPackage` rows and writes the bindings and packages once, keyed on the source uuid. PHPUnit: a second run writes nothing, and an edited integriq row is not overwritten.

## 4. Prove it

- [ ] 4.1 Newman: decidiq asks for a category and a body identifier through the mapping endpoint and gets the bound values.
