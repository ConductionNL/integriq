<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

/**
 * Integriq Migrate App Config Keys Repair Step.
 *
 * Repair step that carries this app's stored `IAppConfig` values across the
 * `openconnector` -> `integriq` app-id rename.
 *
 * Nextcloud namespaces `IAppConfig` by app id at the storage layer
 * (`oc_appconfig.appid`), so renaming `<id>` does not rename the rows — it
 * makes every previously stored value unreachable, because the app now asks
 * for them under a different app id. There is no in-place app-id upgrade in
 * Nextcloud: the new id is simply a different app. This step therefore copies
 * each value from the old namespace to the new one.
 *
 * WHY THIS MATTERS PARTICULARLY HERE. Several of the copied keys are not
 * conveniences:
 *   - `actions` is the ADR-023 action-authorization matrix. Both the engine's
 *     {@see \OCA\OpenRegister\AppHost\Service\GenericActionAuthService} and the
 *     bespoke {@see \OCA\Integriq\Service\ActionAuthService} that every
 *     controller's action-RBAC check enforces against read and write that one
 *     `IAppConfig` key. Losing it does not error — `InitializeActions` sees an
 *     empty matrix and re-seeds the SHIPPED DEFAULTS, so an admin who
 *     tightened an action's permissions silently gets them loosened back.
 *     That is the concrete reason this step is ordered BEFORE
 *     `InitializeActions` in `appinfo/info.xml`.
 *   - `storage_migrated` is the chain-B legacy-storage cutover marker. Read
 *     back as `'false'` it makes `MigrateLegacyStorage` believe an already
 *     migrated instance still needs migrating.
 *   - `dso_api_url`, `retention`, `part-size` and `pdok.feature_flag` are
 *     admin-set operational values that every reader supplies a default for.
 *
 * WHY EVERY KEY RATHER THAN A FIXED LIST. The stored set is open-ended:
 * `EudiIssuerKeyService` writes one key per organisation scope
 * (`eudi_issuer_key_<org>`), the inline-secret repair steps write their own
 * gate markers, and past releases have written keys this app no longer reads.
 * Enumerating `IAppConfig::getKeys()` is exhaustive by construction and cannot
 * drift out of date the way a hardcoded list does.
 *
 * SAFETY. Idempotent and non-destructive:
 *   - a key is copied only when the old value is non-empty AND the new
 *     namespace does not already hold a value, so an admin edit made after the
 *     rename is never clobbered and a second run is a no-op;
 *   - the old `openconnector` rows are never deleted, so a rollback to the
 *     previous app id still finds its configuration intact;
 *   - values round-trip as raw strings. `IAppConfig` stores every value as a
 *     string and the typed accessors only coerce on read, so a string
 *     round-trip cannot lose or corrupt a value written by a typed setter;
 *   - every failure is logged and the loop continues. A repair step that
 *     throws aborts the install, and a config value that could not be copied
 *     is not worth failing an install over — the app falls back to its
 *     defaults and the admin can re-enter the setting.
 *
 * WHAT THIS STEP DOES NOT TOUCH. No object data moves here. Every Integriq
 * entity is an OpenRegister object under the register slug `openconnector`,
 * and that slug is deliberately NOT renamed — see the comment on
 * `components.registers` in `lib/Settings/integriq_register.json`.
 *
 * Registered under BOTH `<install>` and `<post-migration>` in
 * `appinfo/info.xml`, first in each — see the ordering comment there.
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\Integriq\Kernel\AppIdentity;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Copy every stored IAppConfig value from the openconnector namespace to integriq.
 */
class MigrateAppConfigKeys implements IRepairStep {
	/**
	 * The app-config namespace this app used before the rename.
	 *
	 * Deliberately the OLD app id. This constant is one of the few places in
	 * the app that is supposed to still say `openconnector`.
	 *
	 * @var string
	 */
	private const OLD_APP_ID = 'openconnector';

	/**
	 * Config keys Nextcloud owns for every app. These MUST NOT be copied.
	 *
	 * `AppManager::enableApp()` writes `enabled` through the deprecated
	 * `IAppConfig::setValue()`, which stores type MIXED. Copying it here with
	 * `setValueString()` stores type STRING, and the next `app:enable` then
	 * fails with an `AppConfigTypeConflictException` — permanently, because the
	 * conflict is hit before the app can run anything that would repair it.
	 * `installed_version` and `types` are Nextcloud's own bookkeeping for the
	 * app and copying the old app's values would misreport the new one.
	 *
	 * @var string[]
	 */
	private const RESERVED_KEYS = [
		'enabled',
		'installed_version',
		'types',
	];

