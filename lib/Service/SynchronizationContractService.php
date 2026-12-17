<?php

/**
 * Integriq Synchronization Contract Service.
 *
 * Encapsulates the read/write lifecycle of synchronization contracts so the
 * SynchronizationService engine does not have to interleave OpenRegister
 * persistence concerns with sync-orchestration logic. Extracted from
 * SynchronizationService in W14 Tier 2.
 *
 * All operations target the OpenRegister `synchronization_contract` schema in
 * register `openconnector`. Contracts are addressed by their OpenRegister
 * uuid; the legacy int `id` is stripped on every write because OpenRegister
 * owns object identity (it keys on the `uuid` parameter).
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

namespace OCA\Integriq\Service;

use InvalidArgumentException;
use OCA\Integriq\Service\Synchronization\ContractDoubles;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use ReflectionException;
use ReflectionMethod;
use Symfony\Component\Uid\Uuid;

/**
 * Read/write lifecycle for synchronization contracts.
 *
 * @SuppressWarnings(PHPMD.StaticAccess)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The store composes the identifier lookup and the rule for doubles, which it shares with the engine.
 * @SuppressWarnings(PHPMD.TooManyPublicMethods) 15 against a threshold of 10. Thirteen are
 *   the contract's CRUD surface, one per lifecycle operation rather than a grab bag;
 *   `identifiersOf()` and `countObjects()` expose the identifier lookup and a count
 *   under the same widened filter, so callers that already hold this store do not need
 *   the lookup as a second collaborator. Splitting it to satisfy the count would put
 *   half the lifecycle behind a collaborator that every caller of the first also needs.
 */
class SynchronizationContractService implements SynchronizationContractServiceInterface {

	/**
	 * The OpenRegister register the contract lives in.
	 *
	 * @var string
	 */
	// Frozen on the old id: this is the OpenRegister REGISTER SLUG, not the app id.
	// OpenRegister matches registers by slug; renaming it orphans every stored object.
	private const REGISTER = 'integriq';

	/**
	 * The OpenRegister schema for contract objects.
	 *
	 * @var string
	 */
	private const SCHEMA = 'synchronization_contract';

	/**
	 * The uuid v5 namespace contract uuids are derived in.
	 *
	 * The same namespace SynchronizationService derives target uuids in; the
	 * `contract|` prefix keeps the two apart.
	 *
	 * @var string
	 */
	private const CONTRACT_UUID_NAMESPACE = '6f9a1f8e-4a2b-5c3d-9e7f-1b2c3d4e5f60';

	/**
	 * Whether OpenRegister's saveObject() accepts `failIfExists`; null until probed.
	 *
	 * @var bool|null
	 */
	private ?bool $supportsFailIfExists = null;


	/**
	 * Constructor.
	 *
	 * @param OrObjectService             $orObjectService The OpenRegister object service.
	 * @param SynchronizationContractKeys $keys            Resolves a synchronization reference to every identifier its contracts are stored under.
	 */
	public function __construct(
		private readonly OrObjectService $orObjectService,
		private readonly SynchronizationContractKeys $keys,
	) {

	}//end __construct()

	/**
	 * Find a single contract object by id/uuid.
	 *
	 * @param string|int $id The OpenRegister id/uuid of the contract.
	 *
	 * @return ObjectEntity|null The OR contract object or null when not found.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
	 */
	public function findObject(string|int $id): ?ObjectEntity {
		// _audit: false — a synchronization contract is the engine's own
		// bookkeeping, and reading it is machine-to-machine inside one operation,
		// not a person opening a record. Auditing these reads put 2.8 MILLION
		// `read` rows into this instance's audit table, 91% of everything in it,
		// and every one of those inserts maintained nine indexes.
		return $this->orObjectService->find(
			id: (string)$id,
			register: self::REGISTER,
			schema: self::SCHEMA,
			_audit: false,
			_rbac: false, // RBAC bypass: engine reads its own admin-owned config, also for anonymous/webcron callers (99-engine-config-lockdown).
			_multitenancy: false, // See findAllObjects(): contract identity is never organisation-scoped.
		);

	}//end findObject()

