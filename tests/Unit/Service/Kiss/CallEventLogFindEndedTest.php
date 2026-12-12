<?php

/**
 * Unit tests for CallEventLog::findEnded().
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Kiss
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Kiss;

use OCA\Integriq\Event\CallEvent;
use OCA\Integriq\Exception\CallEventNotFoundException;
use OCA\Integriq\Service\Kiss\CallEventLog;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Only the single ended event of the asked call, from the asked source, is found.
 */
#[CoversClass(CallEventLog::class)]
class CallEventLogFindEndedTest extends TestCase {

	/**
	 * A log over the given findAll rows.
	 *
	 * @param array $rows The rows.
	 *
	 * @return CallEventLog
	 */
	private function log(array $rows): CallEventLog {
		$objects = $this->getMockBuilder(ORObjectService::class)->disableOriginalConstructor()->getMock();
		$objects->method('findAll')->willReturn(['results' => $rows]);

		return new CallEventLog($objects);
	}//end log()

	/**
	 * An empty call id is refused without a read.
	 *
	 * @return void
	 */
	public function testAnEmptyCallIdIsRefused(): void {
		$this->expectException(CallEventNotFoundException::class);
		$this->expectExceptionMessage('No ended call with this callId.');
		(new CallEventLog($this->getMockBuilder(ORObjectService::class)->disableOriginalConstructor()->getMock()))->findEnded('');
	}//end testAnEmptyCallIdIsRefused()

	/**
	 * Rows of another call, kind or source are dropped; the one that matches is returned.
	 *
	 * @return void
	 */
	public function testOnlyTheMatchingRowIsFound(): void {
		$match = ['callId' => 'c1', 'kind' => CallEvent::KIND_ENDED, 'sourceId' => 's1'];
		$rows  = [
			'not a row',
			['callId' => 'c2', 'kind' => CallEvent::KIND_ENDED, 'sourceId' => 's1'],
			['callId' => 'c1', 'kind' => 'started', 'sourceId' => 's1'],
			['callId' => 'c1', 'kind' => CallEvent::KIND_ENDED, 'sourceId' => 's2'],
			$match,
		];

		$this->assertSame($match, $this->log($rows)->findEnded('c1', 's1'));
	}//end testOnlyTheMatchingRowIsFound()
}//end class
