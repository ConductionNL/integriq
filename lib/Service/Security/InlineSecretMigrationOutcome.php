<?php

/**
 * Integriq InlineSecretMigrationOutcome.
 *
 * Builds the per-field outcome records and running totals of an inline secret migration.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Security;

/**
 * Builds the per-field outcome records and running totals of an inline secret migration.
 *
 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
 */
final class InlineSecretMigrationOutcome {

	/**
	 * Add one source's counts to the running totals.
	 *
	 * @param array{migrated: int, failed: int, blocked: int, skipped: int} $totals The totals so far.
	 * @param array{migrated: int, failed: int, blocked: int, skipped: int} $result The source's outcome.
	 *
	 * @return array{migrated: int, failed: int, blocked: int, skipped: int}
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
	 */
	public function addCounts(array $totals, array $result): array {
		foreach (array_keys($totals) as $bucket) {
			$totals[$bucket] += $result[$bucket];
		}

		return $totals;
	}//end addCounts()

	/**
	 * Build one per-field outcome record + its counter bucket.
	 *
	 * @param string $field The field name.
	 * @param string|null $provider The provider id (or null).
	 * @param string $outcome The public outcome (migrated / failed / blocked / skipped).
	 * @param string $reason The machine reason code.
	 * @param string $bucket The counter bucket (migrated / failed / blocked / skipped).
	 * @param string|null $credentialId The minted credential id on success (never a secret).
	 *
	 * @return array{record: array<string, mixed>, bucket: string}
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
	 */
	public function fieldRecord(
		string $field,
		?string $provider,
		string $outcome,
		string $reason,
		string $bucket,
		?string $credentialId = null,
	): array {
		return [
			'record' => ['field' => $field, 'provider' => $provider, 'outcome' => $outcome, 'reason' => $reason, 'credentialId' => $credentialId],
			'bucket' => $bucket,
		];
	}//end fieldRecord()

}//end class
