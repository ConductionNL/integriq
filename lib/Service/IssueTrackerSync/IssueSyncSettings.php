<?php

/**
 * Reads the stored issue-tracker sync configuration.
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\IssueTrackerSync;

use OCA\Integriq\Kernel\AppIdentity;
use OCP\IAppConfig;

/**
 * The stored `issueTrackerSync` configuration, read from integriq's app config.
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 */
final class IssueSyncSettings {
	/**
	 * The configuration keys the admin screen may write.
	 */
	public const KEYS = [
		'adapter',
		'repositories',
		'labelCaseTypes',
		'defaultCaseType',
		'userMap',
		'statusMap',
		'credentialId',
		'dryRun',
		'backfillClosed',
		'register',
		'schema',
		'propertyDefinitions',
	];

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $appConfig The app config.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * The current configuration; unset or broken is an empty scope.
	 *
	 * @return IssueSyncConfig
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) IssueSyncConfig::fromJson(), the value object's named constructor.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	public function current(): IssueSyncConfig {
		return IssueSyncConfig::fromJson(json: $this->appConfig->getValueString(AppIdentity::APP_ID, IssueSyncConfig::APP_CONFIG_KEY, '{}'));
	}//end current()

	/**
	 * The journal of the last run, the latest conflicts and the unmapped logins.
	 *
	 * @return IssueSyncJournal
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
	 */
	public function journal(): IssueSyncJournal {
		return new IssueSyncJournal(appConfig: $this->appConfig);
	}//end journal()

	/**
	 * What the admin screen shows: the stored configuration and the journal.
	 *
	 * @return array{configuration: array<string, mixed>, journal: array<string, mixed>}
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
	 */
	public function screen(): array {
		return ['configuration' => $this->stored(), 'journal' => $this->journal()->read()];
	}//end screen()

	/**
	 * The stored configuration as the administrator wrote it, for the admin screen.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
	 */
	public function stored(): array {
		$decoded = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, IssueSyncConfig::APP_CONFIG_KEY, '{}'), true);

		return (array) $decoded;
	}//end stored()

	/**
	 * Store a new configuration, keeping only the known keys.
	 *
	 * @param array<string, mixed> $values The configuration from the admin screen.
	 *
	 * @return array<string, mixed> The configuration as stored.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	public function save(array $values): array {
		$known = array_intersect_key($values, array_flip(self::KEYS));
		$this->appConfig->setValueString(AppIdentity::APP_ID, IssueSyncConfig::APP_CONFIG_KEY, (string) json_encode($known));

		return $this->stored();
	}//end save()
}//end class
