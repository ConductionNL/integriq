<?php

/**
 * Tests for the repair step that re-applies mailbox handler groups.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\ApplyMailHandlerAccess;
use OCA\Integriq\Service\Mail\MailHandlerAccess;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * An applied rule set is reported as info, a failed one as a warning.
 *
 * @covers \OCA\Integriq\Repair\ApplyMailHandlerAccess
 */
class ApplyMailHandlerAccessTest extends TestCase {

	/**
	 * The step names what it does.
	 *
	 * @return void
	 */
	public function testTheStepNamesItself(): void {
		$step = new ApplyMailHandlerAccess($this->createMock(MailHandlerAccess::class));

		$this->assertSame("Let each mailbox source's handler group read that mailbox's mail", $step->getName());

	}//end testTheStepNamesItself()

	/**
	 * Applied groups are reported as info.
	 *
	 * @return void
	 */
	public function testAppliedGroupsAreReported(): void {
		$access = $this->createMock(MailHandlerAccess::class);
		$access->expects($this->once())->method('apply')->willReturn(true);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('Integriq: mailbox handler groups applied to mail_message.');
		$output->expects($this->never())->method('warning');

		(new ApplyMailHandlerAccess($access))->run($output);

	}//end testAppliedGroupsAreReported()

	/**
	 * A failed apply is a warning, not an error.
	 *
	 * @return void
	 */
	public function testAFailedApplyIsAWarning(): void {
		$access = $this->createMock(MailHandlerAccess::class);
		$access->expects($this->once())->method('apply')->willReturn(false);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with($this->stringContains('not applied to mail_message'));
		$output->expects($this->never())->method('info');

		(new ApplyMailHandlerAccess($access))->run($output);

	}//end testAFailedApplyIsAWarning()

}//end class