	/**
	 * Find all contract objects matching the supplied filters.
	 *
	 * @param array $filters Additional `filters` payload (register+schema injected).
	 *
	 * @return array<ObjectEntity> The matching contract objects.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-duplicate-synchronization-contracts-are-surfaced-never-silently-removed-req-013
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-contract-is-upserted-on-its-own-identity-req-025
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
	 */
	public function findAllObjects(array $filters = []): array {
		// A synchronization's contracts are stored under more than one identifier
		// (the slug a flow names, the engine's uuid); look under all of them.
		$filters = $this->keys->widen(filters: $filters);

		$config = [
			'filters' => array_merge(
				['register' => self::REGISTER, 'schema' => self::SCHEMA],
				$filters
			),
		];
		// _multitenancy: false — a contract's identity is (synchronizationId,
		// originId), never the organisation of whoever happened to start the run.
		// OpenRegister's upsert already looks an existing object up without the
		// organisation filter, so the read has to as well: otherwise a cron run
		// with no active organisation cannot see the contracts a manual run wrote
		// (or the other way round), treats every object as new, and writes it
		// again. Callers that serve a person scope their own reads (#3445).
		$matches = $this->orObjectService->findAll(
			config: $config,
			_rbac: false, // RBAC bypass: engine reads its own admin-owned config, also for anonymous/webcron callers (99-engine-config-lockdown).
			_multitenancy: false,
		);

		return array_values(($matches['results'] ?? $matches));
	}//end findAllObjects()

	/**
	 * Every identifier the contracts of one synchronization are stored under.
	 *
	 * @param string $reference A synchronization reference: uuid, slug or the value a flow names.
	 *
	 * @return array<int, string> The identifiers.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
	 */
	public function identifiersOf(string $reference): array {
		return $this->keys->forReference(reference: $reference);
	}//end identifiersOf()

	/**
	 * Count the contract objects matching the supplied filters, over the same identifiers as findAllObjects().
	 *
	 * @param array $filters Additional `filters` payload (register+schema injected).
	 *
	 * @return int The number of contracts, only as exact as OpenRegister's count().
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
	 */
	public function countObjects(array $filters = []): int {
		return $this->orObjectService->count(
			config: [
				'filters' => array_merge(
					['register' => self::REGISTER, 'schema' => self::SCHEMA],
					$this->keys->widen(filters: $filters)
				),
			]
		);
	}//end countObjects()

	/**
	 * Find a single contract by id/uuid and return its payload array.
	 *
	 * Replaces the legacy `SynchronizationContractMapper::find($id)`.
	 *
	 * @param string|int $id The OpenRegister id/uuid of the contract.
	 *
	 * @return array The contract payload array.
	 *
	 * @throws DoesNotExistException When no contract matches the id.
	 */
	public function find(string|int $id): array {
		$object = $this->findObject(id: $id);
		if ($object === null) {
			throw new DoesNotExistException(
				'The synchronization contract you are looking for does not exist'
			);
		}

		return $object->jsonSerialize();
	}//end find()

	/**
	 * Find a contract by synchronizationId + originId (or just originId).
	 *
	 * Replaces the legacy
	 * `SynchronizationContractMapper::findSyncContractByOriginId()`.
	 *
	 * @param string $synchronizationId The synchronization id.
	 * @param string $originId The origin id.
	 * @param bool|null $justByOriginId When true, match on origin id only.
	 *
	 * @return array|null The contract payload array or null when not found.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
	 */
	public function findBySyncAndOrigin(
		string $synchronizationId,
		string $originId,
		?bool $justByOriginId = false,
	): ?array {
		if ($justByOriginId === true) {
			$filters = ['originId' => $originId];
		} else {
			$filters = [
				'synchronizationId' => $synchronizationId,
				'originId' => $originId,
			];
		}

		$matches = $this->findAllObjects(filters: $filters);

		return ContractDoubles::preferred(
			contracts: array_map(static fn (object $match): array => $match->jsonSerialize(), $matches),
			ownIdentifiers: $this->identifiersOf(reference: $synchronizationId)
		);
	}//end findBySyncAndOrigin()

	/**
	 * Find a contract by origin id (single match).
	 *
	 * Replaces the legacy `SynchronizationContractMapper::findByOriginId()`.
	 *
	 * @param string $originId The origin id.
	 *
	 * @return array|null The contract payload array or null when not found.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
	 */
	public function findByOriginId(string $originId): ?array {
		$matches = $this->findAllObjects(filters: ['originId' => $originId]);

		return ContractDoubles::preferred(contracts: array_map(static fn (object $match): array => $match->jsonSerialize(), $matches));
	}//end findByOriginId()

	/**
	 * Find the targetId for a contract addressed by originId.
	 *
	 * Replaces the legacy
	 * `SynchronizationContractMapper::findTargetIdByOriginId()`.
	 *
	 * @param string $originId The origin id.
	 *
	 * @return string|null The target id when present, otherwise null.
	 */
	public function findTargetIdByOriginId(string $originId): ?string {
		$contract = $this->findByOriginId(originId: $originId);
		if ($contract === null) {
			return null;
		}

		$targetId = ($contract['targetId'] ?? null);
		if ($targetId === null || $targetId === '') {
			return null;
		}

		return (string)$targetId;
	}//end findTargetIdByOriginId()

