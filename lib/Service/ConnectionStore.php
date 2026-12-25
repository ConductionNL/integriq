<?php

/**
 * Integriq ConnectionStore.
 *
 * The only class that reads and writes `app_connection` rows and the sources they
 * link, through OpenRegister. Every call runs as a system operation: a report
 * can arrive from a non-admin request in another app, repair steps and cron
 * run without a user, and the `app_connection` and `source` schemas are admin-only.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/connection-registry/spec.md#requirement-the-sync-is-idempotent-and-keeps-linked-rows-req-conn-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use RuntimeException;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Persistence for connection rows.
 *
 * @spec openspec/specs/connection-registry/spec.md#requirement-the-sync-is-idempotent-and-keeps-linked-rows-req-conn-002
 */
class ConnectionStore implements ConnectionStoreInterface {

	/**
	 * The connection schema slug. Not `connection`: stackiq owns that global slug (umbrella D11).
	 *
	 * @var string
	 */
	public const SCHEMA = 'app_connection';

	/**
	 * The properties a row carries (umbrella design D3). Anything else in a
	 * read-back, such as `@self`, is dropped before a write.
	 *
	 * @var string[]
	 */
	public const PROPERTIES = [
		'slug',
		'app',
		'key',
		'title',
		'description',
		'order',
		'settingsUrl',
		'declaration',
		'declaredVersion',
		'status',
		'statusMessage',
		'checkedAt',
		'source',
		'lastProbe',
		'lastReport',
		'refreshedAt',
	];

	/**
	 * The most rows read in one call. A fleet declares tens, not thousands.
	 *
	 * @var int
	 */
	private const READ_LIMIT = 1000;

	/**
	 * Constructor.
	 *
	 * @param OrObjectService $objectService OpenRegister's object service.
	 * @param SystemWrite $systemWrite The declared-system-write runner.
	 */
	public function __construct(
		private readonly OrObjectService $objectService,
		private readonly SystemWrite $systemWrite = new SystemWrite(),
	) {
	}//end __construct()

	/**
	 * Read connection rows, optionally for one app.
	 *
	 * @param string|null $app The declaring app, or null for every row.
	 *
	 * @return array<int,array{uuid:string,data:array<string,mixed>}>
	 *
	 * @spec openspec/specs/connection-registry/spec.md#requirement-the-sync-is-idempotent-and-keeps-linked-rows-req-conn-002
	 */
	public function findRows(?string $app = null): array {
		$filters = ['register' => self::REGISTER, 'schema' => self::SCHEMA];
		if ($app !== null) {
			$filters['app'] = $app;
		}

		// RBAC and multitenancy off, as findEntity does. Under webcron there is
		// no user, so a scoped read answers the empty set, and the sync then
		// takes every declared row for new and writes it a second time.
		$result = $this->asSystem(
			operation: 			fn () => $this->objectService->findAll(
				config: ['filters' => $filters, 'limit' => self::READ_LIMIT],
				_rbac: false,
				_multitenancy: false
			)
		);

		$rows = [];
		foreach (($result['results'] ?? $result) as $entity) {
			if ($entity instanceof ObjectEntity === false) {
				continue;
			}

			$data = $entity->getObject();
			// The filter is a hint to OpenRegister, not a guarantee: match again.
			if (is_array($data) === false || ($app !== null && ($data['app'] ?? null) !== $app)) {
				continue;
			}

			$rows[] = ['uuid' => (string)$entity->getUuid(), 'data' => $data];
		}

		return $rows;
	}//end findRows()

	/**
	 * Read one connection row by uuid.
	 *
	 * @param string $uuid The row uuid.
	 *
	 * @return array{uuid:string,data:array<string,mixed>}|null
	 *
	 * @spec openspec/specs/connection-registry/spec.md#requirement-add-integration-links-a-source-and-probes-it-at-once-req-conn-007
	 */
	public function findRow(string $uuid): ?array {
		$entity = $this->findEntity(uuid: $uuid, schema: self::SCHEMA);
		if ($entity === null || is_array($entity->getObject()) === false) {
			return null;
		}

		return ['uuid' => (string)$entity->getUuid(), 'data' => $entity->getObject()];
	}//end findRow()

