---
status: done
---

# software-catalogus-events Specification

## Purpose
Extends VNG-GEMMA ArchiMate model graphs asynchronously through a ReactPHP promise-based service that resolves the OpenRegister model, walks its views, and enriches each node and connection with its matching element and relations using identifier-suffix normalisation. The organisation and contact lifecycle handlers (REQ-004, REQ-005) were removed on 8 Dec 2026 (#2175, Ruben's decision): they were log-only stubs behind a listener that was never registered.

@e2e exclude backend ReactPHP ArchiMate model-graph extension service (async promises, no browser UI) — covered by PHPUnit

## Requirements
### Requirement: ReactPHP promise-based ArchiMate model graph extension (REQ-001)

`extendModel(int|string $modelId): PromiseInterface` MUST resolve the
OR `vng-gemma` model object via `ObjectService::getOpenRegisters()->find(...)`,
load all existing `extendview` objects into `$this->existingViews`,
then for each `view` in the model's `views` array call
`extendView($view, $model)` (REQ-001 cont) and aggregate via ReactPHP
`all(...)`. The returned `PromiseInterface` resolves when all view
extensions complete.

`extendView(array $viewPromise, array $modelPromise): PromiseInterface`
MUST stash the model's `elements` + `relationships` into instance
state (`$this->elements`, `$this->relations`), extend each `node` via
`extendNode` (REQ-002) and each `connection` via `extendConnection`
(REQ-002) in parallel, partition results by `type === 'Relationship'`
into the view's `nodes` and `connections` arrays, and save the
resulting view via `ObjectService::getOpenRegisters()->saveObject(...,
uuid: <existing-uuid-or-null>)`.

Both methods MUST reject the returned deferred on
`OpenRegister service is not available` if `getOpenRegisters()` returns
`null`.

#### Scenario: extendModel walks all views

- **GIVEN** a model with 3 views
- **WHEN** `extendModel($id)` is called
- **THEN** `extendView` is invoked 3 times (one per view, in parallel)
- **AND** the returned promise resolves after all 3 view extensions complete

#### Scenario: OR unavailable rejects the promise

- **GIVEN** `ObjectService::getOpenRegisters()` returns `null`
- **WHEN** `extendModel(...)` is called
- **THEN** the returned promise is REJECTED with `\Exception('OpenRegister service is not available')`

#### Notes

- **HIGH (observable bug — `extendModel` never awaits views):** the
  inner array_map callback in `extendModel`
  `function ($view) use ($model) { $this->extendView(viewPromise: $view, modelPromise: $model); }`
  has NO `return` statement — so `$promises` is a list of `null`s,
  `all($promises)` resolves immediately, and the actual `extendView`
  promises run as fire-and-forget side effects. The caller's
  `then()` fires before any view is actually extended. Documented as
  observed; fix is a `return $this->extendView(...)`.
- **MEDIUM (silent failure):** both methods register
  `$deferred->promise()->catch(fn ($error) {})` — any rejection at
  the deferred boundary is swallowed.
- **MEDIUM (last-write-wins):** `saveObject(..., uuid: $id)` has no
  conflict-detection; parallel extension runs on the same view race.
- `$this->elements` / `$this->relations` / `$this->existingViews`
  are mutable instance state set by extendView/extendModel —
  reusing the service instance across concurrent extends would race.

---

### Requirement: Node and connection extension with identifier-suffix normalisation (REQ-002)

`extendNode(array $node): PromiseInterface` MUST:

1. Append `self::SUFFIX` to `node.identifier` if not already present.
2. Call `findElementForNode($node)` (REQ-003). If `null`, log a warning
   and resolve with the unchanged node.
3. Call `findRelationsForElement($element)` (REQ-003).
4. Attach the matched element to the node as `$node['element']`.
5. If `$node['nodes']` is a non-empty array, recurse via `extendNode`
   on each child in parallel and replace `$node['nodes']` with the
   extended array.
6. Resolve with the extended node.

On `\Exception`, log via `LoggerInterface::error` and reject.

`extendConnection(array $connection): PromiseInterface` MUST:

1. Append `self::SUFFIX` to `connection.identifier` if not already present.
2. Call `findRelationForConnection($connection)` (REQ-003). If `null`,
   log a warning and resolve with the unchanged connection.
3. Attach the matched relationship to the connection as
   `$connection['relationship']`.
4. Append `self::SUFFIX` to `source` and `target` if not already
   present.
5. Resolve with the extended connection.

#### Scenario: extendNode attaches a matching element

- **GIVEN** a node `{ identifier: 'x', elementRef: 'el-1' }` and `$this->elements` contains an element with `identifier: 'el-1'`
- **WHEN** `extendNode($node)` is called
- **THEN** the resolved node carries `element` matching `el-1`
- **AND** the node's identifier is `'x' . self::SUFFIX`

#### Scenario: extendConnection appends SUFFIX to source/target

- **GIVEN** a connection `{ identifier: 'c1', source: 's1', target: 't1' }`
- **WHEN** `extendConnection($conn)` is called
- **THEN** the resolved connection carries `source: 's1' . SUFFIX`, `target: 't1' . SUFFIX`

#### Notes

- **LOW (input trust):** `str_ends_with($node['identifier'], ...)`
  TypeErrors on non-string identifier in PHP 8.0; casts to `""` in
  8.1+. The methods do not validate input types.
- **LOW (soft-DoS theoretical):** `extendNode` recurses on
  `$node['nodes']` with no depth limit. Schema-bounded in practice
  but worth noting.

---

### Requirement: Element and relation lookup helpers (REQ-003)

`findElementForNode(array $node): ?array` MUST return `null` if
`$node['elementRef']` is unset. Otherwise the method MUST search
`$this->elements` (set by `extendView`) for an element whose
`identifier` strictly equals `$node['elementRef']` and return the
matching element array, or `null` if none.

`findRelationForConnection(array $connection): ?array` MUST mirror
the same shape for `$connection['relationshipRef']` against
`$this->relations`, returning the matching relationship or `null`.

`findRelationsForElement(array $element): array` MUST return all
entries in `$this->relations` where `source` OR `target` equals
`$element['identifier']`, returning a (possibly empty) array of
matching relations.

#### Scenario: findElementForNode misses cleanly

- **GIVEN** `$this->elements` contains no element with `identifier === 'missing'`
- **WHEN** `findElementForNode(['elementRef' => 'missing'])` is called
- **THEN** the return is `null`

#### Scenario: findRelationsForElement returns matches

- **GIVEN** `$this->relations` contains 2 relations referencing element `e1` (one as source, one as target) and 1 relation referencing `e2`
- **WHEN** `findRelationsForElement(['identifier' => 'e1'])` is called
- **THEN** the return contains exactly the 2 e1-related entries

#### Notes

- These helpers depend on `$this->elements` / `$this->relations`
  being set — they MUST only be invoked from inside an `extendView`
  call (or its descendants). Calling directly with stale state
  silently returns wrong matches.

---
