<?php

/**
 * Unit tests for ConfigurationService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ConfigurationHandlers\EndpointHandler;
use OCA\Integriq\Service\ConfigurationHandlers\JobHandler;
use OCA\Integriq\Service\ConfigurationHandlers\MappingHandler;
use OCA\Integriq\Service\ConfigurationHandlers\RuleHandler;
use OCA\Integriq\Service\ConfigurationHandlers\FlowHandler;
use OCA\Integriq\Service\ConfigurationHandlers\SourceHandler;
use OCA\Integriq\Service\ConfigurationHandlers\SynchronizationHandler;
use OCA\Integriq\Service\ConfigurationService;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use PHPUnit\Framework\TestCase;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests for the configuration export/import service (rewritten for OR cutover).
 *
 * The original ConfigurationServiceTest imported 12 deleted Db types
 * (Source, Endpoint, Mapping, Rule, Job, Synchronization + their Mappers).
 * This replacement uses ObjectServiceMockBuilder and the new handler-based
 * constructor that takes ORObjectService + RegisterMapper + SchemaMapper.
 */
class ConfigurationServiceTest extends TestCase {

	/**
	 * @var ConfigurationService
	 */
	private ConfigurationService $service;

	/**
	 * @var ORObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $orObjectService;

	/**
	 * @var RegisterMapper|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $registerMapper;

	/**
	 * @var SchemaMapper|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $schemaMapper;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->registerMapper = $this->createMock(RegisterMapper::class);
		$this->schemaMapper = $this->createMock(SchemaMapper::class);

		$this->service = $this->buildService();

		// Default: findAll returns empty results.
		$this->orObjectService->method('findAll')
			->willReturn(['results' => [], 'total' => 0]);

		// Default: registerMapper + schemaMapper return empty lists.
		$this->registerMapper->method('findAll')->willReturn([]);
		$this->schemaMapper->method('findAll')->willReturn([]);
	}//end setUp()

	/**
	 * Build a ConfigurationService wired against the current $this->orObjectService
	 * mock, with real handlers (each taking ORObjectService + the shared
	 * SensitiveFieldRegistry in its constructor since secret-hygiene).
	 *
	 * @return ConfigurationService
	 */
	private function buildService(?FlowHandler $flowHandler = null): ConfigurationService {
		$registry = new SensitiveFieldRegistry();
		$endpointHandler = new EndpointHandler($this->orObjectService, $registry);
		$synchronizationHandler = new SynchronizationHandler($this->orObjectService, $registry);
		$mappingHandler = new MappingHandler($this->orObjectService, $registry);
		$jobHandler = new JobHandler($this->orObjectService, $registry);
		$sourceHandler = new SourceHandler($this->orObjectService, $registry);
		$ruleHandler = new RuleHandler($this->orObjectService, $registry);

		return new ConfigurationService(
			$this->orObjectService,
			$this->registerMapper,
			$this->schemaMapper,
			$endpointHandler,
			$synchronizationHandler,
			$mappingHandler,
			$jobHandler,
			$sourceHandler,
			$ruleHandler,
			$flowHandler,
		);
	}//end buildService()

	/**
	 * Test that the constructor instantiates ConfigurationService without errors.
	 *
	 * @return void
	 */
	/**
	 * The export asks the flow handler for the configuration's flows and adds them as a component only when there are any;
	 * an import hands them to the handler after the other components, and refuses them without a handler.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-sync-generics/specs/configuration-export-import/spec.md#requirement-a-configuration-export-carries-its-flows-req-cei-flows
	 */
	public function testFlowsTravelWithTheConfiguration(): void {
		$flows = $this->createMock(FlowHandler::class);
		$flows->expects($this->exactly(2))->method('export')->willReturnOnConsecutiveCalls([], ['issues-poll' => ['name' => 'Issues poll']]);
		$flows->expects($this->once())->method('import')
			->with(
				['issues-poll' => ['name' => 'Issues poll']],
				$this->callback(static fn (array $maps): bool => isset($maps['synchronization'], $maps['mapping'], $maps['source'])),
				null
			)
			->willReturn(['issues-poll' => ['action' => 'create', 'uuid' => 'f-1']]);
		$service = $this->buildService(flowHandler: $flows);

		$this->assertArrayNotHasKey('flows', $service->exportConfiguration('jira')['components']);
		$this->assertSame(['issues-poll' => ['name' => 'Issues poll']], $service->exportConfiguration('jira')['components']['flows']);
		$this->assertSame(
			['issues-poll' => ['action' => 'create', 'uuid' => 'f-1']],
			$service->importConfiguration(['components' => ['flows' => ['issues-poll' => ['name' => 'Issues poll']]]])['flows']
		);

		$this->expectException(\InvalidArgumentException::class);
		$this->buildService()->importConfiguration(['components' => ['flows' => ['issues-poll' => ['name' => 'Issues poll']]]]);
	}//end testFlowsTravelWithTheConfiguration()

