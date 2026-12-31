<?php

/**
 * VngQuery.
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

namespace OCA\Integriq\Service;

use Exception;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;

/**
 * VNG list-query semantics for an endpoint: filter operators and `expand=`.
 *
 * Endpoint concerns, not mapping evaluation: moved out of MappingService so
 * that service can be retired onto OpenRegister's mapping engine.
 *
 * @spec openspec/specs/mapping-and-search/spec.md
 */
class VngQuery {

	/**
	 * Set up with the OpenRegister object service that resolves expanded relations.
	 *
	 * @param OrObjectService $objectService The OpenRegister object service.
	 */
	public function __construct(
		private readonly OrObjectService $objectService,
	) {

	}//end __construct()

	/**
	 * VNG double-underscore lookup operators supported by {@see translateVngFilterOperators()}.
	 *
	 * @var array<int, string>
	 */
	private const VNG_FILTER_OPERATORS = ['icontains', 'gte', 'lte', 'gt', 'lt', 'in'];

	/**
	 * Translate VNG list-filter query semantics onto OpenRegister search filters.
	 *
	 * Dialect-agnostic search-compiler mechanic (REQ-006). Double-underscore
	 * lookup keys (`field__icontains`, `field__gte`, ...) are translated to a
	 * nested `[field => [operator => value]]` OpenRegister filter fragment; a
	 * bare key with no `__` suffix is passed through as an equality filter.
	 * The VNG `partijIdentificator__codeSoortObjectId` /
	 * `partijIdentificator__objectId` pair is folded into a single identity
	 * filter via {@see translatePartijIdentificatorFilter()} so a `bsn`-typed
	 * lookup always resolves against the stored hash, never a raw value.
	 *
	 * @param array<string, mixed> $filters Raw request filters (already query-string-parsed).
	 *
	 * @return array<string, mixed> OpenRegister-shaped search filters.
	 *
	 * @throws Exception When a lookup key uses an operator this compiler does not recognise.
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md
	 */
	public function translateVngFilterOperators(array $filters): array {
		$codeKindByField = $this->codeKindsByField(filters: $filters);

		$translated = [];

		foreach ($filters as $key => $value) {
			if (str_contains($key, '__') === false) {
				$translated[$key] = $value;
				continue;
			}

			[$field, $operator] = explode('__', $key, 2);

			if ($operator === 'codeSoortObjectId') {
				// Folded into the paired *__objectId filter below; emit standalone
				// only when there is no paired identity-value filter to fold with.
				if (isset($filters[$field . '__objectId']) === false) {
					$translated[$field]['codeSoortObjectId'] = $value;
				}

				continue;
			}

			if ($operator === 'objectId' && isset($codeKindByField[$field]) === true) {
				$translated[$field] = $this->translatePartyIdentifierFilter(
					codeKind: (string)$codeKindByField[$field],
					objectId: (string)$value
				);
				continue;
			}

			if (in_array($operator, self::VNG_FILTER_OPERATORS, true) === false) {
				throw new Exception(sprintf('Unsupported VNG filter operator "%s" on field "%s".', $operator, $field));
			}

			$translated[$field][$operator] = $value;
		}//end foreach

		return $translated;
	}//end translateVngFilterOperators()

	/**
	 * Collects the `<field>__codeSoortObjectId` values, keyed by field.
	 *
	 * @param array<string, mixed> $filters Raw request filters.
	 *
	 * @return array<string, mixed> The code kind per field.
	 */
	private function codeKindsByField(array $filters): array {
		$codeKindByField = [];
		foreach ($filters as $key => $value) {
			if (str_ends_with($key, '__codeSoortObjectId') === true) {
				$codeKindByField[substr($key, 0, -strlen('__codeSoortObjectId'))] = $value;
			}
		}

		return $codeKindByField;
	}//end codeKindsByField()

