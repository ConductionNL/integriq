<?php

/**
 * Unit tests for ExchangeRecordCounts.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Exchange
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Exchange;

use OCA\Integriq\Service\Exchange\ExchangeRecordCounts;
use PHPUnit\Framework\TestCase;

/**
 * The result of an exchange job reports what was processed, accepted and rejected.
 *
 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
 */
final class ExchangeRecordCountsTest extends TestCase {

	/**
	 * Rejected is processed minus accepted, and the run fields start empty.
	 *
	 * @return void
	 */
	public function testResultCountsRejectedAsTheDifference(): void {
		$result = (new ExchangeRecordCounts(processed: 10, accepted: 7))->result();

		$this->assertSame(expected: 10, actual: $result['recordsProcessed']);
		$this->assertSame(expected: 7, actual: $result['recordsAccepted']);
		$this->assertSame(expected: 3, actual: $result['recordsRejected']);
		$this->assertSame(expected: '', actual: $result['runId']);
		$this->assertNull(actual: $result['artefactRef']);
	}//end testResultCountsRejectedAsTheDifference()

	/**
	 * Nothing rejected when everything was accepted.
	 *
	 * @return void
	 */
	public function testNothingRejectedWhenAllAccepted(): void {
		$result = (new ExchangeRecordCounts(processed: 4, accepted: 4))->result();

		$this->assertSame(expected: 0, actual: $result['recordsRejected']);
	}//end testNothingRejectedWhenAllAccepted()
}//end class
