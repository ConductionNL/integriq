<?php

/**
 * Unit tests for StufProviderController.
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
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\StufProviderController;
use OCA\Integriq\Service\StufZkn\StufProviderReceiver;
use OCA\Integriq\Service\StufZkn\StufZknRequestBody;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Controller\StufProviderController::class)]
class StufProviderControllerTest extends TestCase {

	/**
	 * Each route hands the receiver its source and service, and returns its answer as XML.
	 *
	 * @return void
	 */
	public function testEachRouteNamesItsServiceAndReturnsTheReceiversAnswer(): void {
		$receiver = $this->createMock(StufProviderReceiver::class);
		$receiver->expects($this->exactly(2))->method('receive')->willReturnCallback(
			static fn(string $rawXml, string $sourceId, string $service): array => [
				'statusCode' => ($service === 'cases' ? 200 : 500),
				'body' => '<' . $service . ' source="' . $sourceId . '" in="' . $rawXml . '"/>',
			]
		);

		$controller = new class('integriq', $this->createMock(IRequest::class), $receiver, new StufZknRequestBody()) extends StufProviderController {
			/**
			 * The body under test.
			 *
			 * @return string The body.
			 */
			protected function readRawBody(): string {
				return 'zakLv01';
			}
		};

		$cases = $controller->cases(sourceId: 'zsh');
		$this->assertSame(200, $cases->getStatus());
		$this->assertSame('<cases source="zsh" in="zakLv01"/>', $cases->render());

		$persons = $controller->persons(sourceId: 'zsh');
		$this->assertSame(500, $persons->getStatus());
		$this->assertSame('<persons source="zsh" in="zakLv01"/>', $persons->render());
	}//end testEachRouteNamesItsServiceAndReturnsTheReceiversAnswer()
	/**
	 * Without an override the body is read through StufZknRequestBody; a CLI
	 * run has no request body, so the receiver is handed ''.
	 *
	 * @return void
	 */
	public function testTheBodyIsReadThroughTheRequestBodySeam(): void {
		$receiver = $this->createMock(StufProviderReceiver::class);
		$receiver->expects($this->once())->method('receive')
			->with('', 'zsh', 'cases')
			->willReturn(['statusCode' => 400, 'body' => '<Fo01/>']);

		$controller = new StufProviderController('integriq', $this->createMock(IRequest::class), $receiver, new StufZknRequestBody());
		$response = $controller->cases(sourceId: 'zsh');

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('<Fo01/>', $response->render());
	}//end testTheBodyIsReadThroughTheRequestBodySeam()
}//end class