	/**
	 * The OpenRegister identifier to upsert a contract on.
	 *
	 * WHY THIS EXISTS. `persist()` used to read `$object['uuid']` alone and then
	 * drop `$object['id']`, on the reasoning that `id` was a legacy *integer* and
	 * not an OpenRegister identifier. A contract payload carries no `uuid`
	 * property at all — its identity comes back from OpenRegister AS `id`, and
	 * that `id` is a uuid string. So the upsert key was always null and every
	 * save CREATED: four distinct contract objects for one
	 * (synchronizationId, originId), one per run, each carrying an identical
	 * `originHash`. `synchronization_contract` grew without bound — 528,656 rows
	 * on the dev instance.
	 *
	 * A numeric `id` is still refused, which is what the original comment was
	 * actually protecting against.
	 *
	 * @param array $object The contract payload.
	 *
	 * @return string|null The uuid to upsert on, or null to create.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-contract-is-upserted-on-its-own-identity-req-025
	 */
	public function contractIdentity(array $object): ?string {
		$uuid = ($object['uuid'] ?? null);
		if ($uuid !== null && (string)$uuid !== '') {
			return (string)$uuid;
		}

		$id = ($object['id'] ?? null);
		if ($id === null || is_numeric($id) === true) {
			return null;
		}

		$id = (string)$id;
		if ($id === '') {
			return null;
		}

		return $id;
	}//end contractIdentity()

	/**
	 * Persist a contract payload array to OpenRegister.
	 *
	 * Keyed for upsert on the contract's own identity — see
	 * {@see self::contractIdentity()} for why reading `uuid` alone minted a new
	 * contract on every run.
	 *
	 * @param array $contract The contract payload array to persist.
	 * @param bool $ensureUuid When true, auto-assign a uuid if absent.
	 *
	 * @return array The persisted contract payload array.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-contract-is-upserted-on-its-own-identity-req-025
	 */
	public function persist(array $contract, bool $ensureUuid = false): array {
		$object = $contract;

		// Read the identity BEFORE dropping `id`: a contract loaded back from
		// OpenRegister carries no `uuid` property at all — its identity comes
		// back AS `id`, and that `id` is a uuid string.
		$uuidParam = $this->contractIdentity(object: $object);

		// `ensureUuid` mints an identity for a contract that HAS none. It used to
		// test `empty($object['uuid'])`, which is true for every contract ever
		// loaded from OpenRegister — they carry `id`, never `uuid` — so it minted
		// a fresh uuid on top of a perfectly good identity and the save created
		// instead of updating. Both persists at the end of synchronizeContract
		// pass `ensureUuid: true`, so that was EVERY update: measured live, a run
		// that skipped 1903 of 2000 and updated 97 still added exactly 97 rows.
		if ($ensureUuid === true && $uuidParam === null) {
			$uuidParam = (string)Uuid::v4();
			$object['uuid'] = $uuidParam;
		}

		// A legacy int `id` is not an OpenRegister identifier and would break OR's
		// `trim($object['id'])` upsert probe, so drop it either way.
		unset($object['id']);

		// Wrapped in a declared system write because `silent` is NOT enough on its
		// own: it gates the audit row and inverse-relation work inside SaveObject,
		// while the ObjectCreated/Updated dispatch lives a layer lower in
		// MagicMapper, which checks this context instead. With `silent` set but
		// no context, mm:EVENT-DISPATCH was still the single largest remaining
		// cost of a 374-record sync — 6,866ms — spent dispatching events for rows
		// nothing subscribes to.
		$saved = SystemWrite::run(
			what: 'a synchronization contract',
			operation: fn (): mixed => $this->orObjectService->saveObject(
				object: $object,
				register: self::REGISTER,
				schema: self::SCHEMA,
				uuid: $uuidParam,
				// A contract is the engine's own bookkeeping: its shape is generated
				// here, not authored, and nothing subscribes to its lifecycle. So it
				// pays for neither.
				//
				// `silent` drops the audit row and the lifecycle event. Auditing
				// contract WRITES is the same argument already applied to contract
				// READS, which were 91% of this instance's audit table — a mapping
				// row the engine wrote for itself is not the thing an audit trail
				// exists to record.
				//
				// `_validation: false` skips re-validating that shape against the
				// contract schema on every record. Unlike a target object, whose
				// content comes from an external source and is exactly what
				// validation is for, this payload never leaves the engine's hands.
				silent: true,
				_validation: false
			)
		);

		return $saved->jsonSerialize();
	}//end persist()

