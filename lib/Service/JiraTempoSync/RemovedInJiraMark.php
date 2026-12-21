<?php

/**
 * The removed-in-jira mark on a stored case.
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

/**
 * Builds the payload that sets a case's `trackerStatus` to `removed-in-jira`
 * and leaves every other property as it is. Shared by the weekly reconcile and
 * the webhook receiver, so both write the same mark.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
final class RemovedInJiraMark {
	/**
	 * The upsert payload that marks one stored case.
	 *
	 * @param array<string, mixed> $case The stored case, with its `id` and `properties`.
	 *
	 * @return array<string, mixed> The payload for the object upserter.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function payload(array $case): array {
		return [
			'@self'      => ['id' => (string) ($case['id'] ?? '')],
			'properties' => self::marked(properties: (array) ($case['properties'] ?? [])),
		];
	}//end payload()

	/**
	 * Whether a stored case already carries the mark.
	 *
	 * @param array<string, mixed> $case The stored case.
	 *
	 * @return bool True when it is already marked.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function isMarked(array $case): bool {
		$values = array_column((array) ($case['properties'] ?? []), 'value', 'name');
		return ($values[JiraReconcile::STATUS_FIELD] ?? null) === JiraReconcile::REMOVED;
	}//end isMarked()

	/**
	 * The properties with the status set, or appended when the case has none yet.
	 *
	 * @param list<array<string, mixed>> $properties The stored properties.
	 *
	 * @return list<array<string, mixed>> The marked properties.
	 */
	private static function marked(array $properties): array {
		foreach ($properties as $index => $property) {
			if (($property['name'] ?? null) === JiraReconcile::STATUS_FIELD) {
				$properties[$index]['value'] = JiraReconcile::REMOVED;
				return array_values($properties);
			}
		}

		$properties[] = ['name' => JiraReconcile::STATUS_FIELD, 'value' => JiraReconcile::REMOVED];
		return array_values($properties);
	}//end marked()
}//end class
