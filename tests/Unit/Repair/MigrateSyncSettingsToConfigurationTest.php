<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\MigrateSyncSettingsToConfiguration;
use OCA\Integriq\Service\ConfigurationHandlers\AppConfigMigrationPlan;
use OCA\Integriq\Service\ConfigurationHandlers\FlowHandler;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Old sync settings move into the package's objects once, and the old keys go after a good flow run.
 *
 * @spec openspec/changes/integration-configuration-packages/specs/jira-tempo-sync/spec.md#requirement-old-settings-move-into-the-configuration-once-req-jts-035
 */
final class MigrateSyncSettingsToConfigurationTest extends TestCase {

	/**
	 * App config, in memory.
	 *
	 * @var array<string, string>
	 */
	private array $config = [];

	/**
	 * Stored objects by "type/slug".
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $objects = [];

	/**
	 * Saves made, as [type, uuid, data].
	 *
	 * @var list<array{0: string, 1: string, 2: array<string, mixed>}>
	 */
	private array $saved = [];

	/**
	 * The flows the flow service lists.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $flows = [];

	/**
	 * A package directory holding one plan.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->root = sys_get_temp_dir() . '/iq-plan-' . bin2hex(random_bytes(4));
		mkdir($this->root . '/demo', 0777, true);
		file_put_contents(
			$this->root . '/demo/' . MigrateSyncSettingsToConfiguration::PLAN_FILE,
			(string)json_encode(
				[
					'configuration' => 'demo',
					'requires'      => 'demo_sync',
					'appConfig'     => ['demo_sync', 'demo_sync_cursors'],
					'warnWhenSet'   => ['demo_sync:secret'],
					'writes'        => [
						['from' => 'demo_sync', 'path' => 'site', 'type' => 'mapping', 'slug' => 'demo-settings', 'to' => 'mapping.site', 'encode' => 'json'],
						['from' => 'demo_sync', 'path' => 'site', 'type' => 'source', 'slug' => 'demo-api', 'to' => 'location'],
						['from' => 'demo_sync', 'path' => 'projects', 'type' => 'synchronization', 'slug' => 'demo-items', 'to' => 'sourceConfig.query.q', 'template' => 'project in ({{ value }})'],
						['from' => 'demo_sync', 'path' => 'crm.enabled', 'type' => 'mapping', 'slug' => 'demo-settings', 'to' => 'mapping.crm', 'encode' => 'json', 'jsonPath' => 'enabled'],
						['from' => 'demo_sync', 'path' => 'unset', 'type' => 'mapping', 'slug' => 'demo-settings', 'to' => 'mapping.never'],
						['from' => 'demo_sync_cursors', 'path' => 'items', 'type' => 'synchronization', 'slug' => 'demo-items', 'to' => 'cursorWatermark'],
					],
					'completedBy'   => 'demo-poll',
					'remove'        => ['demo_sync', 'demo_sync_cursors'],
				]
			)
		);

		$this->config  = [
			'demo_sync'         => (string)json_encode(['site' => 'https://tracker.example', 'projects' => ['AB', 'CD'], 'crm' => ['enabled' => true], 'secret' => 's3cret-not-real']),
			'demo_sync_cursors' => (string)json_encode(['items' => '2026-12-01T10:00:00+00:00']),
		];
		$this->objects = [
			'mapping/demo-settings'        => ['id' => 'u-1', 'slug' => 'demo-settings', 'mapping' => ['site' => '""', 'crm' => '{"enabled":false,"stages":{}}']],
			'source/demo-api'              => ['id' => 'u-2', 'slug' => 'demo-api', 'location' => ''],
			'synchronization/demo-items'   => ['id' => 'u-3', 'slug' => 'demo-items', 'sourceConfig' => ['query' => ['q' => 'all']]],
		];
	}//end setUp()

	/**
	 * Remove the package directory.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		@unlink($this->root . '/demo/' . MigrateSyncSettingsToConfiguration::PLAN_FILE);
		@rmdir($this->root . '/demo');
		@rmdir($this->root);
		parent::tearDown();
	}//end tearDown()

	/**
	 * The step under test, over the in-memory doubles.
	 *
	 * @return MigrateSyncSettingsToConfiguration
	 */
	private function step(): MigrateSyncSettingsToConfiguration {
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('findAll')->willReturnCallback(
			fn (array $config=[]): array => ['results' => array_values(array_filter([($this->objects[$config['filters']['schema'] . '/' . $config['filters']['slug']] ?? null)]))]
		);
		$objects->method('saveObject')->willReturnCallback(
			function (array $object, $options) {
				$type = $options->target->schema;
				if ($object['slug'] === 'refused') {
					throw new \RuntimeException('refused');
				}

				$this->saved[] = [$type, (string)$options->uuid, $object];
				$this->objects[$type . '/' . $object['slug']] = ['id' => $options->uuid] + $object;
				return new ObjectEntity();
			}
		);

		$flows = new class($this) {
			/**
			 * @param MigrateSyncSettingsToConfigurationTest $test The test holding the flows.
			 */
			public function __construct(private readonly MigrateSyncSettingsToConfigurationTest $test) {
			}

			/**
			 * @return list<array<string, mixed>>
			 */
			public function findAll(): array {
				return $this->test->listedFlows();
			}
		};

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap([[OrObjectService::class, $objects], [FlowHandler::FLOW_SERVICE_CLASS, $flows]]);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default=''): string => ($this->config[$key] ?? $default));
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->config[$key] = $value;
				return true;
			}
		);
		$appConfig->method('deleteKey')->willReturnCallback(
			function (string $app, string $key): void {
				unset($this->config[$key]);
			}
		);

		return new MigrateSyncSettingsToConfiguration(container: $container, appConfig: $appConfig, logger: new NullLogger(), packagesRoot: $this->root);
	}//end step()

	/**
	 * The flows the flow service double lists.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function listedFlows(): array {
		return $this->flows;
	}//end listedFlows()

	/**
	 * The recorded state for the demo package.
	 *
	 * @return array<string, mixed>
	 */
	private function state(): array {
		return (array)(json_decode($this->config[MigrateSyncSettingsToConfiguration::STATE_KEY] ?? '{}', true)['demo'] ?? []);
	}//end state()

	/**
	 * The first run copies every listed value into its object, records the migration and keeps the old keys.
	 *
	 * @return void
	 */
	public function testFirstRunMovesTheSettings(): void {
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with($this->logicalAnd($this->stringContains('demo_sync.secret'), $this->logicalNot($this->stringContains('s3cret'))));

		$this->step()->run($output);

		$this->assertSame('"https://tracker.example"', $this->objects['mapping/demo-settings']['mapping']['site']);
		$this->assertSame(['enabled' => true, 'stages' => []], json_decode($this->objects['mapping/demo-settings']['mapping']['crm'], true));
		$this->assertArrayNotHasKey('never', $this->objects['mapping/demo-settings']['mapping']);
		$this->assertSame('https://tracker.example', $this->objects['source/demo-api']['location']);
		$this->assertSame('project in (AB, CD)', $this->objects['synchronization/demo-items']['sourceConfig']['query']['q']);
		$this->assertSame('2026-12-01T10:00:00+00:00', $this->objects['synchronization/demo-items']['cursorWatermark']);
		$this->assertCount(3, $this->saved);
		$this->assertArrayHasKey('migratedAt', $this->state());
		$this->assertArrayHasKey('demo_sync', $this->config);
	}//end testFirstRunMovesTheSettings()

	/**
	 * A second run writes nothing, and the old keys stay while the flow has not run successfully.
	 *
	 * @return void
	 */
	public function testSecondRunChangesNothing(): void {
		$this->step()->run($this->createMock(IOutput::class));
		$this->saved = [];
		$this->flows = [['name' => 'demo-poll', 'status' => 'error', 'lastRun' => '2026-12-21T10:00:00+00:00']];

		$this->step()->run($this->createMock(IOutput::class));

		$this->assertSame([], $this->saved);
		$this->assertArrayHasKey('demo_sync', $this->config);
		$this->assertArrayNotHasKey('removedAt', $this->state());
	}//end testSecondRunChangesNothing()

	/**
	 * After the named flow ran successfully, the old keys go, once.
	 *
	 * @return void
	 */
	public function testOldKeysGoAfterASuccessfulRun(): void {
		$this->step()->run($this->createMock(IOutput::class));
		$this->flows = [['name' => 'demo-poll', 'status' => 'ok', 'lastRun' => '2026-12-21T10:00:00+00:00']];

		$this->step()->run($this->createMock(IOutput::class));

		$this->assertArrayNotHasKey('demo_sync', $this->config);
		$this->assertArrayNotHasKey('demo_sync_cursors', $this->config);
		$this->assertArrayHasKey('removedAt', $this->state());

		$this->saved = [];
		$this->config['demo_sync'] = (string)json_encode(['site' => 'https://other.example']);
		$this->step()->run($this->createMock(IOutput::class));
		$this->assertSame([], $this->saved);
	}//end testOldKeysGoAfterASuccessfulRun()

	/**
	 * A plan whose objects are not imported yet waits, and moves nothing.
	 *
	 * @return void
	 */
	public function testWaitsForTheImport(): void {
		unset($this->objects['source/demo-api']);

		$this->step()->run($this->createMock(IOutput::class));

		$this->assertSame([], $this->saved);
		$this->assertSame([], $this->state());
	}//end testWaitsForTheImport()

	/**
	 * A save the register refuses leaves the migration unrecorded, so the next run tries again.
	 *
	 * @return void
	 */
	public function testRefusedSaveIsRetried(): void {
		$this->objects['source/demo-api']['slug'] = 'refused';

		$this->step()->run($this->createMock(IOutput::class));

		$this->assertSame([], $this->state());
	}//end testRefusedSaveIsRetried()

	/**
	 * Without the old settings the plan does nothing.
	 *
	 * @return void
	 */
	public function testNothingToMove(): void {
		unset($this->config['demo_sync']);

		$this->step()->run($this->createMock(IOutput::class));

		$this->assertSame([], $this->saved);
		$this->assertSame([], $this->state());
	}//end testNothingToMove()

	/**
	 * The shipped plans name only objects their package ships.
	 *
	 * @return void
	 */
	public function testShippedPlansResolve(): void {
		$root = __DIR__ . '/../../../configurations/';
		foreach (glob($root . '*/' . MigrateSyncSettingsToConfiguration::PLAN_FILE) as $path) {
			$plan = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
			$dir  = dirname($path);
			foreach ($plan['writes'] as $write) {
				$this->assertFileExists($dir . '/' . $write['type'] . 's/' . $write['slug'] . '.json', basename($dir) . ': ' . $write['to']);
			}

			$this->assertFileExists($dir . '/flows/' . $plan['completedBy'] . '.json');
			$writes = (new AppConfigMigrationPlan())->writes(plan: $plan, stored: []);
			$this->assertSame([], $writes, 'Nothing is written without old settings.');
		}
	}//end testShippedPlansResolve()
}//end class
