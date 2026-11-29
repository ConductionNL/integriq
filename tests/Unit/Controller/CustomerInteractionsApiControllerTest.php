<?php

/**
 * CustomerInteractionsApiController unit tests.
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

use OCA\Integriq\Controller\CustomerInteractionsApiController;
use OCA\Integriq\Event\CustomerContactsQueryEvent;
use OCA\Integriq\Controller\CustomerContactsListing;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The two read routes answer through the handler, for a signed-in account only.
 */
#[CoversClass(CustomerInteractionsApiController::class)]
#[UsesClass(CustomerContactsListing::class)]
#[UsesClass(CustomerContactsQueryEvent::class)]
class CustomerInteractionsApiControllerTest extends TestCase {

	/**
	 * A controller over one answering app, asked for the given page.
	 *
	 * @param string  $page     The `page` query parameter.
	 * @param boolean $signedIn Whether an account is signed in.
	 *
	 * @return CustomerInteractionsApiController
	 */
	private function controller(string $page='1', bool $signedIn=true): CustomerInteractionsApiController {
		$request = $this->createMock(originalClassName: IRequest::class);
		// phpcs:ignore CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- a mock's method() takes no named argument.
		$request->method('getParam')->willReturnCallback(
			callback: static function (string $key, mixed $default=null) use ($page): mixed {
				if ($key === 'page') {
					return $page;
				}

				return $default;
			}
		);

		$urls = $this->createMock(originalClassName: IURLGenerator::class);
		// phpcs:ignore CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- a mock's method() takes no named argument.
		$urls->method('linkToRouteAbsolute')->willReturn(value: 'https://nc.example/apps/integriq/klantinteracties/api/v1/klantcontacten');

		$user = $this->createMock(originalClassName: IUser::class);
		// phpcs:ignore CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- a mock's method() takes no named argument.
		$user->method('getUID')->willReturn(value: 'anna');
		$session = $this->createMock(originalClassName: IUserSession::class);
		$signedInUser = null;
		if ($signedIn === true) {
			$signedInUser = $user;
		}

		// phpcs:ignore CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- a mock's method() takes no named argument.
		$session->method('getUser')->willReturn(value: $signedInUser);

		$dispatcher = $this->createMock(originalClassName: IEventDispatcher::class);
		// phpcs:ignore CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- a mock's method() takes no named argument.
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			callback: static function (Event $event): void {
				if ($event instanceof CustomerContactsQueryEvent && $event->getUserId() === 'anna') {
					$event->answer(appId: 'pipelinq', results: [['uuid' => 'abc']], count: 1);
				}
			}
		);

		return new CustomerInteractionsApiController(
			request: $request,
			urls: $urls,
			session: $session,
			contacts: new CustomerContactsListing(dispatcher: $dispatcher),
		);

	}//end controller()

	/**
	 * The list answers the envelope with self urls under the served base.
	 *
	 * @return void
	 */
	public function testTheListAnswersTheEnvelope(): void {
		$response = $this->controller()->customerContacts();

		self::assertSame(expected: 200, actual: $response->getStatus());
		self::assertSame(
			expected: 'https://nc.example/apps/integriq/klantinteracties/api/v1/klantcontacten/abc',
			actual: $response->getData()['results'][0]['url']
		);

	}//end testTheListAnswersTheEnvelope()

	/**
	 * One klantcontact by uuid, and a 404 for an unknown one.
	 *
	 * @return void
	 */
	public function testOneKlantcontactAndAnUnknownOne(): void {
		self::assertSame(expected: 200, actual: $this->controller()->customerContact(uuid: 'abc')->getStatus());
		self::assertSame(expected: 404, actual: $this->controller()->customerContact(uuid: 'nope')->getStatus());

	}//end testOneKlantcontactAndAnUnknownOne()

	/**
	 * Without a signed-in account no app answers.
	 *
	 * @return void
	 */
	public function testWithoutAnAccountNoAppAnswers(): void {
		self::assertSame(expected: 0, actual: $this->controller(signedIn: false)->customerContacts()->getData()['count']);

	}//end testWithoutAnAccountNoAppAnswers()

	/**
	 * The routes are for a signed-in account: never a public page.
	 *
	 * @return void
	 */
	public function testTheRoutesAreNotPublic(): void {
		foreach (['customerContacts', 'customerContact'] as $method) {
			$reflection = new ReflectionMethod(objectOrMethod: CustomerInteractionsApiController::class, method: $method);
			self::assertSame(expected: [], actual: $reflection->getAttributes(name: PublicPage::class), message: $method);
			self::assertCount(expectedCount: 1, haystack: $reflection->getAttributes(name: NoAdminRequired::class), message: $method);
		}

	}//end testTheRoutesAreNotPublic()
}//end class