	/**
	 * Fold a `partijIdentificator` codeSoort + objectId pair into one identity filter.
	 *
	 * When the identity type is `bsn`, the supplied objectId (expected to be a
	 * raw BSN from the caller's perspective) is SHA-256-hashed before being
	 * placed in the filter, matching the AVG BSN policy's storage shape (only
	 * the hash is ever persisted — see {@see \OCA\Integriq\Rule\AvgBsnPolicyRule}).
	 * Non-BSN identity types pass through unchanged.
	 *
	 * @param string $codeKind The VNG identity type code (e.g. `bsn`, `rsin`, `vestigingsnummer`).
	 * @param string $objectId The identity value as supplied by the caller.
	 *
	 * @return array{codeSoortObjectId: string, objectId: string} The folded identity filter.
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md
	 */
	public function translatePartyIdentifierFilter(string $codeKind, string $objectId): array {
		if (strtolower($codeKind) !== 'bsn') {
			return ['codeSoortObjectId' => $codeKind, 'objectId' => $objectId];
		}

		return [
			'codeSoortObjectId' => $codeKind,
			'objectId' => hash('sha256', $objectId),
		];
	}//end translatePartyIdentifierFilter()

	/**
	 * Embed named relations inline (VNG `expand=` semantics), bounded by depth.
	 *
	 * Dialect-agnostic search-compiler mechanic (REQ-007). Each entry in
	 * `$expand` is a dot-path (e.g. `digitaleAdressen` or
	 * `betrokkene.digitaleAdressen`); the first segment names a key already
	 * present on `$data` (holding a UUID, or a list of UUIDs) which is
	 * resolved to the full related object via OpenRegister. Nesting deeper
	 * than `$maxDepth` stops expanding and the response documents the
	 * truncation under `_truncatedExpand` rather than fanning out
	 * unboundedly.
	 *
	 * @param array<string, mixed> $data The result (single item) to expand relations on.
	 * @param array<int, string> $expand Dot-path relation keys requested via `expand=`.
	 * @param int $maxDepth Maximum expansion depth (default per orchestrator ruling: 2).
	 *
	 * @return array<string, mixed> $data with the requested relations embedded inline.
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md
	 */
	public function expandRelations(array $data, array $expand, int $maxDepth = 2): array {
		if ($expand === []) {
			return $data;
		}

		if ($maxDepth <= 0) {
			$data['_truncatedExpand'] = $expand;
			return $data;
		}

		foreach ($expand as $expandPath) {
			$segments = explode('.', $expandPath, 2);
			$key = $segments[0];
			$nested = $segments[1] ?? null;

			if (isset($data[$key]) === false) {
				continue;
			}

			$data[$key] = $this->resolveExpandValue(value: $data[$key], nestedExpand: $nested, depthRemaining: $maxDepth);
		}

		return $data;
	}//end expandRelations()

	/**
	 * Resolve a single expand target (a UUID, or a list of UUIDs) to the full related object(s).
	 *
	 * @param mixed $value The raw relation value (UUID string, list of UUIDs, or already-embedded data).
	 * @param string|null $nestedExpand Remaining dot-path to expand on the resolved object, if any.
	 * @param int $depthRemaining Expansion levels left, including this one.
	 *
	 * @return mixed The resolved object (or list of objects); the original value when it cannot be resolved.
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md
	 */
	private function resolveExpandValue(mixed $value, ?string $nestedExpand, int $depthRemaining): mixed {
		if (is_array($value) === true && array_is_list($value) === true) {
			return array_map(
				fn ($item) => $this->resolveExpandValue(value: $item, nestedExpand: $nestedExpand, depthRemaining: $depthRemaining),
				$value
			);
		}

		if (is_string($value) === false || $value === '') {
			return $value;
		}

		$resolved = $this->objectService->find(id: $value);
		if ($resolved === null) {
			return $value;
		}

		$resolvedArray = $this->entityData(resolved: $resolved);

		if ($nestedExpand === null) {
			return $resolvedArray;
		}

		if ($depthRemaining > 1) {
			return $this->expandRelations(data: $resolvedArray, expand: [$nestedExpand], maxDepth: ($depthRemaining - 1));
		}

		$resolvedArray['_truncatedExpand'] = [$nestedExpand];
		return $resolvedArray;
	}//end resolveExpandValue()

	/**
	 * The data of a resolved object: an entity's object data, or the value cast to an array.
	 *
	 * @param mixed $resolved The resolved object.
	 *
	 * @return array The object data.
	 */
	private function entityData(mixed $resolved): array {
		if ($resolved instanceof ObjectEntity) {
			return $resolved->getObject();
		}

		return (array)$resolved;
	}//end entityData()
}//end class
