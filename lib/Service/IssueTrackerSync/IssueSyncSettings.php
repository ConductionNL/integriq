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
}//end class
