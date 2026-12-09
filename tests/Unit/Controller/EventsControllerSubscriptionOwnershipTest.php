<?php

/**
 * Unit tests: who may change a subscription, and a moved broker needs its credential again (integriq#2139).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/design.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\EventsController;
use OCA\Integriq\Service\ActionAuthService;
use OCA\Integriq\Service\EventService;
use OCA\Integriq\Service\Security\EgressGuard;
use OCA\Integriq\Service\Subscriptions\SubscriptionSigningPolicy;
use OCA\Integriq\Service\WebhookSignatureService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Integriq#2139: updateSubscription() checked the action and nothing else. It
 * now refuses a subscription somebody else owns to a caller without event.subscription-run-as, and a
 * new broker address without its credential.
 */
class EventsControllerSubscriptionOwnershipTest extends TestCase {

	/**
	 * @var IRequest&MockObject
	 */
	private $request;

	/**
	 * @var OrObjectService&MockObject
	 */
	private $orObjectService;

	/**
	 * A controller for the caller alice, who may act on other users' subscriptions or not.
	 *
	 * @param bool $admin Whether alice holds event.subscription-run-as.
	 *
	 * @return EventsController
	 */
	private function controller(bool $admin = false): EventsController {
		$this->request = $this->createMock(IRequest::class);
		$this->orObjectService = $this->createMock(OrObjectService::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []) => vsprintf($text, $parameters));

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$actionAuth = $this->createMock(ActionAuthService::class);
		$actionAuth->method('can')->willReturn($admin);

		return new EventsController(
			'integriq',
			$this->request,
			$this->orObjectService,
			$this->createMock(EventService::class),
			$l10n,
			$userSession,
			$actionAuth,
			new SubscriptionSigningPolicy(signatures: $this->createMock(WebhookSignatureService::class)),
			new EgressGuard()
		);
	}//end controller()

	/**
	 * Store a subscription owned by the given user.
	 *
	 * @param string|null         $owner  The owner.
	 * @param array<string,mixed> $object The stored object.
	 *
	 * @return void
	 */
	private function stored(?string $owner, array $object = ['style' => 'pull']): void {
		$entity = ObjectServiceMockBuilder::objectEntity($this, $object, 'sub-1');
		$entity->setOwner($owner);
		$this->orObjectService->method('find')->willReturn($entity);
		$this->orObjectService->method('saveObject')->willReturn($entity);
	}//end stored()

	/**
	 * Somebody else's subscription is refused to a non-administrator, and nothing is saved.
	 *
	 * @return void
	 */
	public function testAnotherUsersSubscriptionIsRefused(): void {
		$controller = $this->controller();
		$this->stored(owner: 'bob');
		$this->request->method('getParams')->willReturn(['style' => 'pull']);
		$this->orObjectService->expects($this->never())->method('saveObject');

		$this->assertSame(403, $controller->updateSubscription('sub-1')->getStatus());
	}//end testAnotherUsersSubscriptionIsRefused()

	/**
	 * The owner changes their own subscription; an administrator changes anyone's.
	 *
	 * @return void
	 */
	public function testTheOwnerAndAnAdministratorMayChangeIt(): void {
		$controller = $this->controller();
		$this->stored(owner: 'alice');
		$this->request->method('getParams')->willReturn(['style' => 'pull']);
		$this->assertSame(200, $controller->updateSubscription('sub-1')->getStatus());

		$controller = $this->controller(admin: true);
		$this->stored(owner: 'bob');
		$this->request->method('getParams')->willReturn(['style' => 'pull']);
		$this->assertSame(200, $controller->updateSubscription('sub-1')->getStatus());
	}//end testTheOwnerAndAnAdministratorMayChangeIt()

	/**
	 * A new broker address without the password is refused; with it, or with an
	 * unchanged address, the update goes through.
	 *
	 * @return void
	 */
	public function testAMovedBrokerNeedsItsCredentialAgain(): void {
		$stored = ['style' => 'push', 'protocolSettings' => ['broker' => ['host' => 'mq.example.org', 'username' => 'u', 'password' => 'p']]];

		$controller = $this->controller();
		$this->stored(owner: 'alice', object: $stored);
		$this->request->method('getParams')->willReturn(['protocolSettings' => ['broker' => ['host' => 'evil.example.net', 'username' => 'u']]]);
		$this->orObjectService->expects($this->never())->method('saveObject');
		$this->assertSame(400, $controller->updateSubscription('sub-1')->getStatus());

		$controller = $this->controller();
		$this->stored(owner: 'alice', object: $stored);
		$this->request->method('getParams')->willReturn(['protocolSettings' => ['broker' => ['host' => 'mq2.example.org', 'username' => 'u', 'password' => 'new']]]);
		$this->assertSame(200, $controller->updateSubscription('sub-1')->getStatus());

		$controller = $this->controller();
		$this->stored(owner: 'alice', object: $stored);
		$this->request->method('getParams')->willReturn(['protocolSettings' => ['broker' => ['host' => 'mq.example.org', 'username' => 'u2']]]);
		$this->assertSame(200, $controller->updateSubscription('sub-1')->getStatus());
	}//end testAMovedBrokerNeedsItsCredentialAgain()
	/**
	 * A lookup that finds nothing (null, not a throw) is a 404 and saves nothing.
	 *
	 * @return void
	 */
	public function testAnUpdateOfASubscriptionThatIsNotFoundIsNotFound(): void {
		$controller = $this->controller();
		$this->orObjectService->method('find')->willReturn(null);
		$this->request->method('getParams')->willReturn(['style' => 'pull']);
		$this->orObjectService->expects($this->never())->method('saveObject');

		$response = $controller->updateSubscription('sub-1');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'Subscription not found'], $response->getData());
	}//end testAnUpdateOfASubscriptionThatIsNotFoundIsNotFound()
}//end class
