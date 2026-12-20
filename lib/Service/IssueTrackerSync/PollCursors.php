<?php

/**
 * The polling cursor of each repository: the newest updated_at a complete fetch saw.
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
 * One app-config JSON map, repository (lower case) to an ISO 8601 UTC time. A repository with no
 * cursor has not been polled yet, so its next poll is the first backfill (REQ-ITS-004).
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
 */
final class PollCursors {

	/**
	 * The app-config key holding the cursors.
	 */
	public const APP_CONFIG_KEY = 'issue_tracker_sync_cursors';

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $appConfig The app configuration.
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * The cursor of a repository.
	 *
	 * @param string $repository The repository, owner/name.
	 *
	 * @return string|null The ISO 8601 UTC time, or null before the first complete fetch.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function get(string $repository): ?string {
		$cursor = ($this->all()[strtolower($repository)] ?? null);
		if (is_string($cursor) === false || $cursor === '') {
			return null;
		}

		return $cursor;
	}//end get()

	/**
	 * Move the cursor of a repository.
	 *
	 * @param string $repository The repository, owner/name.
	 * @param string $cursor     The ISO 8601 UTC time.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function set(string $repository, string $cursor): void {
		$all = $this->all();
		$all[strtolower($repository)] = $cursor;
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::APP_CONFIG_KEY, (string) json_encode($all));
	}//end set()

	/**
	 * Every stored cursor.
	 *
	 * @return array<string, mixed>
	 */
	private function all(): array {
		$decoded = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, self::APP_CONFIG_KEY, '{}'), true);
		if (is_array($decoded) === false) {
			return [];
		}

		return $decoded;
	}//end all()
}//end class