	/**
	 * Constructor for MigrateAppConfigKeys.
	 *
	 * @param IAppConfig $appConfig The app config interface
	 * @param LoggerInterface $logger The logger interface
	 *
	 * @return void
	 */
	public function __construct(
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Get the name of this repair step.
	 *
	 * @return string
	 *
	 * @spec exclude One-off openconnector->integriq app-id rename plumbing; it
	 *       returns a human-readable label for `occ maintenance:repair` output
	 *       and adds no behaviour of its own.
	 */
	public function getName(): string {
		return 'Copy Integriq app configuration from the openconnector namespace to integriq';
	}//end getName()

	/**
	 * Run the repair step to migrate the stored app configuration.
	 *
	 * @param IOutput $output The output interface for progress reporting
	 *
	 * @return void
	 *
	 * @spec exclude One-off openconnector->integriq app-id rename plumbing: it
	 *       moves IAppConfig rows between namespaces and adds no behaviour of
	 *       its own. The settings it preserves are specified where they are
	 *       read, not here.
	 */
	public function run(IOutput $output): void {
		$keys = $this->oldKeys();
		if ($keys === []) {
			$output->info(
				'MigrateAppConfigKeys: no stored openconnector configuration on this install; nothing to do.'
			);
			return;
		}

		$counts = ['migrated' => 0, 'present' => 0, 'empty' => 0, 'reserved' => 0, 'failed' => 0];
		foreach ($keys as $key) {
			$counts[$this->migrateKey(key: $key)]++;
		}

		$output->info($this->summary(counts: $counts));
	}//end run()

	/**
	 * The one-line report of how the keys were migrated.
	 *
	 * @param array<string,int> $counts Keys per outcome.
	 *
	 * @return string The report line.
	 */
	private function summary(array $counts): string {
		return 'MigrateAppConfigKeys: ' . $counts['migrated'] . ' key(s) migrated, ' . $counts['present']
			. ' already present, ' . $counts['empty'] . ' had no value to migrate, '
			. $counts['reserved'] . ' skipped as Nextcloud-reserved.';

	}//end summary()

	/**
	 * Migrate one key, logging a failure and leaving the key under the old namespace.
	 *
	 * @param string $key The app config key.
	 *
	 * @return string The outcome: `migrated`, `present`, `empty`, `reserved` or `failed`.
	 *
	 * @spec exclude One-off openconnector->integriq app-id rename plumbing; see run().
	 */
	private function migrateKey(string $key): string {
		if (in_array($key, self::RESERVED_KEYS, strict: true) === true) {
			return 'reserved';
		}

		/* The two READS belong inside the try as much as the write does.
		   A read that throws from outside it propagates out of run() and
		   aborts `occ upgrade` — and because this step also runs under
		   <install>, an app that cannot finish its repair steps does not
		   enable at all, taking every route with it. That is the opposite
		   of what this class's docblock promises ("every failure is logged
		   and the loop continues"). One unreadable key is not worth an
		   install. */
		try {
			return $this->copyKey(key: $key);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Integriq: could not migrate one app config key; leaving it under the old namespace',
				['key' => $key, 'exception' => $e->getMessage()]
			);
			return 'failed';
		}

	}//end migrateKey()

	/**
	 * Copy one key's value to the new namespace unless it is empty there or already set.
	 *
	 * @param string $key The app config key.
	 *
	 * @return string The outcome: `migrated`, `present` or `empty`.
	 *
	 * @throws Throwable When the app config cannot be read or written.
	 *
	 * @spec exclude One-off openconnector->integriq app-id rename plumbing; see run().
	 */
	private function copyKey(string $key): string {
		$old = $this->appConfig->getValueString(self::OLD_APP_ID, $key, '');
		if ($old === '') {
			return 'empty';
		}

		$existing = $this->appConfig->getValueString(AppIdentity::APP_ID, $key, '');
		if ($existing !== '') {
			return 'present';
		}

		$this->appConfig->setValueString(AppIdentity::APP_ID, $key, $old);
		return 'migrated';

	}//end copyKey()

	/**
	 * Every key currently stored under the old app-config namespace.
	 *
	 * @return array<int, string> The stored key names, empty when unreadable
	 */
	private function oldKeys(): array {
		try {
			return $this->appConfig->getKeys(self::OLD_APP_ID);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Integriq: could not enumerate openconnector app config keys; skipping the migration',
				['exception' => $e->getMessage()]
			);
			return [];
		}//end try
	}//end oldKeys()
}//end class
