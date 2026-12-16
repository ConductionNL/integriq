<?php

/**
 * Integriq Synchronization Contract Keys
 *
 * Every identifier one synchronization's contracts can be stored under.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

namespace OCA\Integriq\Service;

use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Throwable;

/**
 * Resolves a synchronization reference to every identifier its contracts can be stored under.
 *
 * The flow nodes store a contract under the reference the flow names (usually the
 * synchronization's slug); the engine and the sweep store and read it under the
 * synchronization's uuid. A lookup under one of them alone misses the other's
 * contracts: the sweep then deletes nothing, and a run of the other kind writes a
 * second object for the same source object.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
 */
class SynchronizationContractKeys {

	/**
	 * The OpenRegister register synchronizations live in.
	 *
	 * @var string
	 */
	private const REGISTER = 'integriq';

	/**
	 * The OpenRegister schema for synchronization objects.
	 *
	 * @var string
	 */
	private const SCHEMA = 'synchronization';

	/**
	 * Per reference, the identifiers already resolved.
	 *
	 * @var array<string, array<int, string>>
	 */
	private array $resolved = [];

	/**
	 * Constructor.
	 *
	 * @param OrObjectService $orObjectService The OpenRegister object service.
	 */
	public function __construct(
		private readonly OrObjectService $orObjectService,
	) {

	}//end __construct()

	/**
	 * Widen a contract filter on one synchronization to every identifier it stores contracts under.
	 *
	 * A filter that names no synchronization, or names one with a single
	 * identifier, is returned unchanged.
	 *
	 * @param array $filters A contract lookup's filters.
	 *
	 * @return array The filters, `synchronizationId` a list when the synchronization has more than one identifier.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
	 */
	public function widen(array $filters): array {
		if (is_scalar($filters['synchronizationId'] ?? null) === false) {
			return $filters;
		}

		$keys = $this->forReference(reference: (string)$filters['synchronizationId']);
		if (count($keys) > 1) {
			$filters['synchronizationId'] = $keys;
		}

		return $filters;
	}//end widen()

	/**
	 * Every identifier the synchronization a reference names stores contracts under.
	 *
	 * That is the reference itself plus the synchronization's uuid and slug. A
	 * reference that resolves to no synchronization, or fails to, keeps only itself:
	 * the lookup contracts had before.
	 *
	 * @param string $reference A synchronization reference: uuid, slug or the value a flow names.
	 *
	 * @return array<int, string> The non-empty identifiers, the reference first.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
	 */
	public function forReference(string $reference): array {
		if (array_key_exists($reference, $this->resolved) === false) {
			$this->resolved[$reference] = $this->resolve(reference: $reference);
		}

		return $this->resolved[$reference];
	}//end forReference()

	/**
	 * Read the synchronization a reference names and list its identifiers.
	 *
	 * @param string $reference A synchronization reference.
	 *
	 * @return array<int, string> The non-empty identifiers, the reference first.
	 */
	private function resolve(string $reference): array {
		try {
			$synchronization = $this->orObjectService->find(
				id: $reference,
				register: self::REGISTER,
				schema: self::SCHEMA,
				_audit: false,
				_rbac: false, // RBAC bypass: engine reads its own admin-owned config, also for anonymous/webcron callers (99-engine-config-lockdown).
				_multitenancy: false,
			);
			$payload = (array)$synchronization?->jsonSerialize();
		} catch (Throwable) {
			// An unresolvable reference keeps the lookup it always had: itself.
			$payload = [];
		}

		// The engine stores `id` (the uuid), a flow usually the slug.
		$keys = [$reference];
		foreach (['id', 'uuid', 'slug'] as $field) {
			$keys[] = ($payload[$field] ?? '');
			$keys[] = ($payload['@self'][$field] ?? '');
		}

		return array_values(array_unique(array_filter(array_map('trim', array_map('strval', $keys)))));
	}//end resolve()
}//end class
