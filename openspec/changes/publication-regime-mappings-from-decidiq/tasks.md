# Tasks: publication-regime-mappings-from-decidiq

## 1. Bindings

- [ ] 1.1 Add the category-binding schema (object type by schema slug or payload discriminator, informatiecategorie, label, isActive) as a register fragment with admin-only writes, and answer it through `MappingExecutionRequestedEvent` for apps in `callableBy`. PHPUnit: a bound type answers its category; an unbound type answers `not-found`.
- [ ] 1.2 Add the body-identifier binding (governance body reference, TOOI identifier, label), with one active row per body. PHPUnit: a second active row for one body is refused.

## 2. Delivery package

- [ ] 2.1 Add the delivery-package schema (sealed governing-document version references, lifecycle draft/built/delivered/refused, validation errors, remote reference) and its build step. PHPUnit: a package without a sealed version is refused at build.
- [ ] 2.2 Deliver through a configurable source and stub it in tests. The live delivery waits for an environment with the national endpoint (external, not ticked here).

## 3. Read-across

- [ ] 3.1 A repair step that reads decidiq's retired `WooCategorieMapping`, `WooBestuursorgaan` and `RegelingExportPackage` rows and writes the bindings and packages once, keyed on the source uuid. PHPUnit: a second run writes nothing, and an edited integriq row is not overwritten.

## 4. Prove it

- [ ] 4.1 Newman: decidiq asks for a category and a body identifier through the mapping endpoint and gets the bound values.