	/**
	 * Create or replace a row.
	 *
	 * OpenRegister saves with PUT semantics, so an absent property is stored as
	 * null. Null values are therefore left out rather than sent, which keeps
	 * `format: uuid` and `format: date-time` validation from refusing them.
	 *
	 * @param array<string,mixed> $data The row data.
	 * @param string|null $uuid The uuid to replace, or null to create.
	 *
	 * @return string The saved row's uuid.
	 *
	 * @spec openspec/specs/connection-registry/spec.md#requirement-the-sync-is-idempotent-and-keeps-linked-rows-req-conn-002
	 */
	public function save(array $data, ?string $uuid = null): string {
		$payload = $this->payload(data: $data);

		$saved = $this->asSystem(
			operation: 			fn () => $this->objectService->saveObject(
				object: $payload,
				options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA, uuid: $uuid)
			)
		);

		return (string)$saved->getUuid();
	}//end save()

	/**
	 * Delete a row.
	 *
	 * @param string $uuid The row uuid.
	 *
	 * @return void
	 *
	 * @spec exclude Backend-only persistence seam for the declaration sync (REQ-CONN-002).
	 *   No controller or frontend reaches it, so it is not the ADR-022 pass-through gate 17 looks for.
	 */
	public function delete(string $uuid): void {
		$this->asSystem(
			operation: 			fn () => $this->objectService->deleteObject(
				new ObjectDeletion(uuid: $uuid, target: new ObjectFindTarget(register: self::REGISTER, schema: self::SCHEMA))
			)
		);
	}//end delete()

	/**
	 * Read a source by uuid.
	 *
	 * @param string $uuid The source uuid.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/specs/connection-registry/spec.md#requirement-the-health-job-probes-linked-sources-every-hour-req-conn-005
	 */
	public function findSource(string $uuid): ?ObjectEntity {
		return $this->findEntity(uuid: $uuid, schema: 'source');
	}//end findSource()

	/**
	 * Read a source by its slug.
	 *
	 * A source created through the API carries its slug as the `slug`
	 * property. A source seeded from a register.d fragment carries it only as
	 * OpenRegister's object slug (`@self.slug`), and its `slug` property stays
	 * empty, so the property lookup alone never finds a seeded source such as
	 * `brp-haalcentraal`. The object slug is asked second.
	 *
	 * @param string $slug The source slug.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/specs/connection-registry/spec.md#requirement-add-integration-links-a-source-and-probes-it-at-once-req-conn-007
	 */
	public function findSourceBySlug(string $slug): ?ObjectEntity {
		$byProperty = $this->findSources(filters: ['slug' => $slug]);
		foreach ($byProperty as $entity) {
			if (($entity->getObject()['slug'] ?? null) === $slug) {
				return $entity;
			}
		}

		foreach ($this->findSources(filters: ['@self' => ['slug' => $slug]]) as $entity) {
			if ($entity->getSlug() === $slug) {
				return $entity;
			}
		}

		return null;
	}//end findSourceBySlug()

	/**
	 * The sources matching extra filters, read as the system.
	 *
	 * @param array<string,mixed> $filters Filters on top of register and schema.
	 *
	 * @return list<ObjectEntity>
	 *
	 * @spec openspec/specs/connection-registry/spec.md#requirement-add-integration-links-a-source-and-probes-it-at-once-req-conn-007
	 */
	private function findSources(array $filters): array {
		$result = $this->asSystem(
			operation: 			fn () => $this->objectService->findAll(
				config: ['filters' => array_merge(['register' => self::REGISTER, 'schema' => 'source'], $filters)],
				_rbac: false,
				_multitenancy: false
			)
		);

		return $this->entitiesOf(result: $result);
	}//end findSources()

	/**
	 * The object entities of a findAll answer, as a list.
	 *
	 * @param mixed $result The findAll answer, paginated or a bare list.
	 *
	 * @return array<int, ObjectEntity> The entities.
	 */
	private function entitiesOf(mixed $result): array {
		return array_values(
			array_filter(
				(array)($result['results'] ?? $result),
				static fn (mixed $entity): bool => $entity instanceof ObjectEntity
			)
		);
	}//end entitiesOf()

	/**
	 * Re-read a located source raw, so its write-only credentials survive.
	 *
	 * A rendered read strips `configuration.authentication.mtls` and its
	 * siblings for everyone, admins included (99-source-nested-auth-writeonly).
	 * The Berichtenbox binding needs the encrypted certificate to present it, so
	 * it re-reads the one source it already found, by uuid, unrendered. This is
	 * a read of integriq's own configuration from a background or event context
	 * with no user, the same read `CallService::resolveSourceForDispatch()`
	 * makes, so RBAC is off for the read only. Nothing is written here.
	 *
	 * @param ObjectEntity $source The source as a rendered read returned it.
	 *
	 * @return ObjectEntity The raw source, or the one passed in when the re-read fails.
	 *
	 * @spec openspec/changes/berichtenbox-client/specs/digital-post-adapter/spec.md#requirement-the-transport-certificate-is-held-encrypted-and-named-by-reference-req-dpa-004
	 */
	public function readSourceRaw(ObjectEntity $source): ObjectEntity {
		$uuid = (string)$source->getUuid();
		if ($uuid === '') {
			return $source;
		}

		try {
			// Unscoped: re-reads, unrendered, a source the caller already reached, from a check or event with no user.
			$raw = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: self::REGISTER, schema: 'source', render: false),
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Throwable) {
			return $source;
		}

		if ($raw instanceof ObjectEntity) {
			return $raw;
		}

		return $source;
	}//end readSourceRaw()

	/**
	 * Create a source.
	 *
	 * @param array<string,mixed> $payload The source data.
	 *
	 * @return ObjectEntity The created source.
	 *
	 * @spec openspec/specs/connection-registry/spec.md#requirement-add-integration-links-a-source-and-probes-it-at-once-req-conn-007
	 */
	public function createSource(array $payload): ObjectEntity {
		return $this->asSystem(
			operation: 			fn () => $this->objectService->saveObject(
				object: $payload,
				options: RegisterSave::options(register: self::REGISTER, schema: 'source')
			)
		);
	}//end createSource()

	/**
	 * Write changes onto a stored source, keeping its other fields (write-only credentials included) as stored.
	 *
	 * @param string              $uuid    The source uuid.
	 * @param array<string,mixed> $changes The fields to change; `configuration` is merged key by key.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the source does not exist.
	 *
	 * @spec openspec/specs/source-requested-event/spec.md
	 */
	public function updateSource(string $uuid, array $changes): void {
		$raw = $this->findSourceRaw(uuid: $uuid);
		if ($raw === null) {
			throw new RuntimeException('The source ' . $uuid . ' does not exist');
		}

		$data = $raw->getObject();

		$this->asSystem(
			operation: fn () => $this->objectService->saveObject(
				object: array_replace($data, $this->withMergedConfiguration(data: $data, changes: $changes)),
				options: RegisterSave::options(register: self::REGISTER, schema: 'source', uuid: $uuid)
			)
		);
	}//end updateSource()

	/**
	 * The changes with their configuration laid over the stored configuration.
	 *
	 * @param array<string,mixed> $data    The stored source data.
	 * @param array<string,mixed> $changes The requested changes.
	 *
	 * @return array<string,mixed> The changes, configuration merged.
	 */
	private function withMergedConfiguration(array $data, array $changes): array {
		if (is_array($changes['configuration'] ?? null) === true) {
			$changes['configuration'] = array_replace((array)($data['configuration'] ?? []), $changes['configuration']);
		}

		return $changes;

	}//end withMergedConfiguration()

	/**
	 * Read a source raw by uuid, so a write back keeps its write-only credentials.
	 *
	 * @param string $uuid The source uuid.
	 *
	 * @return ObjectEntity|null The raw source, or null when it does not exist.
	 *
	 * @spec openspec/specs/data-residency/spec.md#requirement-a-source-records-its-residency-with-a-basis-and-evidence-req-res-001
	 */
	public function findSourceRaw(string $uuid): ?ObjectEntity {
		try {
			$raw = $this->asSystem(
				operation: fn () => $this->objectService->find(
					id: $uuid,
					options: new ObjectFindOptions(register: self::REGISTER, schema: 'source', render: false),
					_rbac: false,
					_multitenancy: false
				)
			);
		} catch (DoesNotExistException $e) {
			return null;
		}

		if ($raw instanceof ObjectEntity === false) {
			return null;
		}

		return $raw;
	}//end findSourceRaw()

	/**
	 * Write a residency onto a raw source and keep every other field as stored.
	 *
	 * @param ObjectEntity        $source    The source, read raw.
	 * @param array<string,mixed> $residency The residency to store.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/data-residency/spec.md#requirement-a-source-records-its-residency-with-a-basis-and-evidence-req-res-001
	 */
	public function saveSourceResidency(ObjectEntity $source, array $residency): void {
		$data = $source->getObject();
		$data['residency'] = $residency;

		$this->asSystem(
			operation: fn () => $this->objectService->saveObject(
				object: $data,
				options: RegisterSave::options(register: self::REGISTER, schema: 'source', uuid: (string)$source->getUuid())
			)
		);
	}//end saveSourceResidency()

	/**
	 * Keep only the D3 properties that hold a value.
	 *
	 * @param array<string,mixed> $data The row data.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/connection-registry/spec.md#requirement-the-sync-is-idempotent-and-keeps-linked-rows-req-conn-002
	 */
	public function payload(array $data): array {
		$payload = [];
		foreach (self::PROPERTIES as $property) {
			if (array_key_exists($property, $data) === true && $data[$property] !== null) {
				$payload[$property] = $this->canonical(value: $data[$property]);
			}
		}

		return $payload;
	}//end payload()

	/**
	 * Sort object keys recursively, so two reads of the same data compare equal.
	 *
	 * @param mixed $value The value.
	 *
	 * @return mixed
	 */
	private function canonical(mixed $value): mixed {
		if (is_array($value) === false) {
			return $value;
		}

		foreach ($value as $key => $item) {
			$value[$key] = $this->canonical(value: $item);
		}

		if (array_is_list($value) === false) {
			ksort($value);
		}

		return $value;
	}//end canonical()

	/**
	 * Read one object of a schema, or null when it does not exist.
	 *
	 * @param string $uuid The object uuid.
	 * @param string $schema The schema slug.
	 *
	 * @return ObjectEntity|null
	 */
	private function findEntity(string $uuid, string $schema): ?ObjectEntity {
		try {
			return $this->asSystem(
			operation: 				fn () => $this->objectService->find(
					id: $uuid,
					options: new ObjectFindOptions(register: self::REGISTER, schema: $schema),
					_rbac: false,
					_multitenancy: false
				)
			);
		} catch (DoesNotExistException $e) {
			return null;
		}
	}//end findEntity()

	/**
	 * Run an operation as OpenRegister's system principal.
	 *
	 * Refuses rather than degrading when the context is absent: see SystemWrite.
	 *
	 * @param callable $operation The operation.
	 *
	 * @return mixed Whatever the operation returns.
	 */
	private function asSystem(callable $operation): mixed {
		// 🔴 NO FALLBACK. This used to call $operation() plainly when the
		// context was absent, which ran the identical write as whoever was
		// signed in and returned the same value, so nothing distinguished it
		// from having elevated. SystemWrite throws instead.
		return $this->systemWrite->run(what: 'a connection registry write', operation: $operation);
	}//end asSystem()
}//end class
