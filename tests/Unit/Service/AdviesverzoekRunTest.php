<?php

/**
 * AdviesverzoekRun: the id, partner and case a request run carries.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\AdviesverzoekRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The run keeps a given id and makes one when none is given.
 */
#[CoversClass(AdviesverzoekRun::class)]
class AdviesverzoekRunTest extends TestCase {

	/**
	 * The payload's own id, partner and case are kept.
	 *
	 * @return void
	 */
	public function testTheRunReadsItsPayload(): void {
		$run = new AdviesverzoekRun(
			uri: 'urn:avz:1',
			payload: ['adviesverzoekId' => 'avz-given', 'partnerOin' => '00000001234567890000', 'caseId' => 'case-9']
		);

		$this->assertSame('urn:avz:1', $run->uri);
		$this->assertSame('avz-given', $run->adviesverzoekId);
		$this->assertSame('00000001234567890000', $run->partnerOin());
		$this->assertSame('case-9', $run->caseId());
	}//end testTheRunReadsItsPayload()

	/**
	 * Without an id in the payload the run makes a distinct one for each run.
	 *
	 * @return void
	 */
	public function testARunWithoutAnIdMakesItsOwn(): void {
		$payload = ['partnerOin' => 'p', 'caseId' => 'c'];

		$first = new AdviesverzoekRun(uri: 'u', payload: $payload);
		$second = new AdviesverzoekRun(uri: 'u', payload: $payload);

		$this->assertStringStartsWith('avz-', $first->adviesverzoekId);
		$this->assertNotSame($first->adviesverzoekId, $second->adviesverzoekId);
	}//end testARunWithoutAnIdMakesItsOwn()
}//end class
