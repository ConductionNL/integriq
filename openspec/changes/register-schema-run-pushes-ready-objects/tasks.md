# Tasks: register-schema-run-pushes-ready-objects

- [x] 1.1 `SynchronizationService::synchronize()`: with sourceType `register/schema` and no object, run every object of the register/schema (paged reads through OpenRegister's object service) through `synchronizeInternToExtern` under one `internToExtern` run log; withdraw is off for this path. Only a call without data and without a mutation type is a full run: a delete keeps its extern path (synchronize-entry golden case intern-without-object-runs-extern).
- [x] 1.2 Unit tests: a ready object is pushed, a non-ready one is skipped and NOT withdrawn even with `deleteWhenConditionsFail`, a failing object is counted and the loop continues, `isTest` writes nothing, paging reads past the first page.
- [x] 1.3 `getAllObjectsFromSource()` `register/schema` case: replace the `@todo` with a comment naming the intern-to-extern run.
- [ ] 2.1 Live (NC34 + PG16, OR main, filinq + integriq development): a `caseSystemDelivery` saved in `ready_for_writeback` before its synchronization existed is pushed by Run; a `written_back` one is left alone.
