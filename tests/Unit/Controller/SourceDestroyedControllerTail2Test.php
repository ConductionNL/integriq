<?php

/**
 * SourceDestroyedController: the raw body read for the signature check.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\SourceDestroyedController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The default raw-body reader.
 */
#[CoversClass(SourceDestroyedController::class)]
final class SourceDestroyedControllerTail2Test extends TestCase {

	/**
	 * Outside a web request php://input is empty, and the reader answers an
	 * empty string (the signature check then refuses it), never false.
	 *
	 * @return void
	 */
	public function testTheRawBodyIsAStringOutsideAWebRequest(): void {
		$controller = (new ReflectionClass(SourceDestroyedController::class))->newInstanceWithoutConstructor();

		$this->assertSame('', (new ReflectionMethod($controller, 'getRawContent'))->invoke($controller));
	}//end testTheRawBodyIsAStringOutsideAWebRequest()
}//end class
