<?php

/**
 * Integriq InlineSecretMigrationOutcome.
 *
 * The bookkeeping of an inline secret migration: why a field is left alone,
 * the record of one field's outcome, and the running counts.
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
 * Builds the per-field outcome records and counts of an inline secret migration.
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
	public static function addCounts(array $totals, array $result): array {
		foreach (array_keys($totals) as $bucket) {
			$totals[$bucket] += $result[$bucket];
		}

		return $totals;
	}//end addCounts()

	/**
	 * Why the planner's classification leaves a field alone, or null when it would migrate.
	 *
	 * @param array<string, mixed> $classified The planner's `state` and `provider` for this field.
	 *
	 * @return string|null `already-migrated`, `needs-manual-review` or `nothing-to-do`; null to continue.
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
	 */
	public static function classificationRefusal(array $classified): ?string {
		// `authenticationConfig` (and any other unmappable field) is a multi-value
		// bag no single inject-only provider can hold — a human must split it.
		$state = (string)$classified['state'];
		if (in_array($state, ['already-migrated', 'needs-manual-review'], true) === true) {
			return $state;
		}

		if ($state !== 'would-migrate' || ($classified['provider'] ?? null) === null) {
			// Defensive: the planner already drops `empty`; anything else is a no-op.
			return 'nothing-to-do';
		}

		return null;
	}//end classificationRefusal()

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
	public static function fieldRecord(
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
