# Tasks

- [x] 1.1 MappingTransformRuntimeTest: replace the `|json_encode` plus `jsonToArray` test with one that maps lists, numbers and `structured()` directly
- [x] 1.2 OpenRegisterMappingEngine: load `MappingNativeValue` and `MappingRuleShape` from the OpenRegister checkout
- [x] 1.3 RegisterMappingFunctionsEvent stub: owners, reserved names and clashes, as in OpenRegister
- [ ] 2.1 Configuration packages: drop `|json_encode` plus `jsonToArray` where a rule is a single call (when next touched)
  Closed out (ag-1, 26 Dec): 2.1 stays a "when next touched" task by its own wording; it is not blocking the change. The packages that still pipe `|json_encode` into `jsonToArray` keep working.
