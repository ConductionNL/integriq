<?php

/**
 * Unit tests for ApprovalService::suspendForSubscription() — the
 * api-product-gateway subscription-approval creation seam (design.md
 * Decision 4).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ApprovalService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Notification\IManager as INotificationManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for the subscription-approval creation method.
 *
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
 */
class ApprovalServiceSubscriptionTest extends TestCase {

	/**
	 * @var ORObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $objectService;

	/**
	 * @var IGroupManager|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $groupManager;

	/**
	 * @var INotificationManager|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $notificationManager;

	/**
	 * @var ApprovalService
	 */
	private ApprovalService $service;

	/**
	 * Set up fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objectService = ObjectServiceMockBuilder::make($this);
		$userSession = $this->createMock(IUserSession::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->notificationManager = $this->createMock(INotificationManager::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturn('https://example.org/apps/integriq/');

		$this->service = new ApprovalService(
			$this->objectService,
			$userSession,
			$this->groupManager,
			$this->notificationManager,
			$urlGenerator,
			$this->createMock(LoggerInterface::class),
		);

	}//end setUp()

	/**
	 * REQ-APG-004 — suspendForSubscription() creates a `pending`
	 * approval_request carrying the subscriptionId, no FlowToken snapshot
	 * (an empty array, mirroring suspendForSynchronization()), and notifies
	 * the configured approverGroup.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/api-product-gateway/spec.md#scenario-a-gold-tier-requiring-approval-creates-a-pending-subscription
	 */
	public function testSuspendForSubscriptionPersistsPendingWithSubscriptionIdAndNotifiesApprovers(): void {
		// One member of the tier's approver group, who must be told.
		$approver = $this->createMock(\OCP\IUser::class);
		$approver->method('getUID')->willReturn('approver-1');
		$group = $this->createMock(\OCP\IGroup::class);
		$group->method('getUsers')->willReturn([$approver]);
		$this->groupManager->method('get')->with('gateway-approvers')->willReturn($group);

		$told = [];
		$notification = $this->createMock(\OCP\Notification\INotification::class);
		foreach (['setApp', 'setDateTime', 'setLink', 'addAction'] as $fluent) {
			$notification->method($fluent)->willReturnSelf();
		}

		$notification->method('setUser')->willReturnCallback(
			function (string $user) use (&$told, $notification) {
				$told['user'] = $user;
				return $notification;
			}
		);
		$notification->method('setObject')->willReturnCallback(
			function (string $type, string $id) use (&$told, $notification) {
				$told['object'] = [$type, $id];
				return $notification;
			}
		);
		$notification->method('setSubject')->willReturnCallback(
			function (string $subject, array $parameters) use (&$told, $notification) {
				$told['subject'] = [$subject, $parameters];
				return $notification;
			}
		);
		$this->notificationManager->method('createNotification')->willReturn($notification);
		$this->notificationManager->expects($this->once())->method('notify')->with($notification);

		$captured = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$captured) {
				$captured = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'approval-created');
			}
		);

		$result = $this->service->suspendForSubscription(
			subscriptionId: 'sub-1',
			approverGroup: 'gateway-approvers',
			onReject: 'error',
			ttlSeconds: 3600
		);

		$this->assertSame('approval-created', $result->getUuid());
		$this->assertSame('pending', $captured['status']);
		$this->assertSame('sub-1', $captured['subscriptionId']);
		$this->assertSame('gateway-approvers', $captured['approverGroup']);
		$this->assertSame('before', $captured['timing']);
		$this->assertSame([], $captured['snapshot']);
		$this->assertSame('error', $captured['onReject']);
		$this->assertNotEmpty($captured['expiresAt']);
		$this->assertArrayNotHasKey('endpointId', $captured);
		$this->assertArrayNotHasKey('synchronizationId', $captured);
		$this->assertSame(['user' => 'approver-1', 'object' => ['approval_request', 'approval-created'], 'subject' => ['approval_pending', ['approverGroup' => 'gateway-approvers']]], $told);
	}//end testSuspendForSubscriptionPersistsPendingWithSubscriptionIdAndNotifiesApprovers()

}//end class
