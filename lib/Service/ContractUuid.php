<?php

/**
 * Integriq ContractUuid.
 *
 * @category Service
 * @package  OCA\Integriq\Service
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

namespace OCA\Integriq\Service;

use Symfony\Component\Uid\Uuid;

/**
 * The uuid a new synchronization contract is claimed under.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
 */
final class ContractUuid {

	/**
	 * The UUIDv5 namespace contract uuids are derived in.
	 *
	 * The same namespace SynchronizationService derives target uuids in; the
	 * `contract|` prefix keeps the two apart.
	 *
	 * @var string
	 */
	private const NAMESPACE = '6f9a1f8e-4a2b-5c3d-9e7f-1b2c3d4e5f60';

	/**
	 * The contract uuid for one synchronization and origin id.
	 *
	 * Same synchronization + same origin id always yields the same uuid, so two
	 * runs that meet one new source object both try to create ONE row. Shared by
	 * the synchronization engine and the flow contract step, so both claim the same row.
	 *
	 * @param string $synchronizationId The synchronization id or reference.
	 * @param string $originId          The origin id.
	 *
	 * @return string The contract uuid.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) Uuid::v5() and Uuid::fromString() are Symfony's uuid factory; there is no instance API.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
	 */
	public static function derive(string $synchronizationId, string $originId): string {
		return (string)Uuid::v5(
			namespace: Uuid::fromString(uuid: self::NAMESPACE),
			name: 'contract|' . $synchronizationId . '|' . $originId
		);
	}//end derive()
}//end class
