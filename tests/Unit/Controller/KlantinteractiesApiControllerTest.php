<?php

/**
 * KlantinteractiesApiController unit tests.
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
 * @link https://www.conduction.nl
 *
 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\KlantinteractiesApiController;
use OCA\Integriq\Event\KlantcontactenQueryEvent;
use OCA\Integriq\Service\Klantinteracties\KlantcontactenEndpointHandler;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The two read routes answer through the handler, for a signed-in account only.
 */
#[CoversClass(KlantinteractiesApiController::class)]
#[UsesClass(KlantcontactenEndpointHandler::class)]
#[UsesClass(KlantcontactenQueryEvent::class)]
class KlantinteractiesApiControllerTest extends TestCase {

	/**
	 * A controller over one answering app, asked for the given page.
	 *
	 * @param string $page The `page` query parameter.
	 *
	 * @return KlantinteractiesApiController
	 */
	private function controller(string $page='1'): KlantinteractiesApiController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, mixed $default=null): mixed => $key === 'page' ? $page : $default
		);

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://nc.example/apps/integriq/klantinteracties/api/v1/klantcontacten');

		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			static function (Event $event): void {
				if ($event instanceof KlantcontactenQueryEvent) {
					$event->answer(appId: 'pipelinq', results: [['uuid' => 'abc']], count: 1);
				}
			}
		);

		return new KlantinteractiesApiController(
			request: $request,
			urls: $urls,
			contacts: new KlantcontactenEndpointHandler(dispatcher: $dispatcher),
		);

	}//end controller()

	/**
	 * The list answers the envelope with self urls under the served base.
	 *
	 * @return void
	 */
	public function testTheListAnswersTheEnvelope(): void {
		$response = $this->controller()->klantcontacten();

		self::assertSame(200, $response->getStatus());
		self::assertSame(
			'https://nc.example/apps/integriq/klantinteracties/api/v1/klantcontacten/abc',
			$response->getData()['results'][0]['url']
		);

	}//end testTheListAnswersTheEnvelope()

	/**
	 * One klantcontact by uuid, and a 404 for an unknown one.
	 *
	 * @return void
	 */
	public function testOneKlantcontactAndAnUnknownOne(): void {
		self::assertSame(200, $this->controller()->klantcontact(uuid: 'abc')->getStatus());
		self::assertSame(404, $this->controller()->klantcontact(uuid: 'nope')->getStatus());

	}//end testOneKlantcontactAndAnUnknownOne()

	/**
	 * The routes are for a signed-in account: never a public page.
	 *
	 * @return void
	 */
	public function testTheRoutesAreNotPublic(): void {
		foreach (['klantcontacten', 'klantcontact'] as $method) {
			$reflection = new ReflectionMethod(KlantinteractiesApiController::class, $method);
			self::assertSame([], $reflection->getAttributes(PublicPage::class), $method);
			self::assertCount(1, $reflection->getAttributes(NoAdminRequired::class), $method);
		}

	}//end testTheRoutesAreNotPublic()
}//end class