	/**
	 * The document's configuration is the one every entity names, or none when they name several or none.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-a-configuration-export-carries-its-member-flows
	 */
	public function testDocumentConfiguration(): void {
		$this->assertSame('jira', ConfigurationService::documentConfiguration(components: [
			'sources' => ['jira-api' => ['configurations' => ['jira']]],
			'synchronizations' => ['jira-issues' => ['configurations' => ['jira']]],
		]));
		$this->assertNull(ConfigurationService::documentConfiguration(components: [
			'sources' => ['a' => ['configurations' => ['jira']], 'b' => ['configurations' => ['github']]],
		]));
		$this->assertNull(ConfigurationService::documentConfiguration(components: ['flows' => ['x' => ['configurations' => ['jira']]]]));
	}//end testDocumentConfiguration()

	public function testConstructorWiresDependencies(): void {
		$this->assertInstanceOf(ConfigurationService::class, $this->service);
	}//end testConstructorWiresDependencies()

	/**
	 * Test that getEntitiesByConfiguration returns an array keyed by entity type.
	 *
	 * When no objects match the configurationId, each key must be an empty array.
	 *
	 * @return void
	 */
	public function testGetEntitiesByConfigurationReturnsKeyedArray(): void {
		// Arrange — OR returns no matching objects
		$this->orObjectService->method('findAll')
			->willReturn(['results' => [], 'total' => 0]);

		// Act
		$result = $this->service->getEntitiesByConfiguration('config-id-1');

		// Assert
		$this->assertArrayHasKey('sources', $result);
		$this->assertArrayHasKey('endpoints', $result);
		$this->assertArrayHasKey('mappings', $result);
		$this->assertArrayHasKey('rules', $result);
		$this->assertArrayHasKey('jobs', $result);
		$this->assertArrayHasKey('synchronizations', $result);
	}//end testGetEntitiesByConfigurationReturnsKeyedArray()

	/**
	 * Test that getEntitiesByConfiguration filters by configurationId.
	 *
	 * An entity whose 'configurations' array does NOT contain the requested ID
	 * must be excluded from the result.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#scenario-members-of-a-configuration-are-exported-non-members-excluded
	 */
	public function testGetEntitiesByConfigurationFiltersOutUnrelatedEntities(): void {
		// Arrange — one source with a different configuration ID
		$sourceEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['slug' => 'my-source', 'configurations' => ['other-config-id']],
			'source-uuid-1'
		);

		$this->orObjectService->method('findAll')
			->willReturn(['results' => [$sourceEntity], 'total' => 1]);

		// Act
		$result = $this->service->getEntitiesByConfiguration('config-id-2');

