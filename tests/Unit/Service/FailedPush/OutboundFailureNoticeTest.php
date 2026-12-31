<?php

/**
 * OutboundFailureNotice tells the DSO handlers, and only them, when an outbound message fails.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Dso
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\FailedPush;

use OCA\Integriq\Service\FailedPush\OutboundFailureNotice;
use OCA\Integriq\Service\FailedPush\StatusPushFailure;
use OCA\Integriq\Service\FailedPush\StatusPushFailureAlerts;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Integriq\Service\FailedPush\OutboundFailureNotice
 */
class OutboundFailureNoticeTest extends TestCase {
	/**
	 * Every member of the handlers group is notified of the failed message.
	 *
	 * @return void
	 */
	public function testEveryHandlerIsNotified(): void {
		$alice = $this->createMock(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$bob = $this->createMock(IUser::class);
		$bob->method('getUID')->willReturn('bob');
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$alice, $bob]);
		$groups = $this->createMock(IGroupManager::class);
		$groups->expects($this->once())->method('get')->with('dso-behandelaars')->willReturn($group);
		$alerts = $this->createMock(StatusPushFailureAlerts::class);
		$alerts->expects($this->once())->method('notify')
			->with(new StatusPushFailure('uuid-1', 'status', ['reason' => 'afgerond', 'type' => 'status']), ['alice', 'bob'])
			->willReturn(2);

		$this->assertSame(2, (new OutboundFailureNotice($groups, $alerts))->failed(new StatusPushFailure('uuid-1', 'status', ['reason' => 'afgerond', 'type' => 'status'])));
	}//end testEveryHandlerIsNotified()

	/**
	 * Without a handlers group, or without members, nobody is notified.
	 *
	 * @return void
	 */
	public function testNobodyIsNotifiedWithoutHandlers(): void {
		$alerts = $this->createMock(StatusPushFailureAlerts::class);
		$alerts->expects($this->never())->method('notify');

		$none = $this->createMock(IGroupManager::class);
		$none->method('get')->willReturn(null);
		$this->assertSame(0, (new OutboundFailureNotice($none, $alerts))->failed(new StatusPushFailure('u', 'status')));

		$empty = $this->createMock(IGroup::class);
		$empty->method('getUsers')->willReturn([]);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturn($empty);
		$this->assertSame(0, (new OutboundFailureNotice($groups, $alerts))->failed(new StatusPushFailure('u', 'besluit')));
	}//end testNobodyIsNotifiedWithoutHandlers()
}//end class
