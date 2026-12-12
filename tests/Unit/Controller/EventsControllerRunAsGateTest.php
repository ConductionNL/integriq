<?php

/**
 * Only an administrator sets the user an event-triggered flow runs as.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\EventsController;
use OCA\Integriq\Service\ActionAuthService;
use OCA\Integriq\Service\EventService;
use OCA\Integriq\Service\Security\EgressGuardInterface;
use OCA\Integriq\Service\Subscriptions\SubscriptionSigningPolicy;
use OCA\Integriq\Service\WebhookSignatureService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * An event subscription's `flow` action runs as `action.runAs` (decision 30 Nov
 * 2026, retire-integriq-flow-schema 3.2, option (b)). Naming that user is an
 * administrator's act: on create and on update a non-admin body carrying it is
 * refused with 403 before anything is saved (the `event.subscription-run-as`
 * action, admin-only by default); an admin's is saved; a body
 * without it is not judged.
 *
 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
 */
class EventsControllerRunAsGateTest extends TestCase {

	/**
	 * @var IRequest&MockObject
	 */
	private $request;

	/**
	 * @var OrObjectService&MockObject
	 */
	private $orObjectService;

	/**
	 * @var ActionAuthService&MockObject
	 */
	private $actionAuth;

	/**
	 * The controller under test.
	 *
	 * @var EventsController
	 */
	private EventsController $controller;

	/**
	 * Set up the controller with every action granted.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(originalClassName: IRequest::class);
		$this->orObjectService = $this->createMock(originalClassName: OrObjectService::class);
		$this->actionAuth = $this->createMock(originalClassName: ActionAuthService::class);

		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []) => vsprintf(format: $text, values: $parameters));

		$user = $this->createMock(originalClassName: IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession = $this->createMock(originalClassName: IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$this->controller = new EventsController(
			appName: 'integriq',
			request: $this->request,
			orObjectService: $this->orObjectService,
			eventService: $this->createMock(originalClassName: EventService::class),
			l: $l10n,
			userSession: $userSession,
			actionAuth: $this->actionAuth,
			signingPolicy: new SubscriptionSigningPolicy(signatures: $this->createMock(originalClassName: WebhookSignatureService::class)),
			egressGuard: $this->createMock(originalClassName: EgressGuardInterface::class),
		);
	}//end setUp()

	/**
	 * A flow subscription body naming a user to run as.
	 *
	 * @return array
	 */
	private static function flowBody(): array {
		return [
			'types' => ['com.example.thing.created'],
			'style' => 'push',
			'action' => ['kind' => 'flow', 'flowId' => 'flow-1', 'runAs' => 'flow-operator'],
		];
	}//end flowBody()

	/**
	 * A non-admin cannot name the user on create; nothing is saved.
	 *
	 * @return void
	 */
	public function testANonAdminCannotSetRunAsOnCreate(): void {
		$this->actionAuth->method('can')->willReturnCallback(static fn (IUser $user, string $action): bool => $action !== EventsController::RUN_AS_ACTION);
		$this->request->method('getParams')->willReturn(self::flowBody());
		$this->orObjectService->expects($this->never())->method('saveObject');

		$response = $this->controller->subscribe();

		$this->assertSame(expected: 403, actual: $response->getStatus());
		$this->assertSame(expected: 'Only an administrator sets the user a flow runs as', actual: $response->getData()['error']);
	}//end testANonAdminCannotSetRunAsOnCreate()

	/**
	 * A non-admin cannot name the user on update either; nothing is saved.
	 *
	 * @return void
	 */
	public function testANonAdminCannotSetRunAsOnUpdate(): void {
		$this->actionAuth->method('can')->with($this->anything(), EventsController::RUN_AS_ACTION)->willReturn(false);
		$this->request->method('getParams')->willReturn(['action' => ['kind' => 'flow', 'flowId' => 'flow-1', 'runAs' => 'bob']]);
		$this->orObjectService->expects($this->never())->method('saveObject');

		$this->assertSame(expected: 403, actual: $this->controller->updateSubscription(subscriptionId: 'sub-uuid-1')->getStatus());
	}//end testANonAdminCannotSetRunAsOnUpdate()

	/**
	 * An administrator's body naming the user is saved.
	 *
	 * @return void
	 */
	public function testAnAdminSetsRunAs(): void {
		$this->actionAuth->method('can')->with($this->anything(), EventsController::RUN_AS_ACTION)->willReturn(true);
		$this->request->method('getParams')->willReturn(self::flowBody());
		$this->orObjectService->expects($this->once())->method('saveObject')
			->willReturn(ObjectServiceMockBuilder::objectEntity(test: $this, body: self::flowBody(), uuid: 'sub-uuid-1'));

		$this->assertSame(expected: 200, actual: $this->controller->subscribe()->getStatus());
	}//end testAnAdminSetsRunAs()

	/**
	 * A body without runAs (or with an empty one) is not judged: a non-admin saves it as before.
	 *
	 * @return void
	 */
	public function testABodyWithoutRunAsIsNotJudged(): void {
		$body = ['types' => ['com.example.thing.created'], 'style' => 'pull', 'action' => ['kind' => 'flow', 'flowId' => 'flow-1', 'runAs' => ' ']];
		$this->actionAuth->expects($this->never())->method('can');
		$this->request->method('getParams')->willReturn($body);
		$this->orObjectService->expects($this->once())->method('saveObject')
			->willReturn(ObjectServiceMockBuilder::objectEntity(test: $this, body: $body, uuid: 'sub-uuid-1'));

		$this->assertSame(expected: 200, actual: $this->controller->subscribe()->getStatus());
	}//end testABodyWithoutRunAsIsNotJudged()
}//end class
