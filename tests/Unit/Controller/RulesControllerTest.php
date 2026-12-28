<?php

/**
 * Unit tests for RulesController.
 *
 * @category Test
 * @package  OCA\Integriq\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\RulesController;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[CoversClass(\OCA\Integriq\Controller\RulesController::class)]
final class RulesControllerTest extends TestCase {

	/**
	 * The controller is bound to the app name and request it is given.
	 *
	 * @return void
	 */
	public function testTheControllerKeepsItsAppNameAndRequest(): void {
		$request = $this->createMock(IRequest::class);
		$controller = new RulesController('integriq', $request);

		$this->assertSame('integriq', (new ReflectionProperty($controller, 'appName'))->getValue($controller));
		$this->assertSame($request, (new ReflectionProperty($controller, 'request'))->getValue($controller));

	}//end testTheControllerKeepsItsAppNameAndRequest()
}//end class
