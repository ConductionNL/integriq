<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\ReadAcrossPublicationRegimeRows;
use OCA\Integriq\Service\Publication\PublicationRegimeReadAcross;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * The repair step runs the read-across and reports it (REQ-WOOM-007).
 */
#[CoversClass(\OCA\Integriq\Repair\ReadAcrossPublicationRegimeRows::class)]
class ReadAcrossPublicationRegimeRowsTest extends TestCase {

	/**
	 * A run reports what was read across.
	 *
	 * @return void
	 */
	public function testARunReportsItsCounts(): void {
		$readAcross = $this->createMock(originalClassName: PublicationRegimeReadAcross::class);
		$readAcross->expects($this->once())->method('run')->willReturn(['read' => 3, 'written' => 2, 'present' => 1, 'failed' => 0]);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($readAcross);

		$output = $this->createMock(originalClassName: IOutput::class);
		$output->expects($this->once())->method('info')->with($this->stringContains(string: '3 read, 2 written, 1 already present, 0 refused'));
		$output->expects($this->never())->method('warning');

		$step = new ReadAcrossPublicationRegimeRows(container: $container);
		$step->run(output: $output);

		$this->assertStringContainsString(needle: 'Read the retired', haystack: $step->getName());
	}//end testARunReportsItsCounts()

	/**
	 * Without OpenRegister the step warns and does nothing.
	 *
	 * @return void
	 */
	public function testAnUnavailableReadAcrossWarns(): void {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('OpenRegister missing'));

		$output = $this->createMock(originalClassName: IOutput::class);
		$output->expects($this->once())->method('warning')->with($this->stringContains(string: 'OpenRegister missing'));
		$output->expects($this->never())->method('info');

		(new ReadAcrossPublicationRegimeRows(container: $container))->run(output: $output);
	}//end testAnUnavailableReadAcrossWarns()
}//end class
