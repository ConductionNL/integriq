<?php

/**
 * Unit tests for IdpReadiness: the one answer the settings screen and the
 * login runtime share about a registration.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Auth\Idp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-readiness-is-one-answer-for-the-screen-and-the-runtime-req-idpc-007
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth\Idp;

use OCA\Integriq\Auth\Idp\IdpReadiness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(IdpReadiness::class)]
class IdpReadinessTest extends TestCase {

	/**
	 * The ready status is the only one that may serve logins.
	 *
	 * @return void
	 */
	public function testOnlyTheReadyStatusMayServeLogins(): void {
		$this->assertTrue(condition: (new IdpReadiness(status: IdpReadiness::READY))->isReady());
	}//end testOnlyTheReadyStatusMayServeLogins()

	/**
	 * Every other status refuses logins, reasons or not.
	 *
	 * @param string $status A status that is not ready.
	 *
	 * @return void
	 */
	#[DataProvider('notReadyStatuses')]
	public function testEveryOtherStatusRefusesLogins(string $status): void {
		$this->assertFalse(condition: (new IdpReadiness(status: $status, reasons: ['a reason']))->isReady());
	}//end testEveryOtherStatusRefusesLogins()

	/**
	 * The statuses that are not ready.
	 *
	 * @return array<string,array<int,string>>
	 */
	public static function notReadyStatuses(): array {
		return [
			'flag off'        => [IdpReadiness::FLAG_OFF],
			'incomplete'      => [IdpReadiness::INCOMPLETE],
			'secret missing'  => [IdpReadiness::SECRET_MISSING],
			'keepiq missing'  => [IdpReadiness::KEEPIQ_MISSING],
			'disabled'        => [IdpReadiness::DISABLED],
		];
	}//end notReadyStatuses()

	/**
	 * The array the settings screen shows carries the status and the reasons.
	 *
	 * @return void
	 */
	public function testToArrayCarriesTheStatusAndTheReasons(): void {
		$readiness = new IdpReadiness(status: IdpReadiness::INCOMPLETE, reasons: ['entityId', 'signing certificate']);

		$this->assertSame(
			expected: ['status' => 'incomplete', 'reasons' => ['entityId', 'signing certificate']],
			actual: $readiness->toArray()
		);
	}//end testToArrayCarriesTheStatusAndTheReasons()

	/**
	 * A readiness made without reasons has an empty list.
	 *
	 * @return void
	 */
	public function testReasonsDefaultToNone(): void {
		$this->assertSame(
			expected: ['status' => 'ready', 'reasons' => []],
			actual: (new IdpReadiness(status: IdpReadiness::READY))->toArray()
		);
	}//end testReasonsDefaultToNone()
}//end class
