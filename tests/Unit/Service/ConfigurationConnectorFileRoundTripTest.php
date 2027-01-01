<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ConfigurationHandlers\EndpointHandler;
use OCA\Integriq\Service\ConfigurationHandlers\JobHandler;
use OCA\Integriq\Service\ConfigurationHandlers\MappingHandler;
use OCA\Integriq\Service\ConfigurationHandlers\RuleHandler;
use OCA\Integriq\Service\ConfigurationHandlers\SourceHandler;
use OCA\Integriq\Service\ConfigurationHandlers\SynchronizationHandler;
use OCA\Integriq\Service\ConfigurationImportPreviewService;
use OCA\Integriq\Service\ConfigurationService;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A connector a partner built on one instance (a Source, a Mapping and a
 * Synchronization grouped in one configuration) moves to another instance as
 * one exported file: the preview names the Source for credential re-entry, and
 * the confirmed import creates the same three objects, linked by slug.
 */
#[CoversClass(ConfigurationService::class)]
#[CoversClass(ConfigurationImportPreviewService::class)]
final class ConfigurationConnectorFileRoundTripTest extends TestCase {

	private const CONFIGURATION = 'partner-connector-config';

	private const SOURCE_UUID = '0f3c6a52-8d1e-4f7b-9a21-5c4d3e2f1a0b';

	private const MAPPING_UUID = '7b2e9c41-3a5d-4e8f-b016-2d9c8e7f6a5b';

	private const SYNC_UUID = 'c4d5e6f7-1a2b-4c3d-8e9f-0a1b2c3d4e5f';

	/**
	 * The OpenRegister object service the instance under test reads and writes.
	 *
	 * @var \PHPUnit\Framework\MockObject\MockObject
	 */
	private $objects;

	/**
	 * Build the configuration service of one instance over $this->objects.
	 *
	 * @return ConfigurationService
	 */
	private function service(): ConfigurationService {
		$registry = new SensitiveFieldRegistry();
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('findAll')->willReturn([]);
		$registers->method('find')->willThrowException(new \RuntimeException('not on this instance'));
		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('findAll')->willReturn([]);
		$schemas->method('find')->willThrowException(new \RuntimeException('not on this instance'));

		return new ConfigurationService(
			$this->objects,
			$registers,
			$schemas,
			new EndpointHandler($this->objects, $registry),
			new SynchronizationHandler($this->objects, $registry),
			new MappingHandler($this->objects, $registry),
			new JobHandler($this->objects, $registry),
			new SourceHandler($this->objects, $registry),
			new RuleHandler($this->objects, $registry),
			null,
		);

	}//end service()

	/**
	 * The partner's connector on instance A, by schema.
	 *
	 * @return array<string, \OCA\OpenRegister\Db\ObjectEntity>
	 */
	private function partnerConnector(): array {
		return [
			'source' => ObjectServiceMockBuilder::objectEntity(
				$this,
				[
					'slug' => 'backoffice-api',
					'name' => 'Back-office API',
					'type' => 'api',
					'location' => 'https://backoffice.partner.example',
					'configurations' => [self::CONFIGURATION],
					'configuration' => ['username' => 'partner', 'password' => 'partner-secret-1'],
				],
				self::SOURCE_UUID
			),
			'mapping' => ObjectServiceMockBuilder::objectEntity(
				$this,
				[
					'slug' => 'backoffice-case-mapping',
					'name' => 'Back-office case',
					'mapping' => ['title' => '{{ onderwerp }}'],
					'configurations' => [self::CONFIGURATION],
				],
				self::MAPPING_UUID
			),
			'synchronization' => ObjectServiceMockBuilder::objectEntity(
				$this,
				[
					'slug' => 'backoffice-cases',
					'name' => 'Back-office cases',
					'sourceType' => 'api',
					'sourceId' => self::SOURCE_UUID,
					'sourceTargetMapping' => self::MAPPING_UUID,
					'targetType' => 'register/schema',
					'targetId' => 'cases/case',
					'configurations' => [self::CONFIGURATION],
				],
				self::SYNC_UUID
			),
		];

	}//end partnerConnector()

	/**
	 * Export on instance A, preview and import on an empty instance B.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#scenario-a-partners-connector-moves-to-a-municipalitys-instance-as-a-file
	 *
	 * @return void
	 */
	public function testAPartnersConnectorMovesToAnotherInstanceAsAFile(): void {
		$connector = $this->partnerConnector();
		$this->objects = ObjectServiceMockBuilder::make($this);
		$this->objects->method('findAll')->willReturnCallback(
			static function (array $config) use ($connector): array {
				$entity = ($connector[$config['filters']['schema'] ?? ''] ?? null);

				return $entity === null ? ['results' => [], 'total' => 0] : ['results' => [$entity], 'total' => 1];
			}
		);
		$export = $this->service()->exportConfiguration(self::CONFIGURATION);

		// The downloaded file: each bucket's entities keyed by slug, as the import reads it.
		$file = ['components' => []];
		foreach ($export['components'] as $bucket => $variants) {
			foreach (array_merge(...array_values($variants)) as $entity) {
				$file['components'][$bucket][$entity['slug']] = $entity;
			}
		}

		$this->assertStringNotContainsString('partner-secret-1', (string)json_encode($file));

		// Instance B holds nothing yet.
		$saved = [];
		$this->objects = ObjectServiceMockBuilder::make($this);
		$this->objects->method('findAll')->willReturn(['results' => [], 'total' => 0]);
		$this->objects->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$saved) {
				$saved[$options->target->schema][] = (array)$object;
				return ObjectServiceMockBuilder::objectEntity($this, (array)$object, 'imported-' . count($saved));
			}
		);

		$preview = (new ConfigurationImportPreviewService($this->objects))->preview($file);
		$this->assertSame([], $saved, 'the preview writes nothing');
		$reentry = array_column($preview['credentialsNeedingReentry'], 'slug', 'type');
		$this->assertSame(['source' => 'backoffice-api'], $reentry);

		$this->service()->importConfiguration($file);

		$this->assertEqualsCanonicalizing(['source', 'mapping', 'synchronization'], array_keys($saved));
		$this->assertSame('backoffice-api', $saved['source'][0]['slug']);
		$this->assertSame('https://backoffice.partner.example', $saved['source'][0]['location']);
		$this->assertArrayNotHasKey('password', $saved['source'][0]['configuration'] ?? []);
		$this->assertSame('backoffice-case-mapping', $saved['mapping'][0]['slug']);
		$this->assertSame(['title' => '{{ onderwerp }}'], $saved['mapping'][0]['mapping']);

		// The synchronization names its source and mapping by slug, not by instance A's uuids.
		$sync = $saved['synchronization'][0];
		$this->assertSame('backoffice-cases', $sync['slug']);
		$this->assertSame('backoffice-api', $sync['sourceId']);
		$this->assertSame('backoffice-case-mapping', $sync['sourceTargetMapping']);
		$this->assertStringNotContainsString(self::SOURCE_UUID, (string)json_encode($saved));

	}//end testAPartnersConnectorMovesToAnotherInstanceAsAFile()
}//end class
