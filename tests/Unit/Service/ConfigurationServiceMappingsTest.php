<?php

/**
 * Unit tests for the slug maps ConfigurationService builds before an import
 * (every Integriq object by schema, every OpenRegister register and schema)
 * and for the register export's endpoint selection, which keeps only
 * endpoints that target that register.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/configuration-export-import/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ConfigurationHandlers\EndpointHandler;
use OCA\Integriq\Service\ConfigurationHandlers\JobHandler;
use OCA\Integriq\Service\ConfigurationHandlers\MappingHandler;
use OCA\Integriq\Service\ConfigurationHandlers\RuleHandler;
use OCA\Integriq\Service\ConfigurationHandlers\SourceHandler;
use OCA\Integriq\Service\ConfigurationHandlers\SynchronizationHandler;
use OCA\Integriq\Service\ConfigurationService;
use OCA\Integriq\Service\PersonalDataSetGuard;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Slug maps and register-export endpoint selection.
 */
#[CoversClass(ConfigurationService::class)]
#[UsesClass(PersonalDataSetGuard::class)]
#[UsesClass(\OCA\Integriq\Service\Call\ReadOnlyImportGuard::class)]
final class ConfigurationServiceMappingsTest extends TestCase {

	/**
	 * The handlers, by kind.
	 *
	 * @var array<string, MockObject>
	 */
	private array $handlers = [];

	/**
	 * An entity with a uuid and data.
	 *
	 * @param string               $uuid The uuid.
	 * @param array<string, mixed> $data The data.
	 *
	 * @return ObjectEntity
	 */
	private static function entity(string $uuid, array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($data);

		return $entity;
	}//end entity()

	/**
	 * A register or schema as the mappers answer it.
	 *
	 * @param int    $id   The id.
	 * @param string $slug The slug.
	 *
	 * @return object
	 */
	private static function described(int $id, string $slug): object {
		return new class ($id, $slug) {
			/**
			 * @param int    $id   The id.
			 * @param string $slug The slug.
			 */
			public function __construct(private int $id, private string $slug) {
			}

			/**
			 * @return int
			 */
			public function getId(): int {
				return $this->id;
			}

			/**
			 * @return string
			 */
			public function getSlug(): string {
				return $this->slug;
			}
		};
	}//end described()

	/**
	 * A service whose object store answers `$bySchema` (rows may be non-entities).
	 *
	 * @param array<string, list<mixed>> $bySchema  Rows by schema slug.
	 * @param list<object>               $registers What RegisterMapper::findAll answers.
	 * @param list<object>               $schemas   What SchemaMapper::listSchemas answers.
	 *
	 * @return ConfigurationService
	 */
	private function service(array $bySchema, array $registers = [], array $schemas = []): ConfigurationService {
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('findAll')->willReturnCallback(
			static fn (array $config = []): array => ['results' => ($bySchema[$config['filters']['schema'] ?? ''] ?? [])]
		);
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('findAll')->willReturn($registers);
		$registerMapper->method('find')->willReturnCallback(static fn ($id): object => self::described((int)$id, 'register-' . $id));
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('listSchemas')->willReturn($schemas);
		$schemaMapper->method('find')->willReturnCallback(static fn ($id): object => self::described((int)$id, 'schema-' . $id));

		$this->handlers = [
			'endpoint' => $this->createMock(EndpointHandler::class),
			'synchronization' => $this->createMock(SynchronizationHandler::class),
			'mapping' => $this->createMock(MappingHandler::class),
			'job' => $this->createMock(JobHandler::class),
			'source' => $this->createMock(SourceHandler::class),
			'rule' => $this->createMock(RuleHandler::class),
		];

		return new ConfigurationService(
			$objects,
			$registerMapper,
			$schemaMapper,
			$this->handlers['endpoint'],
			$this->handlers['synchronization'],
			$this->handlers['mapping'],
			$this->handlers['job'],
			$this->handlers['source'],
			$this->handlers['rule'],
		);
	}//end service()

	/**
	 * A read-only source is refused before anything is written when no schema readiness is known (fails closed).
	 *
	 * @return void
	 */
	public function testAReadOnlySourceIsRefusedWhenTheSchemaCannotHoldIt(): void {
		$service = $this->service(bySchema: []);
		$this->handlers['source']->expects($this->never())->method($this->anything());

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('The source "ledger-api" is read-only');
		$service->importConfiguration(oas: ['components' => ['sources' => ['ledger-api' => ['slug' => 'ledger-api', 'readOnly' => true]]]]);
	}//end testAReadOnlySourceIsRefusedWhenTheSchemaCannotHoldIt()

