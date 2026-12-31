# Mapping functions land as structured values

## Why

The sync helpers from `flow-mapping-functions-and-sync-nodes` (`textChunks`, `splitQuantity`, `sortBy`, `dedupeConsecutive`, `lookupAll`) return lists. OpenRegister's mapping engine rendered every Twig rule to a string, so a list only reached the mapped object through `|json_encode` plus a `jsonToArray` cast (finding 1 of `integrations-as-flow-configuration`). Function names also shared one namespace with no owner (finding 4).

OpenRegister owns mapping evaluation (ADR-022), so both are fixed there, in its change `mapping-structured-results`. This change is integriq's side.

## What changes

- A rule that is one function call, such as `{{ textChunks(body, 9) }}`, now gives the list itself. The tests drop the `|json_encode` plus `jsonToArray` workaround and prove the list, number and `structured()` results on OpenRegister's real engine.
- integriq's functions get the owner `integriq` without a code change: OpenRegister reads it from the callable's `OCA\Integriq\` namespace. A clash with another app's name is now refused and logged with both owners, instead of breaking the mapping environment.
- The test stub of `RegisterMappingFunctionsEvent` mirrors the new owner and clash API, and the engine test harness loads OpenRegister's two new engine classes.

## Impact

- No production code change in integriq. Shipped configuration packages that still use `|json_encode` plus `jsonToArray` keep working: a filter keeps the rule a string, and the cast decodes it. They can move to the plain form when they are next touched.
- Needs OpenRegister with `mapping-structured-results` for the structured test; on an older OpenRegister that test fails, as it should.
