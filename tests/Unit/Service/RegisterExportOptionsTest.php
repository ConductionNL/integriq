<?php

/**
 * Unit tests for RegisterExportOptions: which endpoints and synchronizations a register export takes along.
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\RegisterExportOptions;
use PHPUnit\Framework\TestCase;

/**
 * Defaults and the register-link test on each side.
 */
class RegisterExportOptionsTest extends TestCase {

	public function testDefaultsIncludeEverythingOnBothSides(): void {
		$options = new RegisterExportOptions();
		$this->assertTrue($options->includeEndpoints);
		$this->assertTrue($options->includeSynchronizations);
		$this->assertTrue($options->searchSource);
		$this->assertTrue($options->searchTarget);

	}//end testDefaultsIncludeEverythingOnBothSides()

	public function testASourceOrTargetOnTheRegisterLinksIt(): void {
		$options = new RegisterExportOptions();
		$this->assertTrue($options->linksRegister(['sourceType' => 'register/schema', 'sourceId' => '12/34'], '12'));
		$this->assertTrue($options->linksRegister(['targetType' => 'register/schema', 'targetId' => '12'], '12'));

	}//end testASourceOrTargetOnTheRegisterLinksIt()

	public function testAnIdOnlySharingAPrefixDoesNotLink(): void {
		$options = new RegisterExportOptions();
		$this->assertFalse($options->linksRegister(['sourceType' => 'register/schema', 'sourceId' => '123/4'], '12'));

	}//end testAnIdOnlySharingAPrefixDoesNotLink()

	public function testAnotherTypeDoesNotLink(): void {
		$options = new RegisterExportOptions();
		$this->assertFalse($options->linksRegister(['sourceType' => 'api', 'sourceId' => '12/34'], '12'));
		$this->assertFalse($options->linksRegister([], '12'));

	}//end testAnotherTypeDoesNotLink()

	public function testASideThatIsNotSearchedIsIgnored(): void {
		$options = new RegisterExportOptions();
		$options->searchTarget = false;
		$data = ['targetType' => 'register/schema', 'targetId' => '12/1'];
		$this->assertFalse($options->linksRegister($data, '12'));
		$options->searchTarget = true;
		$options->searchSource = false;
		$this->assertTrue($options->linksRegister($data, '12'));
		$this->assertFalse($options->linksRegister(['sourceType' => 'register/schema', 'sourceId' => '12'], '12'));

	}//end testASideThatIsNotSearchedIsIgnored()

	public function testTheIncludeFlagsAreKept(): void {
		$options = new RegisterExportOptions(includeEndpoints: false, includeSynchronizations: false);
		$this->assertFalse($options->includeEndpoints);
		$this->assertFalse($options->includeSynchronizations);

	}//end testTheIncludeFlagsAreKept()
}//end class