		// Assert — 'my-source' must not appear because it belongs to 'other-config-id'
		$this->assertArrayNotHasKey('my-source', $result['sources']);
	}//end testGetEntitiesByConfigurationFiltersOutUnrelatedEntities()

	/**
	 * Test that exportConfiguration returns a JSON-serialisable array with the
	 * OAS-style 'components' envelope.
	 *
	 * Since `retrofit-2026-05-25-configuration-export-import` the export wraps
	 * the entity-type buckets under a top-level `components` key (so the export
	 * matches the OAS Components Object shape consumers expect). The previous
	 * test asserted the legacy flat shape; this asserts the current contract.
	 *
	 * @return void
	 */
	public function testExportConfigurationReturnsStructuredArray(): void {
		// Arrange — no objects, so export is essentially empty.
		$this->orObjectService->method('findAll')
			->willReturn(['results' => [], 'total' => 0]);

		// Act.
		$result = $this->service->exportConfiguration('export-config-id');

		// Assert — top-level OAS-style envelope.
		$this->assertIsArray($result);
		$this->assertArrayHasKey('components', $result);
		$this->assertIsArray($result['components']);

		// Each entity type bucket lives inside `components` and is an array
		// (empty here because no matching objects, but the keys must exist).
		foreach (['sources', 'endpoints', 'mappings', 'rules', 'jobs', 'synchronizations'] as $bucket) {
			$this->assertArrayHasKey($bucket, $result['components'], "missing bucket: $bucket");
			$this->assertIsArray($result['components'][$bucket], "bucket not array: $bucket");
		}
	}//end testExportConfigurationReturnsStructuredArray()

	/**
	 * Test that getEntitiesByConfiguration indexes matching entities by slug.
	 *
	 * Uses `willReturnCallback` keyed on the schema filter — `getEntitiesByConfiguration`
	 * issues six separate `findAll()` calls (one per schema). PHPUnit's
	 * `->method()->willReturn()` queues a fresh return per invocation, so a
	 * naive `willReturn([$source])` would have the source land in whichever
	 * bucket happens to be the second call (see ObjectServiceMockBuilder's
	 * matcher-queueing note — that was the original test drift).
	 *
	 * @return void
	 */
	public function testGetEntitiesByConfigurationIndexesBySlug(): void {
		// Arrange — a source whose 'configurations' array contains our config ID.
		$targetConfigId = 'config-id-3';
		$sourceEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'slug' => 'source-a',
				'configurations' => [$targetConfigId],
				'name' => 'Source A',
			],
			'source-uuid-2'
		);

		// Rebuild the OR mock so we can install a callback-based findAll
		// without colliding with the empty-default queued in setUp().
		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->orObjectService->method('findAll')
			->willReturnCallback(static function (array $config) use ($sourceEntity): array {
				$schema = ($config['filters']['schema'] ?? '');
				if ($schema === 'source') {
					return ['results' => [$sourceEntity], 'total' => 1];
				}

				return ['results' => [], 'total' => 0];
			});

		// Rewire the service with the fresh mock.
		$this->service = $this->buildService();

		// Act.
		$result = $this->service->getEntitiesByConfiguration($targetConfigId);

		// Assert — entity indexed under its slug in the sources bucket only.
		$this->assertArrayHasKey('source-a', $result['sources']);
		$this->assertSame('Source A', $result['sources']['source-a']['name']);

		// Sanity: it must NOT have been mis-bucketed elsewhere.
		foreach (['endpoints', 'mappings', 'rules', 'jobs', 'synchronizations'] as $otherBucket) {
			$this->assertArrayNotHasKey('source-a', $result[$otherBucket], "source-a leaked into $otherBucket");
		}
	}//end testGetEntitiesByConfigurationIndexesBySlug()

	/**
	 * TC-8 / secret-hygiene Task 7 — cross-entity export-leak regression.
	 *
	 * One instance of every one of the six entity types is tagged with the
	 * same configuration id and seeded with a distinct secret-shaped value
	 * under a differently-named `configuration` field (`password`, `token`,
	 * `client_secret`, `apikey`, `Authorization` header, `Cookie` header).
	 * The JSON-serialised `exportConfiguration()` output must not contain any
	 * of the six seeded plaintext values as a substring.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#requirement-req-005--redact-source-credentials-from-exported-configurations
	 * @spec openspec/specs/configuration-export-import/spec.md#scenario-exporting-every-entity-type-in-one-configuration-produces-zero-secret-shaped-values-regression
	 */
	public function testExportConfigurationLeaksNoSecretShapedValueForAnyEntityType(): void {
		$configId = 'secret-hygiene-config-1';

		[$plaintextSecrets, $entitiesBySchema] = $this->secretBearingEntities($configId);

		// Rebuild the OR mock with a schema-keyed findAll (see the
		// matcher-queueing note on testGetEntitiesByConfigurationIndexesBySlug).
		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->orObjectService->method('findAll')
			->willReturnCallback(static function (array $config) use ($entitiesBySchema): array {
				$schema = ($config['filters']['schema'] ?? '');
				if (isset($entitiesBySchema[$schema]) === true) {
					return ['results' => [$entitiesBySchema[$schema]], 'total' => 1];
				}

				return ['results' => [], 'total' => 0];
			});

		$this->service = $this->buildService();

		// Act.
		$export = $this->service->exportConfiguration($configId);
		$exportJson = json_encode($export);

		// Assert: every entity type made it INTO the export (the redaction
		// must not work by simply dropping the entities).
		foreach (['sources', 'endpoints', 'mappings', 'rules', 'jobs', 'synchronizations'] as $bucket) {
			$this->assertNotEmpty($export['components'][$bucket], "expected bucket '$bucket' to contain the seeded entity");
		}

		// Assert: none of the six seeded plaintext secrets survive anywhere
		// in the JSON-serialised export.
		foreach ($plaintextSecrets as $entityType => $plaintext) {
			$this->assertStringNotContainsString(
				$plaintext,
				$exportJson,
				"plaintext secret for entity type '$entityType' leaked into the export"
			);
		}

		// Assert: the redaction placeholder is present (masking, not omission).
		$this->assertStringContainsString('***REDACTED***', $exportJson);
	}//end testExportConfigurationLeaksNoSecretShapedValueForAnyEntityType()

	/**
	 * One entity of each of the six exportable types, each carrying a
	 * plaintext secret in its configuration, all linked to $configId.
	 *
	 * @param string $configId The configuration the entities belong to.
	 *
	 * @return array{0: array<string,string>, 1: array<string,mixed>} The plaintext secrets by type and the entities by schema.
	 */
	private function secretBearingEntities(string $configId): array {
		$plaintextSecrets = [
			'source' => 'live-source-password-111',
			'endpoint' => 'live-endpoint-token-222',
			'mapping' => 'live-mapping-client-secret-333',
			'rule' => 'live-rule-apikey-444',
			'job' => 'Bearer live-job-authorization-555',
			'synchronization' => 'session=live-sync-cookie-666',
		];

		$entitiesBySchema = [
			'source' => ObjectServiceMockBuilder::objectEntity(
				$this,
				[
					'slug' => 'sec-source',
					'configurations' => [$configId],
					'configuration' => ['password' => $plaintextSecrets['source']],
				],
				'sec-source-uuid'
			),
			'endpoint' => ObjectServiceMockBuilder::objectEntity(
				$this,
				[
					'slug' => 'sec-endpoint',
					'configurations' => [$configId],
					'configuration' => ['token' => $plaintextSecrets['endpoint']],
				],
				'sec-endpoint-uuid'
			),
			'mapping' => ObjectServiceMockBuilder::objectEntity(
				$this,
				[
					'slug' => 'sec-mapping',
					'configurations' => [$configId],
					'configuration' => ['client_secret' => $plaintextSecrets['mapping']],
				],
				'sec-mapping-uuid'
			),
			'rule' => ObjectServiceMockBuilder::objectEntity(
				$this,
				[
					'slug' => 'sec-rule',
					'configurations' => [$configId],
					'configuration' => ['action' => ['apikey' => $plaintextSecrets['rule']]],
				],
				'sec-rule-uuid'
			),
			'job' => ObjectServiceMockBuilder::objectEntity(
				$this,
				[
					'slug' => 'sec-job',
					'configurations' => [$configId],
					'configuration' => ['headers' => ['Authorization' => $plaintextSecrets['job']]],
				],
				'sec-job-uuid'
			),
			'synchronization' => ObjectServiceMockBuilder::objectEntity(
				$this,
				[
					'slug' => 'sec-sync',
					'configurations' => [$configId],
					'configuration' => ['headers' => ['Cookie' => $plaintextSecrets['synchronization']]],
				],
				'sec-sync-uuid'
			),
		];

		return [$plaintextSecrets, $entitiesBySchema];
	}//end secretBearingEntities()

	/**
	 * Importing an exported configuration writes every one of the six entity
	 * types without its credentials: no plaintext secret and no redaction mask
	 * reaches the target environment, so an operator has to re-enter them there.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#scenario-imported-entity-has-no-credentials-and-needs-re-entry
	 */
	public function testAnImportedExportCarriesNoCredentialsForAnyEntityType(): void {
		$configId = 'round-trip-config-1';
		[$plaintextSecrets, $entitiesBySchema] = $this->secretBearingEntities($configId);

		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->orObjectService->method('findAll')
			->willReturnCallback(static function (array $config) use ($entitiesBySchema): array {
				$schema = ($config['filters']['schema'] ?? '');
				if (isset($entitiesBySchema[$schema]) === true) {
					return ['results' => [$entitiesBySchema[$schema]], 'total' => 1];
				}

				return ['results' => [], 'total' => 0];
			});
		$export = $this->buildService()->exportConfiguration($configId);

		// The target environment holds nothing yet: every entity is created.
		$saved = [];
		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->orObjectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);
		$this->orObjectService->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$saved) {
				$saved[$options->target->schema][] = (array)$object;
				return ObjectServiceMockBuilder::objectEntity($this, (array)$object, 'imported-' . count($saved));
			}
		);

		// exportConfiguration() lists each bucket's entities per variant; the
		// importer reads a bucket as entities keyed by slug, so key them so.
		$document = ['components' => []];
		foreach ($export['components'] as $bucket => $variants) {
			foreach (array_merge(...array_values($variants)) as $entity) {
				$document['components'][$bucket][$entity['slug']] = $entity;
			}
		}

		$this->buildService()->importConfiguration($document);

		$this->assertEqualsCanonicalizing(array_keys($entitiesBySchema), array_keys($saved));
		$savedJson = (string)json_encode($saved);
		foreach ($plaintextSecrets as $entityType => $plaintext) {
			$this->assertStringNotContainsString($plaintext, $savedJson, "imported $entityType carries its plaintext secret");
		}

		// Nor is the export's mask written as if it were the credential: the
		// value is absent, so the target environment has to have it re-entered.
		$this->assertStringNotContainsString('***REDACTED***', $savedJson);
		$this->assertArrayNotHasKey('password', ($saved['source'][0]['configuration'] ?? []));
		$this->assertArrayNotHasKey('apikey', ($saved['rule'][0]['configuration']['action'] ?? []));
		$this->assertArrayNotHasKey('Authorization', ($saved['job'][0]['configuration']['headers'] ?? []));
		$this->assertSame('sec-source', $saved['source'][0]['slug']);
	}//end testAnImportedExportCarriesNoCredentialsForAnyEntityType()

	/**
	 * environments-and-promotion REQ-010 regression — importing an OAS
	 * document whose Source carries a `credentialRef` that does not
	 * correspond to any credential broker entry on the importing
	 * environment does NOT block the write: the Source is created exactly
	 * as REQ-003 describes, with the reference stored verbatim (no
	 * exception at import time — the dangling reference only surfaces later
	 * when that Source is actually dispatched).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#requirement-credentialref-authentication-placeholders-pass-through-export-and-import-unresolved-and-untranslated-req-010
	 * @spec openspec/specs/configuration-export-import/spec.md#scenario-importing-a-credentialref-that-does-not-resolve-on-the-target-does-not-block-the-write
	 */
	public function testImportConfigurationDoesNotBlockOnNonResolvingCredentialRef(): void {
		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->orObjectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);

		$savedCapture = null;
		$this->orObjectService->method('saveObject')
			->willReturnCallback(
				function ($object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$savedCapture) {
					$register = $options->target->register;
					$schema = $options->target->schema;
					$uuid = $options->uuid;
					$savedCapture = $object;
					return ObjectServiceMockBuilder::objectEntity($this, (array)$object, 'imported-source-uuid');
				}
			);

		$this->service = $this->buildService();

		$oas = [
			'components' => [
				'sources' => [
					'my-api-source' => [
						'slug' => 'my-api-source',
						'name' => 'My API Source',
						'configuration' => [
							'authentication' => [
								'credentialRef' => ['credentialId' => 'non-resolving-uuid-on-this-environment'],
							],
						],
					],
				],
			],
		];

		// Act — must not throw.
		$result = $this->service->importConfiguration($oas);

		// Assert: the Source was written (REQ-003), and the credentialRef
		// survives the write verbatim — REQ-004's translation vocabulary
		// does not include `authentication`, so it is untouched.
		$this->assertArrayHasKey('my-api-source', $result['sources']);
		$this->assertSame(
			'non-resolving-uuid-on-this-environment',
			$savedCapture['configuration']['authentication']['credentialRef']['credentialId']
		);
	}//end testImportConfigurationDoesNotBlockOnNonResolvingCredentialRef()

}//end class
