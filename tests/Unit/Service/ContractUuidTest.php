<?php

/**
 * Tests for ContractUuid.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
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

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ContractUuid;
use OCA\Integriq\Service\SynchronizationContractService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A contract uuid depends on the synchronization and the origin id only.
 */
#[CoversClass(ContractUuid::class)]
class ContractUuidTest extends TestCase {

	/**
	 * The uuid is the one contracts were already claimed under, so existing rows still match.
	 *
	 * @return void
	 */
	public function testTheUuidIsUnchanged(): void {
		$this->assertSame(
			expected: '296b7b84-0b40-541f-86bf-17fe15fdc362',
			actual: ContractUuid::derive(synchronizationId: 'demo-sync', originId: 'o-3')
		);

	}//end testTheUuidIsUnchanged()

	/**
	 * The engine's own derivation gives the same uuid.
	 *
	 * @return void
	 */
	public function testTheEngineDerivesTheSameUuid(): void {
		$this->assertSame(
			expected: ContractUuid::derive(synchronizationId: 'sync-1', originId: 'origin-9'),
			actual: SynchronizationContractService::deriveContractUuid(synchronizationId: 'sync-1', originId: 'origin-9')
		);

	}//end testTheEngineDerivesTheSameUuid()

	/**
	 * Another origin or another synchronization gives another uuid.
	 *
	 * @return void
	 */
	public function testAnotherOriginOrSynchronizationGivesAnotherUuid(): void {
		$base = ContractUuid::derive(synchronizationId: 'sync-1', originId: 'origin-9');

		$this->assertNotSame(expected: $base, actual: ContractUuid::derive(synchronizationId: 'sync-1', originId: 'origin-8'));
		$this->assertNotSame(expected: $base, actual: ContractUuid::derive(synchronizationId: 'sync-2', originId: 'origin-9'));

	}//end testAnotherOriginOrSynchronizationGivesAnotherUuid()
}//end class
