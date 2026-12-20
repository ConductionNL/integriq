<?php

/**
 * A small JSON state an integriq service keeps in the app config.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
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

namespace OCA\Integriq\Service\JiraTempoSync;

use OCA\Integriq\Kernel\AppIdentity;
use OCP\IAppConfig;

/**
 * Reads and keeps one JSON object under one app config key.
 *
 * The Jira and Tempo webhook registrations keep what they registered (ids,
 * fingerprint, url) here. A missing or unreadable value reads as `[]`; an
 * empty state is written as `{}`. Never holds a secret.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
final class KeptState {
	/**
	 * Constructor.
	 *
	 * @param IAppConfig $appConfig The app config.
	 * @param string     $key       The config key.
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly string $key,
	) {
	}//end __construct()

	/**
	 * The kept state.
	 *
	 * @return array<string, mixed> The state, or [].
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function read(): array {
		$state = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, $this->key, '{}'), true);
		if (is_array($state) === false) {
			return [];
		}

		return $state;
	}//end read()

	/**
	 * Keep the state.
	 *
	 * @param array<string, mixed> $state The state, or [] to forget.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function keep(array $state): void {
		$this->appConfig->setValueString(AppIdentity::APP_ID, $this->key, (string) json_encode((object) $state));
	}//end keep()
}//end class