	/**
	 * An import hands each handler the slug maps of every Integriq object (non-entities skipped,
	 * uuid standing in for a missing slug) and of every OpenRegister register and schema.
	 *
	 * @return void
	 */
	public function testImportHandsTheHandlersEveryIdToSlugMap(): void {
		$service = $this->service(
			bySchema: [
				'source' => [self::entity('src-1', ['slug' => 'source-one']), ['slug' => 'not-an-entity'], self::entity('src-2', [])],
				'mapping' => [self::entity('map-1', ['slug' => 'mapping-one'])],
			],
			registers: [self::described(7, 'zaken'), self::described(8, 'besluiten')],
			schemas: [self::described(11, 'zaak')]
		);
		$seen = null;
		$imported = self::entity('src-new', []);
		$this->handlers['source']->expects($this->once())->method('import')
			->willReturnCallback(
				static function (array $data, array $mappings) use (&$seen, $imported): ObjectEntity {
					$seen = [$data, $mappings];
					return $imported;
				}
			);

		$result = $service->importConfiguration(['components' => ['sources' => ['source-one' => ['name' => 'One']]]]);

		$this->assertSame($imported, $result['sources']['source-one']);
		[$data, $mappings] = $seen;
		$this->assertSame(['name' => 'One'], $data);
		$this->assertSame(['src-1' => 'source-one', 'src-2' => 'src-2'], $mappings['source']['idToSlug']);
		$this->assertSame(['source-one' => 'src-1', 'src-2' => 'src-2'], $mappings['source']['slugToId']);
		$this->assertSame(['map-1' => 'mapping-one'], $mappings['mapping']['idToSlug']);
		$this->assertSame(['7' => 'zaken', '8' => 'besluiten'], $mappings['register']['idToSlug']);
		$this->assertSame(['zaken' => '7', 'besluiten' => '8'], $mappings['register']['slugToId']);
		$this->assertSame(['11' => 'zaak'], $mappings['schema']['idToSlug']);
		$this->assertSame(['zaak' => '11'], $mappings['schema']['slugToId']);
		$this->assertSame(['idToSlug' => [], 'slugToId' => []], $mappings['endpoint']);
	}//end testImportHandsTheHandlersEveryIdToSlugMap()

	/**
	 * A seeded source that carries only `@self.slug` is found by that slug, so the import updates it
	 * instead of creating a second one; with both slugs either finds it, the data slug names it.
	 *
	 * @return void
	 */
	public function testAnObjectIsFoundByItsSelfSlugToo(): void {
		$seeded = self::entity('src-seeded', ['name' => 'Seeded']);
		$seeded->setSlug('seeded-source');
		$both = self::entity('src-both', ['slug' => 'data-slug']);
		$both->setSlug('self-slug');
		$service = $this->service(bySchema: ['source' => [$seeded, $both]]);
		$seen    = null;
		$this->handlers['source']->method('import')->willReturnCallback(
			static function (array $data, array $mappings) use (&$seen): ObjectEntity {
				$seen = $mappings['source'];
				return self::entity('src-seeded', $data);
			}
		);

		$service->importConfiguration(['components' => ['sources' => ['seeded-source' => ['slug' => 'seeded-source']]]]);

		$this->assertSame(['seeded-source' => 'src-seeded', 'data-slug' => 'src-both', 'self-slug' => 'src-both'], $seen['slugToId']);
		$this->assertSame(['src-seeded' => 'seeded-source', 'src-both' => 'data-slug'], $seen['idToSlug']);
	}//end testAnObjectIsFoundByItsSelfSlugToo()

	/**
	 * A register export takes only endpoints that target a register/schema of that register.
	 *
	 * @return void
	 */
	public function testRegisterExportTakesOnlyEndpointsTargetingTheRegister(): void {
		$service = $this->service(
			bySchema: [
				'endpoint' => [
					self::entity('ep-1', ['slug' => 'zaken-endpoint', 'targetType' => 'register/schema', 'targetId' => '7/11']),
					self::entity('ep-2', ['slug' => 'api-endpoint', 'targetType' => 'api', 'targetId' => '7/11']),
					self::entity('ep-3', ['slug' => 'other-register', 'targetType' => 'register/schema', 'targetId' => '70/11']),
					self::entity('ep-4', ['slug' => 'whole-register', 'targetType' => 'register/schema', 'targetId' => '7']),
				],
			]
		);
		$exported = [];
		$this->handlers['endpoint']->method('export')->willReturnCallback(
			static function (ObjectEntity $endpoint) use (&$exported): array {
				$exported[] = $endpoint->getUuid();
				return ['slug' => $endpoint->getObject()['slug']];
			}
		);

		$service->exportRegister(registerId: '7', includeSynchronizations: false);

		$this->assertSame(['ep-1', 'ep-4'], $exported);
	}//end testRegisterExportTakesOnlyEndpointsTargetingTheRegister()
}//end class