	/**
	 * The uuid a new contract is claimed under.
	 *
	 * Same synchronization + same origin id always yields the same uuid, so two
	 * runs that meet one new source object both try to create ONE row, and
	 * claim() lets exactly one of them win. Shared by the synchronization
	 * engine and the flow contract step, so both claim the same row.
	 *
	 * @param string $synchronizationId The synchronization id or reference.
	 * @param string $originId          The origin id.
	 *
	 * @return string The contract uuid.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-contract-is-upserted-on-its-own-identity-req-025
	 */
	public static function deriveContractUuid(string $synchronizationId, string $originId): string {
		return (string)Uuid::v5(
			Uuid::fromString(self::CONTRACT_UUID_NAMESPACE),
			'contract|' . $synchronizationId . '|' . $originId
		);
	}//end deriveContractUuid()

	/**
	 * Claim a new contract: create it under its own uuid, or report that it exists.
	 *
	 * The engine derives a new contract's uuid from (synchronizationId, originId),
	 * so two runs that meet the same new source object both try to create the
	 * same row. OpenRegister's `failIfExists` lets exactly one of them win: the
	 * database refuses the losing INSERT (openregister#2215), and the loser is
	 * told instead of silently upserting. The claim, not the look-up before it,
	 * is where a double write is ruled out.
	 *
	 * On an OpenRegister without `failIfExists` the claim falls back to "read,
	 * then upsert". That is not atomic, but the derived uuid still makes two
	 * racing writers land on ONE contract row instead of two.
	 *
	 * @param array $contract The new contract; MUST carry its derived `uuid`.
	 *
	 * @return array|null The created contract, or null when one with that uuid already exists.
	 *
	 * @throws InvalidArgumentException When the contract carries no uuid.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
	 */
	public function claim(array $contract): ?array {
		$uuid = (string)($contract['uuid'] ?? '');
		if ($uuid === '') {
			throw new InvalidArgumentException('A contract can only be claimed under its derived uuid.');
		}

		$object = $contract;
		unset($object['id']);
		if (empty($object['version']) === true) {
			$object['version'] = '0.0.1';
		}

		if ($this->saveObjectSupportsFailIfExists() === false) {
			if ($this->existsObject(id: $uuid) === true) {
				return null;
			}

			return $this->persist(contract: $object);
		}

		try {
			$saved = SystemWrite::run(
				what: 'a new synchronization contract',
				operation: fn (): mixed => $this->orObjectService->saveObject(
					object: $object,
					register: self::REGISTER,
					schema: self::SCHEMA,
					uuid: $uuid,
					_rbac: false, // RBAC bypass: engine bookkeeping, also for webcron callers (99-engine-config-lockdown).
					silent: true,
					_validation: false,
					failIfExists: true
				)
			);
		} catch (\OCA\OpenRegister\Exception\ObjectExistsException $exception) {
			return null;
		}

		return $saved->jsonSerialize();
	}//end claim()

	/**
	 * Whether a contract with this id/uuid exists.
	 *
	 * @param string $id The contract uuid.
	 *
	 * @return bool True when it exists.
	 */
	private function existsObject(string $id): bool {
		try {
			return $this->findObject(id: $id) !== null;
		} catch (DoesNotExistException $exception) {
			return false;
		}
	}//end existsObject()

	/**
	 * Whether the installed OpenRegister can refuse an INSERT over an existing object.
	 *
	 * @return bool True when ObjectService::saveObject() accepts `failIfExists`.
	 */
	private function saveObjectSupportsFailIfExists(): bool {
		if ($this->supportsFailIfExists !== null) {
			return $this->supportsFailIfExists;
		}

		$this->supportsFailIfExists = false;
		try {
			$method = new ReflectionMethod($this->orObjectService, 'saveObject');
			foreach ($method->getParameters() as $parameter) {
				if ($parameter->getName() === 'failIfExists') {
					$this->supportsFailIfExists = true;
					break;
				}
			}
		} catch (ReflectionException $exception) {
			$this->supportsFailIfExists = false;
		}

		return $this->supportsFailIfExists;
	}//end saveObjectSupportsFailIfExists()

