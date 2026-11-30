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
 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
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
use OCP\IGroupManager;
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
 * refused with 403 before anything is saved; an admin's is saved; a body
 * without it is not judged.
 *
 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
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
	 * @var IGroupManager&MockObject
	 */
	private $groupManager;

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

		$this->request = $this->createMock(IRequest::class);
		$this->orObjectService = $this->createMock(OrObjectService::class);
		$this->groupManager = $this->createMock(IGroupManager::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []) => vsprintf($text, $parameters));

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$this->controller = new EventsController(
			'integriq',
			$this->request,
			$this->orObjectService,
			$this->createMock(EventService::class),
			$l10n,
			$userSession,
			$this->createMock(ActionAuthService::class),
			new SubscriptionSigningPolicy(signatures: $this->createMock(WebhookSignatureService::class)),
			$this->createMock(EgressGuardInterface::class),
			$this->groupManager,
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
		$this->groupManager->method('isAdmin')->with('alice')->willReturn(false);
		$this->request->method('getParams')->willReturn(self::flowBody());
		$this->orObjectService->expects($this->never())->method('saveObject');

		$response = $this->controller->subscribe();

		$this->assertSame(403, $response->getStatus());
		$this->assertSame('Only an administrator sets the user a flow runs as', $response->getData()['error']);
	}//end testANonAdminCannotSetRunAsOnCreate()

	/**
	 * A non-admin cannot name the user on update either; nothing is saved.
	 *
	 * @return void
	 */
	public function testANonAdminCannotSetRunAsOnUpdate(): void {
		$this->groupManager->method('isAdmin')->willReturn(false);
		$this->request->method('getParams')->willReturn(['action' => ['kind' => 'flow', 'flowId' => 'flow-1', 'runAs' => 'bob']]);
		$this->orObjectService->expects($this->never())->method('saveObject');

		$this->assertSame(403, $this->controller->updateSubscription('sub-uuid-1')->getStatus());
	}//end testANonAdminCannotSetRunAsOnUpdate()

	/**
	 * An administrator's body naming the user is saved.
	 *
	 * @return void
	 */
	public function testAnAdminSetsRunAs(): void {
		$this->groupManager->method('isAdmin')->with('alice')->willReturn(true);
		$this->request->method('getParams')->willReturn(self::flowBody());
		$this->orObjectService->expects($this->once())->method('saveObject')
			->willReturn(ObjectServiceMockBuilder::objectEntity($this, self::flowBody(), 'sub-uuid-1'));

		$this->assertSame(200, $this->controller->subscribe()->getStatus());
	}//end testAnAdminSetsRunAs()

	/**
	 * A body without runAs (or with an empty one) is not judged: a non-admin saves it as before.
	 *
	 * @return void
	 */
	public function testABodyWithoutRunAsIsNotJudged(): void {
		$body = ['types' => ['com.example.thing.created'], 'style' => 'pull', 'action' => ['kind' => 'flow', 'flowId' => 'flow-1', 'runAs' => ' ']];
		$this->groupManager->expects($this->never())->method('isAdmin');
		$this->request->method('getParams')->willReturn($body);
		$this->orObjectService->expects($this->once())->method('saveObject')
			->willReturn(ObjectServiceMockBuilder::objectEntity($this, $body, 'sub-uuid-1'));

		$this->assertSame(200, $this->controller->subscribe()->getStatus());
	}//end testABodyWithoutRunAsIsNotJudged()
}//end class
