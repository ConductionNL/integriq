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
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;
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
	 * How long, in seconds, an answer that is not confirmed is used before OpenRegister is asked again.
	 *
	 * @var int
	 */
	private const UNCONFIRMED_TTL = 60;

	/**
	 * How long, in seconds, a confirmed answer is used before OpenRegister is asked again.
	 *
	 * Bounded, so a slug that is renamed (or then taken by another synchronization)
	 * is picked up in a long-running process such as a background-job worker.
	 *
	 * @var int
	 */
	private const CONFIRMED_TTL = 300;

	/**
	 * Per reference, its identifiers and the time up to which they are used.
	 *
	 * @var array<string, array{keys: array<int, string>, until: int}>
	 */
	private array $resolved = [];

	/**
	 * Constructor.
	 *
	 * @param OrObjectService $orObjectService The OpenRegister object service.
	 * @param LoggerInterface $logger          Logger for a synchronization that could not be read and an identifier that is left out.
	 * @param ITimeFactory    $timeFactory     Clock for how long an unconfirmed answer is used.
	 */
	public function __construct(
		private readonly OrObjectService $orObjectService,
		private readonly LoggerInterface $logger,
		private readonly ITimeFactory $timeFactory,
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
	 * That is the reference itself plus the synchronization's uuid and slug. A slug
	 * that does not lead back to this synchronization is left out: another one can
	 * have the same slug, and its contracts are not this one's. A reference
	 * OpenRegister finds no synchronization for, or fails to read, keeps only itself.
	 *
	 * Some OpenRegister versions report a failed query as "not found", so an answer
	 * with a missing synchronization, or a slug left out because it was not found or
	 * could not be read, is never final: it is used for UNCONFIRMED_TTL seconds and
	 * then asked again. Any other answer, including a slug that leads to another
	 * synchronization or to several, is used for CONFIRMED_TTL seconds.
	 *
	 * @param string $reference A synchronization reference: uuid, slug or the value a flow names.
	 *
	 * @return array<int, string> The non-empty identifiers, the reference first.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
	 */
	public function forReference(string $reference): array {
		$known = ($this->resolved[$reference] ?? null);
		if ($known === null || $this->timeFactory->getTime() >= $known['until']) {
			$known = $this->resolve(reference: $reference);
			$this->resolved[$reference] = $known;
		}

		return $known['keys'];
	}//end forReference()

	/**
	 * Read the synchronization a reference names, and whether several share it.
	 *
	 * A reference several synchronizations share is a final answer; not found or an
	 * error is not. Both leave the lookup under the reference itself.
	 *
	 * @param string $reference A synchronization reference.
	 *
	 * @return array{0: array, 1: bool} The synchronization, empty when none was read, and whether the reference is shared.
	 */
	private function readReference(string $reference): array {
		try {
			return [$this->read(reference: $reference), false];
		} catch (MultipleObjectsReturnedException $exception) {
			$this->logger->warning(
				'Several synchronizations share this reference; only contracts stored under it are looked up. Give each its own slug.',
				['reference' => $reference, 'error' => $exception->getMessage()]
			);
			return [[], true];
		} catch (Throwable $exception) {
			$this->logger->warning(
				'Could not read a synchronization to find its contracts; only contracts stored under the reference itself are looked up.',
				['reference' => $reference, 'error' => $exception->getMessage()]
			);
			return [[], false];
		}
	}//end readReference()

	/**
	 * List a reference's identifiers and how long that list can be used.
	 *
	 * @param string $reference A synchronization reference.
	 *
	 * @return array{keys: array<int, string>, until: int} The non-empty identifiers, the reference first, and the time up to which they are used.
	 */
	private function resolve(string $reference): array {
		[$payload, $isShared] = $this->readReference(reference: $reference);

		// The engine stores the uuid, a flow usually the slug.
		$uuid = $this->uuidOf(payload: $payload);
		$keys = $this->distinct(identifiers: [$reference, $uuid]);
		$isConfirmed = ($payload !== [] || $isShared === true);

		// OpenRegister looks objects up by `@self.slug`; the `slug` and `uuid` properties are plain data that can differ from it.
		$others = $this->distinct(identifiers: [($payload['uuid'] ?? ''), ($payload['slug'] ?? ''), ($payload['@self']['slug'] ?? '')]);
		foreach (array_diff($others, $keys) as $identifier) {
			$error = 'OpenRegister does not return this synchronization for the identifier.';
			// Another synchronization's uuid, or several, is a final answer; not found or an error is not.
			$isFinal = false;
			try {
				$found = $this->uuidOf(payload: $this->read(reference: $identifier));
				if ($found === $uuid) {
					$keys[] = $identifier;
					continue;
				}

				$isFinal = ($found !== '');
			} catch (MultipleObjectsReturnedException $exception) {
				$error = $exception->getMessage();
				$isFinal = true;
			} catch (Throwable $exception) {
				$error = $exception->getMessage();
			}

			if ($isFinal === false) {
				$isConfirmed = false;
			}

			$this->logger->warning(
				'Left an identifier of a synchronization out of its contract lookup; contracts stored under it are not found.',
				['reference' => $reference, 'synchronization' => $uuid, 'identifier' => $identifier, 'error' => $error]
			);
		}//end foreach

		$until = ($this->timeFactory->getTime() + self::CONFIRMED_TTL);
		if ($isConfirmed === false) {
			$until = ($this->timeFactory->getTime() + self::UNCONFIRMED_TTL);
		}

		return ['keys' => $keys, 'until' => $until];
	}//end resolve()

	/**
	 * The uuid of a synchronization as OpenRegister returns it.
	 *
	 * @param array $payload The synchronization's payload.
	 *
	 * @return string The uuid, empty when the payload has none.
	 */
	private function uuidOf(array $payload): string {
		return (string)($payload['id'] ?? $payload['@self']['id'] ?? $payload['uuid'] ?? '');
	}//end uuidOf()

	/**
	 * Trim identifiers and drop the empty and repeated ones.
	 *
	 * @param array $identifiers The identifiers.
	 *
	 * @return array<int, string> The identifiers left, in order.
	 */
	private function distinct(array $identifiers): array {
		return array_values(array_unique(array_filter(array_map('trim', array_map('strval', $identifiers)))));
	}//end distinct()

	/**
	 * Read the synchronization OpenRegister finds for a reference.
	 *
	 * @param string $reference A synchronization reference.
	 *
	 * @return array The synchronization's payload, empty when OpenRegister finds none.
	 */
	private function read(string $reference): array {
		try {
			$synchronization = $this->orObjectService->find(
				id: $reference,
				register: self::REGISTER,
				schema: self::SCHEMA,
				_audit: false,
				_rbac: false, // RBAC bypass: engine reads its own admin-owned config, also for anonymous/webcron callers (99-engine-config-lockdown).
				_multitenancy: false,
			);
		} catch (DoesNotExistException) {
			return [];
		}

		return (array)$synchronization?->jsonSerialize();
	}//end read()
}//end class
