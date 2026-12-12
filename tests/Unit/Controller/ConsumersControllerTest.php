<?php

/**
 * Unit tests for ConsumersController.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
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

use OCA\Integriq\Controller\ConsumersController;
use OCP\AppFramework\Controller;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The consumers controller is a plain app controller bound to its app.
 */
#[CoversClass(ConsumersController::class)]
final class ConsumersControllerTest extends TestCase {

	/**
	 * It is constructed as an app framework controller with the given app name and request.
	 *
	 * @return void
	 */
	public function testItIsAnAppControllerForTheGivenApp(): void {
		$controller = new ConsumersController('integriq', $this->createMock(IRequest::class));

		$this->assertInstanceOf(Controller::class, $controller);
		$this->assertSame('integriq', (new \ReflectionProperty(Controller::class, 'appName'))->getValue($controller));
	}//end testItIsAnAppControllerForTheGivenApp()
}//end class