	/**
	 * Persist a batch of contract payloads in one bulk write.
	 *
	 * Same semantics as {@see persist()} — uuid-keyed upsert, no audit row, no
	 * lifecycle event, no re-validation — applied to a whole page of contracts
	 * at once. A synchronization writes exactly one contract per source record,
	 * so on a large run this is the single most repeated write in the engine:
	 * one round trip each, all of them identical in shape.
	 *
	 * OpenRegister's bulk path takes each row's identity from `id`, where the
	 * single-object path takes it from the `uuid` parameter. The legacy int `id`
	 * a contract payload may carry is not an OpenRegister identifier, so it is
	 * overwritten with the uuid rather than merely dropped.
	 *
	 * @param array<int, array> $contracts The contract payload arrays to persist.
	 *
	 * @return array The OpenRegister bulk-save result, or an empty array for an empty batch.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-contract-is-upserted-on-its-own-identity-req-025
	 */
	public function persistBulk(array $contracts): array {
		$rows = [];
		foreach ($contracts as $contract) {
			$object = $contract;

			// Same defect the single-write path carried, and this is the path the
			// engine actually takes for a buffered target write: it tested
			// `empty($object['uuid'])`, true for EVERY contract loaded back from
			// OpenRegister — they carry `id`, never `uuid` — so it minted a fresh
			// uuid, overwrote `id` with it, and the batch created a duplicate
			// instead of updating.
			//
			// Measured live after the single-write path was fixed: a run that
			// skipped 1903 of 2000 and updated 97 still added exactly 97 contract
			// rows, twice in a row. The rows it added carried no `uuid` and no
			// `version`, which is what ruled out both createFromArray() and an
			// ensureUuid mint and pointed here.
			$identity = $this->contractIdentity(object: $object);
			if ($identity === null) {
				$identity = (string)Uuid::v4();
			}

			$object['uuid'] = $identity;
			$object['id'] = $identity;
			$rows[] = $object;
		}

		if ($rows === []) {
			return [];
		}

		return SystemWrite::run(
			what: 'a batch of synchronization contracts',
			operation: fn (): array => $this->orObjectService->saveObjects(
				objects: $rows,
				register: self::REGISTER,
				schema: self::SCHEMA,
				validation: false,
				events: false,
				_audit: false
			)
		);
	}//end persistBulk()

	/**
	 * Persist a contract from array data, auto-filling uuid + version.
	 *
	 * Replaces the legacy `SynchronizationContractMapper::createFromArray()`.
	 *
	 * @param array $object Array of contract data.
	 *
	 * @return array The persisted contract payload array.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
	 */
	public function createFromArray(array $object): array {
		if (empty($object['uuid']) === true) {
			$object['uuid'] = (string)Uuid::v4();
		}

		if (empty($object['version']) === true) {
			$object['version'] = '0.0.1';
		}

		unset($object['id']);

		$uuid = $object['uuid'];
		$saved = $this->orObjectService->saveObject(
			object: $object,
			register: self::REGISTER,
			schema: self::SCHEMA,
			uuid: $uuid,
			_rbac: false, // RBAC bypass: engine bookkeeping from source data, no caller fields; webhooks/object events/cron too (99-engine-config-lockdown).
		);

		return $saved->jsonSerialize();
	}//end createFromArray()

	/**
	 * Update an existing contract from array data, bumping the patch version.
	 *
	 * Replaces the legacy `SynchronizationContractMapper::updateFromArray()`.
	 *
	 * @param string|int $id The contract id/uuid.
	 * @param array $object Array of updated contract data.
	 *
	 * @return array The persisted contract payload array.
	 *
	 * @throws DoesNotExistException When the contract does not exist.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-contract-is-upserted-on-its-own-identity-req-025
	 */
	public function updateFromArray(string|int $id, array $object): array {
		$existing = $this->find(id: $id);

		$existingVersion = ($existing['version'] ?? null);
		if (empty($existingVersion) === true) {
			$object['version'] = '0.0.1';
		} elseif (empty($object['version']) === true) {
			$version = explode('.', (string)$existingVersion);
			if (isset($version[2]) === true) {
				$version[2] = ((int)$version[2] + 1);
				$object['version'] = implode('.', $version);
			}
		}

		$merged = array_merge($existing, $object);

		// Identity BEFORE dropping `id` — see contractIdentity().
		$uuidParam = $this->contractIdentity(object: $merged);
		unset($merged['id']);

		$saved = $this->orObjectService->saveObject(
			object: $merged,
			register: self::REGISTER,
			schema: self::SCHEMA,
			uuid: $uuidParam,
			_rbac: false, // RBAC bypass: engine bookkeeping from source data, no caller fields; webhooks/object events/cron too (99-engine-config-lockdown).
		);

		return $saved->jsonSerialize();
	}//end updateFromArray()
}//end class
