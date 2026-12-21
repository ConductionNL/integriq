<?php

/**
 * The one entry point the issue-tracker sync's admin API calls.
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

/**
 * What the admin screen reads and writes: the stored configuration and the journal. The settings
 * and the journal stay behind it, so the controller depends on this class only.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
 */
final class IssueSyncAdmin {
	/**
	 * Constructor.
	 *
	 * @param IssueSyncSettings $settings The stored configuration and journal.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
	 */
	public function __construct(
		private readonly IssueSyncSettings $settings,
	) {
	}//end __construct()

	/**
	 * The stored configuration and the journal.
	 *
	 * @return array{configuration: array<string, mixed>, journal: array<string, mixed>}
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
	 */
	public function screen(): array {
		return ['configuration' => $this->settings->stored(), 'journal' => $this->settings->journal()->read()];
	}//end screen()

	/**
	 * Store a configuration and answer it as stored.
	 *
	 * @param array<string, mixed> $values The configuration from the screen.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	public function save(array $values): array {
		return $this->settings->save(values: $values);
	}//end save()
}//end class
