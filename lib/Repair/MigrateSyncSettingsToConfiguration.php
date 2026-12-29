<?php

/**
 * Integriq Migrate Provider Sync Settings To Configuration.
 *
 * Repair step: moves the settings a sync kept in app config into the
 * configuration objects of the package that replaces it, once, and removes the
 * old app-config keys after the package's flow has run successfully.
 *
 * What moves where is not in this class. Each configuration package may ship an
 * `app-config-migration.json` beside its index file; this step reads every one
 * of them. The package's objects exist only after an administrator imports it,
 * so a plan whose objects are missing waits for a later run (`occ
 * maintenance:repair`, or the next upgrade).
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/jira-tempo-sync/spec.md#requirement-old-settings-move-into-the-configuration-once-req-jts-035
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\ConfigurationHandlers\AppConfigMigrationPlannerInterface;
use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SavePolicy;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Applies the packages' app-config migration plans.
 *
 * @spec openspec/specs/jira-tempo-sync/spec.md#requirement-old-settings-move-into-the-configuration-once-req-jts-035
 */
class MigrateSyncSettingsToConfiguration implements IRepairStep {

	/**
	 * The app-config key that records, per package, when its settings moved and when its old keys went.
	 */
	public const STATE_KEY = 'configuration_app_config_migrations';

	/**
	 * The plan file a package may ship beside its index file.
	 */
	public const PLAN_FILE = 'app-config-migration.json';

