<?php

/**
 * Repair step that moves an installed instance to the admin-only write default
 * for engine configuration, once, and only where the value is still untouched.
 *
 * Security review #3043 (findings iq-a-f1, iq-b-f2) closed the default-open
 * writes on the engine-config schemas: 99-engine-config-lockdown.json makes
 * create, update and delete admin-only, and `lib/actions.seed.json` now seeds
 * the matching `object.<schema>.<verb>` rights as `["admin"]`. The seed only
 * reaches a fresh install: `InitializeActions` leaves a stored matrix alone,
 * and `ApplyObjectRights` would write the old `["admin", "authenticated"]`
 * value straight back onto the schemas, reopening them. This step carries the
 * new default to an installed matrix before `ApplyObjectRights` runs.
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
 * @link https://conduction.nl
 *
 * @spec openspec/specs/action-authorization/spec.md#requirement-configuration-objects-are-written-by-administrators-unless-delegated-req-arc-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use JsonException;
use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;

/**
 * Narrows the untouched object write rights of the engine-config schemas to admin.
 *
 * Decision rule on the stored matrix, per `object.<schema>.<create|update|delete>`:
 * - empty matrix: nothing, the seeding step owns an empty matrix;
 * - entry absent: nothing, ApplyObjectRights then leaves the register's block in force;
 * - entry exactly the old seed (`admin` and `authenticated`, in any order): write `["admin"]`;
 * - anything else: an administrator chose it, leave it.
 *
 * The old seed cannot be told apart from an administrator who chose every
 * signed-in user on purpose, so that choice is narrowed too; the upgrade note
 * in docs/administrators/upgrade-review-engine-config.md says how to grant it
 * again. The step runs once: a marker stops a later upgrade from narrowing a
 * value an administrator set back afterwards.
 *
 * @spec openspec/specs/action-authorization/spec.md#requirement-configuration-objects-are-written-by-administrators-unless-delegated-req-arc-005
 */
class NarrowEngineConfigWriteDefaults implements IRepairStep {

	/**
	 * The engine-config schemas that are on the object rights screen.
	 *
	 * @var array<int, string>
	 */
	public const SCHEMAS = ['mapping', 'synchronization', 'job', 'endpoint', 'event_subscription'];

	/**
	 * The verbs the lockdown makes admin-only; read stays open to signed-in users.
	 *
	 * @var array<int, string>
	 */
	public const VERBS = ['create', 'update', 'delete'];

	/**
	 * The value the seed held before the lockdown.
	 *
	 * @var array<int, string>
	 */
	public const OLD_DEFAULT = ['admin', 'authenticated'];

	/**
	 * The value the seed holds now.
	 *
	 * @var array<int, string>
	 */
	public const NEW_DEFAULT = ['admin'];

	/**
	 * The IAppConfig key that records the step has run.
	 *
	 * @var string
	 */
	public const MARKER_KEY = 'engine_config_write_default_narrowed';

	/**
	 * Constructor.
	 *
	 * @param ActionAuthServiceInterface $actionAuth The action matrix store.
	 * @param IAppConfig                 $appConfig  Holds the run-once marker.
	 * @param LoggerInterface            $logger     PSR logger.
	 */
	public function __construct(
		private readonly ActionAuthServiceInterface $actionAuth,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Repair-step name.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/action-authorization/spec.md#requirement-configuration-objects-are-written-by-administrators-unless-delegated-req-arc-005
	 */
	public function getName(): string {
		return 'Make engine configuration writes admin-only where the default was never changed';
	}//end getName()

	/**
	 * Narrow the untouched write defaults, once.
	 *
	 * @param IOutput $output Repair output channel.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/action-authorization/spec.md#requirement-configuration-objects-are-written-by-administrators-unless-delegated-req-arc-005
	 */
	public function run(IOutput $output): void {
		if ($this->appConfig->getValueBool(AppIdentity::APP_ID, self::MARKER_KEY, false) === true) {
			return;
		}

		$matrix = $this->actionAuth->getMatrix();
		if (count($matrix) === 0) {
			// The seeding step owns an empty matrix; try again on the next upgrade.
			return;
		}

		$narrowed = self::narrow(matrix: $matrix);
		if ($narrowed !== [] && $this->store(narrowing: ['matrix' => $matrix, 'narrowed' => $narrowed], output: $output) === false) {
			return;
		}

		$this->appConfig->setValueBool(AppIdentity::APP_ID, self::MARKER_KEY, true);
	}//end run()

	/**
	 * Replace every untouched old default in the matrix with the new one.
	 *
	 * @param array<string, mixed> $matrix The matrix, narrowed in place.
	 *
	 * @return string[] The actions that were narrowed.
	 */
	private static function narrow(array &$matrix): array {
		$narrowed = [];
		foreach (self::SCHEMAS as $schema) {
			foreach (self::VERBS as $verb) {
				$action = 'object.' . $schema . '.' . $verb;
				if (isset($matrix[$action]) === false || self::isOldDefault(groups: $matrix[$action]) === false) {
					continue;
				}

				$matrix[$action] = self::NEW_DEFAULT;
				$narrowed[]      = $action;
			}
		}

		return $narrowed;
	}//end narrow()

	/**
	 * Save the narrowed matrix and report it; false when saving failed.
	 *
	 * @param array<string, mixed> $narrowing The narrowed `matrix` and the actions that were `narrowed`.
	 * @param IOutput              $output    Repair output channel.
	 *
	 * @return bool
	 */
	private function store(array $narrowing, IOutput $output): bool {
		$narrowed = $narrowing['narrowed'];
		try {
			$this->actionAuth->setMatrix(matrix: $narrowing['matrix']);
		} catch (JsonException $e) {
			$output->warning('Could not narrow the engine configuration write rights: ' . $e->getMessage());
			$this->logger->error('[integriq] engine configuration write rights not narrowed: ' . $e->getMessage());
			return false;
		}

		$output->info('Engine configuration writes are admin-only now: ' . implode(', ', $narrowed) . '.');
		$this->logger->info('[integriq] narrowed the untouched engine configuration write rights to admin', ['actions' => $narrowed]);
		return true;
	}//end store()

	/**
	 * Whether a stored value is the old seed, in any order.
	 *
	 * @param mixed $groups The stored groups.
	 *
	 * @return bool
	 */
	private static function isOldDefault(mixed $groups): bool {
		if (is_array($groups) === false) {
			return false;
		}

		$sorted = array_values($groups);
		sort($sorted);

		return $sorted === self::OLD_DEFAULT;
	}//end isOldDefault()
}//end class
