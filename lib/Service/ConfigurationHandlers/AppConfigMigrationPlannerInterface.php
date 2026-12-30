<?php

/**
 * Integriq AppConfigMigrationPlannerInterface.
 *
 * @category Service
 * @package  OCA\Integriq\Service\ConfigurationHandlers
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\ConfigurationHandlers;

/**
 * Plans how a package's old app-config settings move into its configuration objects.
 *
 * @spec openspec/specs/jira-tempo-sync/spec.md#requirement-old-settings-move-into-the-configuration-once-req-jts-035
 */
interface AppConfigMigrationPlannerInterface {

	/**
	 * The writes the plan makes from the stored settings.
	 *
	 * @param array<string, mixed>  $plan   The decoded `app-config-migration.json`.
	 * @param array<string, string> $stored App-config key => stored text.
	 *
	 * @return list<array{type: string, slug: string, to: string, value: mixed, encode: string, jsonPath: string}>
	 *
	 * @spec openspec/specs/jira-tempo-sync/spec.md#requirement-old-settings-move-into-the-configuration-once-req-jts-035
	 */
	public function writes(array $plan, array $stored): array;

	/**
	 * The secrets the plan lists that are set in app config.
	 *
	 * @param array<string, mixed>  $plan   The decoded `app-config-migration.json`.
	 * @param array<string, string> $stored App-config key => stored text.
	 *
	 * @return list<string> The `key.path` of each listed value that is set.
	 *
	 * @spec openspec/specs/jira-tempo-sync/spec.md#requirement-old-settings-move-into-the-configuration-once-req-jts-035
	 */
	public function setWarnings(array $plan, array $stored): array;

	/**
	 * The entity with one write applied.
	 *
	 * @param array<string, mixed>                                            $entity The stored entity.
	 * @param array{to: string, value: mixed, encode: string, jsonPath: string} $write  The write.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/jira-tempo-sync/spec.md#requirement-old-settings-move-into-the-configuration-once-req-jts-035
	 */
	public function apply(array $entity, array $write): array;
}//end interface