	/**
	 * The flow status a successful run leaves.
	 */
	private const FLOW_OK = 'ok';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container       Resolves OpenRegister's object and flow services.
	 * @param IAppConfig         $appConfig       Holds the old settings and the migration state.
	 * @param LoggerInterface    $logger          Records skipped plans, never a value.
	 * @param AppConfigMigrationPlannerInterface $planner Plans the moves of the old settings.
	 * @param string|null        $packagesRoot    The configurations directory; integriq's own when null.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
		private readonly AppConfigMigrationPlannerInterface $planner,
		private readonly ?string $packagesRoot=null,
	) {
	}//end __construct()

	/**
	 * The step's name.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/jira-tempo-sync/spec.md#requirement-old-settings-move-into-the-configuration-once-req-jts-035
	 */
	public function getName(): string {
		return 'Move sync settings from app config into the configuration packages that replace them';
	}//end getName()

	/**
	 * Apply every package's plan that has not finished.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/jira-tempo-sync/spec.md#requirement-old-settings-move-into-the-configuration-once-req-jts-035
	 */
	public function run(IOutput $output): void {
		try {
			$objects = $this->container->get(OrObjectService::class);
		} catch (Throwable) {
			$output->info('Integriq: OpenRegister not available; the sync settings stay where they are.');
			return;
		}

		$state = $this->state();
		foreach ($this->plans() as $configuration => $plan) {
			$done = (array)($state[$configuration] ?? []);
			if (isset($done['removedAt']) === true) {
				continue;
			}

			if (isset($done['migratedAt']) === false) {
				$done += $this->migrate(objects: $objects, plan: $plan, output: $output, configuration: $configuration);
			} else if ($this->flowSucceeded(name: (string)($plan['completedBy'] ?? '')) === true) {
				$done += $this->removeOldKeys(plan: $plan, output: $output, configuration: $configuration);
			}

			if ($done !== []) {
				$state[$configuration] = $done;
			}
		}

		$this->appConfig->setValueString(AppIdentity::APP_ID, self::STATE_KEY, (string)json_encode($state));
	}//end run()

	/**
	 * Copy a plan's values into the package's objects.
	 *
	 * @param OrObjectService      $objects       OpenRegister's object service.
	 * @param array<string, mixed> $plan          The plan.
	 * @param IOutput              $output        The repair output.
	 * @param string               $configuration The package.
	 *
	 * @return array<string, int> `{migratedAt}` once every target exists, else empty.
	 */
	private function migrate(OrObjectService $objects, array $plan, IOutput $output, string $configuration): array {
		$stored = $this->stored(keys: (array)($plan['appConfig'] ?? []));
		if (trim((string)($stored[(string)($plan['requires'] ?? '')] ?? '')) === '') {
			return [];
		}

		$planner = $this->planner;
		foreach ($planner->setWarnings(plan: $plan, stored: $stored) as $found) {
			$output->warning('Integriq: ' . $found . ' holds a secret in app config; register it as a broker credential, the flows never read it there.');
		}

		[$entities, $missing] = $this->loadWrittenEntities(objects: $objects, planner: $planner, plan: $plan, stored: $stored);
		if ($missing > 0) {
			$output->info('Integriq: import the ' . $configuration . ' configuration first; its sync settings move on the next repair run.');
			return [];
		}

		if ($this->saveChanged(objects: $objects, entities: $entities) === false) {
			$output->info('Integriq: the ' . $configuration . ' sync settings did not all move; the next repair run tries again.');
			return [];
		}

		$output->info('Integriq: moved the ' . $configuration . ' sync settings into its configuration.');
		return ['migratedAt' => time()];
	}//end migrate()

	/**
	 * Load every configuration object the plan writes to and apply the writes to its data.
	 *
	 * @param OrObjectService      $objects The object service.
	 * @param AppConfigMigrationPlannerInterface $planner The planner.
	 * @param array<string, mixed> $plan    The plan.
	 * @param array<string, mixed> $stored  The stored app-config values.
	 *
	 * @return array{0: array<string, mixed>, 1: int} The entities by type/slug and the count of targets that do not exist yet.
	 */
	private function loadWrittenEntities(OrObjectService $objects, AppConfigMigrationPlannerInterface $planner, array $plan, array $stored): array {
		$missing = 0;
		$entities = [];
		foreach ($planner->writes(plan: $plan, stored: $stored) as $write) {
			$key = $write['type'] . '/' . $write['slug'];
			$entities[$key] ??= $this->find(objects: $objects, type: $write['type'], slug: $write['slug']);
			if ($entities[$key] === null) {
				$missing++;
				continue;
			}

			$entities[$key]['data'] = $planner->apply(entity: $entities[$key]['data'], write: $write);
		}

		return [$entities, $missing];
	}//end loadWrittenEntities()

	/**
	 * Save every entity whose data changed.
	 *
	 * @param OrObjectService      $objects  The object service.
	 * @param array<string, mixed> $entities The entities by type/slug.
	 *
	 * @return bool False when a save failed, after logging it.
	 */
	private function saveChanged(OrObjectService $objects, array $entities): bool {
		foreach ($entities as $key => $entity) {
			if ($entity === null || $entity['data'] === $entity['original']) {
				continue;
			}

			try {
				$this->save(objects: $objects, type: explode('/', $key)[0], entity: $entity);
			} catch (Throwable $exception) {
				$this->logger->warning('Integriq: could not save a configuration object', ['object' => $key, 'exceptionClass' => get_class($exception)]);
				return false;
			}
		}

		return true;
	}//end saveChanged()

	/**
	 * Delete a plan's old app-config keys.
	 *
	 * @param array<string, mixed> $plan          The plan.
	 * @param IOutput              $output        The repair output.
	 * @param string               $configuration The package.
	 *
	 * @return array<string, int> `{removedAt}`.
	 */
	private function removeOldKeys(array $plan, IOutput $output, string $configuration): array {
		foreach ((array)($plan['remove'] ?? []) as $key) {
			$this->appConfig->deleteKey(AppIdentity::APP_ID, (string)$key);
		}

		$output->info('Integriq: removed the old ' . $configuration . ' sync settings after a successful flow run.');
		return ['removedAt' => time()];
	}//end removeOldKeys()

	/**
	 * Whether the named flow exists and its last run succeeded.
	 *
	 * @param string $name The flow name.
	 *
	 * @return bool
	 */
	private function flowSucceeded(string $name): bool {
		if ($name === '') {
			return false;
		}

		try {
			$flows = $this->container->get(EngineFlowRunnerInterface::FLOW_SERVICE_CLASS);
			$all   = (array)$flows->findAll(null, null, null, 1000, 0);
		} catch (Throwable) {
			return false;
		}

		foreach ($all as $flow) {
			if (is_object($flow) === true && method_exists($flow, 'jsonSerialize') === true) {
				$flow = $flow->jsonSerialize();
			}

			$flow = (array)$flow;
			if (($flow['name'] ?? null) === $name && ($flow['status'] ?? null) === self::FLOW_OK && empty($flow['lastRun']) === false) {
				return true;
			}
		}

		return false;
	}//end flowSucceeded()

	/**
	 * The stored text of the listed app-config keys.
	 *
	 * @param list<mixed> $keys The keys.
	 *
	 * @return array<string, string>
	 */
	private function stored(array $keys): array {
		$stored = [];
		foreach ($keys as $key) {
			$stored[(string)$key] = $this->appConfig->getValueString(AppIdentity::APP_ID, (string)$key, '');
		}

		return $stored;
	}//end stored()

	/**
	 * The per-package migration state.
	 *
	 * @return array<string, mixed>
	 */
	private function state(): array {
		$state = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, self::STATE_KEY, '{}'), true);
		if (is_array($state) === false) {
			return [];
		}

		return $state;
	}//end state()

	/**
	 * Every package plan, keyed by the package's configuration name.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function plans(): array {
		$root  = ($this->packagesRoot ?? dirname(__DIR__, 2) . '/configurations');
		$plans = [];
		$paths = glob(rtrim($root, '/') . '/*/' . self::PLAN_FILE);
		if ($paths === false) {
			$paths = [];
		}

		foreach ($paths as $path) {
			$plan = json_decode((string)file_get_contents($path), true);
			if (is_array($plan) === false) {
				$this->logger->warning('Integriq: a configuration package migration plan is no JSON object', ['file' => basename(dirname($path))]);
				continue;
			}

			$plans[(string)($plan['configuration'] ?? basename(dirname($path)))] = $plan;
		}

		ksort($plans);
		return $plans;
	}//end plans()

	/**
	 * A package object by type and slug, with a copy to tell a change.
	 *
	 * @param OrObjectService $objects OpenRegister's object service.
	 * @param string          $type    The integriq schema: mapping, source or synchronization.
	 * @param string          $slug    The slug.
	 *
	 * @return array{uuid: string, data: array<string, mixed>, original: array<string, mixed>}|null
	 */
	private function find(OrObjectService $objects, string $type, string $slug): ?array {
		try {
			$found = $objects->findAll(
				config: ['filters' => ['register' => 'integriq', 'schema' => $type, 'slug' => $slug], 'limit' => 2],
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $exception) {
			$this->logger->warning(
				'Integriq: could not read a configuration object',
				['type' => $type, 'slug' => $slug, 'exceptionClass' => get_class($exception)]
			);
			return null;
		}

		$found = ($found['results'] ?? $found);
		$first = (array_values((array)$found)[0] ?? null);
		if ($first instanceof ObjectEntity) {
			$data = $first->getObject();
			return ['uuid' => (string)$first->getUuid(), 'data' => $data, 'original' => $data];
		}

		if (is_array($first) === true && isset($first['id']) === true) {
			return ['uuid' => (string)$first['id'], 'data' => $first, 'original' => $first];
		}

		return null;
	}//end find()

	/**
	 * Save a changed package object.
	 *
	 * @param OrObjectService                                                     $objects OpenRegister's object service.
	 * @param string                                                              $type    The integriq schema.
	 * @param array{uuid: string, data: array<string, mixed>, original: array<string, mixed>} $entity  The object.
	 *
	 * @return void
	 */
	private function save(OrObjectService $objects, string $type, array $entity): void {
		$data = $entity['data'];
		unset($data['id'], $data['@self']);
		$objects->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: 'integriq', schema: $type),
				uuid: $entity['uuid'],
				policy: new SavePolicy(silent: true)
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end save()
}//end class
