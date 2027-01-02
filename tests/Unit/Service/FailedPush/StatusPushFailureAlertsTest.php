<?php

/**
 * Tests for the DSO status push failure alerts.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Dso
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-failed-status-push-retried
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\FailedPush;

use OCA\Integriq\Notification\StatusPushNotifier;
use OCA\Integriq\Service\FailedPush\StatusPushFailure;
use OCA\Integriq\Service\FailedPush\StatusPushFailureAlerts;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\IAction;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The alert tells each recipient once, with a Retry action; the notifier renders it.
 */
class StatusPushFailureAlertsTest extends TestCase {

	/**
	 * Build the alerts around a manager whose notifications are recorded.
	 *
	 * @param array<int,array<string,mixed>> $sent    Receives what was set on each notification.
	 * @param bool                           $failFor Make the notification of this user id throw.
	 *
	 * @return StatusPushFailureAlerts
	 */
	private function alerts(array &$sent, string $failFor = ''): StatusPushFailureAlerts {
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturnCallback(
			function () use (&$sent): INotification {
				$index = count($sent);
				$sent[$index] = ['actions' => []];
				$action = $this->createMock(IAction::class);
				$action->method('setLabel')->willReturnCallback(
					function (string $label) use (&$sent, $index, $action) {
						$sent[$index]['label'] = $label;
						return $action;
					}
				);
				$action->method('setLink')->willReturnCallback(
					function (string $link, string $verb) use (&$sent, $index, $action) {
						$sent[$index]['link'] = $link;
						$sent[$index]['verb'] = $verb;
						return $action;
					}
				);
				$notification = $this->createMock(INotification::class);
				$notification->method('createAction')->willReturn($action);
				$notification->method('setApp')->willReturnSelf();
				$notification->method('setDateTime')->willReturnSelf();
				$notification->method('setObject')->willReturnSelf();
				$notification->method('setUser')->willReturnCallback(
					function (string $user) use (&$sent, $index, $notification) {
						$sent[$index]['user'] = $user;
						return $notification;
					}
				);
				$notification->method('setSubject')->willReturnCallback(
					function (string $subject, array $params) use (&$sent, $index, $notification) {
						$sent[$index]['subject'] = $subject;
						$sent[$index]['params'] = $params;
						return $notification;
					}
				);
				$notification->method('addAction')->willReturnSelf();
				return $notification;
			}
		);
		$manager->method('notify')->willReturnCallback(
			function (INotification $notification) use (&$sent, $failFor): void {
				$last = $sent[count($sent) - 1];
				if ($failFor !== '' && $last['user'] === $failFor) {
					throw new RuntimeException('no');
				}

				$sent[count($sent) - 1]['delivered'] = true;
			}
		);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			function (string $route, array $args): string {
				$id = $args['id'];
				unset($args['id']);

				return 'https://nc.test/' . $route . '/' . $id . (($args === []) ? '' : '?' . http_build_query($args));
			}
		);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1700000000);

		return new StatusPushFailureAlerts($manager, $urls, $time, $this->createMock(LoggerInterface::class));

	}//end alerts()

	/**
	 * Each distinct recipient gets one notification naming the verzoek and status, with a Retry action that posts the status again.
	 *
	 * @return void
	 */
	public function testEachRecipientIsToldOnceWithARetryAction(): void {
		$sent = [];
		$count = $this->alerts($sent)->notify(new StatusPushFailure('vz-1', 'afgerond'), ['anna', 'bob', 'anna']);

		$this->assertSame(2, $count);
		$this->assertSame(['anna', 'bob'], array_column($sent, 'user'));
		$this->assertSame(StatusPushFailureAlerts::SUBJECT, $sent[0]['subject']);
		$this->assertSame(['verzoekId' => 'vz-1', 'dsoStatus' => 'afgerond'], $sent[0]['params']);
		$this->assertSame('retry', $sent[0]['label']);
		$this->assertSame('https://nc.test/integriq.dSO.postOutbound/vz-1', $sent[0]['link']);
		$this->assertSame('POST', $sent[0]['verb']);

	}//end testEachRecipientIsToldOnceWithARetryAction()

	/**
	 * The Retry link carries the failed message's type and fields, so a retry resends it whole.
	 *
	 * @return void
	 */
	public function testTheRetryLinkCarriesTheFailedMessage(): void {
		$sent = [];
		$this->alerts($sent)->notify(new StatusPushFailure('vz-1', 'besluit', ['type' => 'besluit', 'uitkomst' => 'verleend']), ['anna']);

		$this->assertSame('https://nc.test/integriq.dSO.postOutbound/vz-1?type=besluit&uitkomst=verleend', $sent[0]['link']);

	}//end testTheRetryLinkCarriesTheFailedMessage()

	/**
	 * A recipient whose notification fails does not stop the others and is not counted.
	 *
	 * @return void
	 */
	public function testAFailingRecipientDoesNotStopTheRest(): void {
		$sent = [];
		$count = $this->alerts($sent, 'anna')->notify(new StatusPushFailure('vz-1', 'afgerond'), ['anna', 'bob']);

		$this->assertSame(1, $count);
		$this->assertArrayNotHasKey('delivered', $sent[0]);
		$this->assertTrue($sent[1]['delivered']);

	}//end testAFailingRecipientDoesNotStopTheRest()

	/**
	 * Nobody to tell means nothing is sent.
	 *
	 * @return void
	 */
	public function testNoRecipientsSendsNothing(): void {
		$sent = [];

		$this->assertSame(0, $this->alerts($sent)->notify(new StatusPushFailure('vz-1', 'afgerond'), []));
		$this->assertSame([], $sent);

	}//end testNoRecipientsSendsNothing()

	/**
	 * The notifier writes the subject and labels the Retry action; any other notification is refused.
	 *
	 * @return void
	 */
	public function testNotifierRendersSubjectAndRetryLabel(): void {
		$l = $this->createMock(\OCP\IL10N::class);
		$l->method('t')->willReturnCallback(fn (string $text, array $params = []): string => vsprintf($text, $params));
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l);

		$action = $this->createMock(IAction::class);
		$action->method('setParsedLabel')->with('Retry')->willReturnSelf();
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('integriq');
		$notification->method('getSubject')->willReturn(StatusPushFailureAlerts::SUBJECT);
		$notification->method('getSubjectParameters')->willReturn(['verzoekId' => 'vz-9', 'dsoStatus' => 'afgerond']);
		$notification->method('getActions')->willReturn([$action]);
		$notification->expects($this->once())->method('setParsedSubject')->with('The status "afgerond" of DSO verzoek vz-9 could not be sent to DSO-LV.');
		$notification->expects($this->once())->method('addParsedAction')->with($action);

		(new StatusPushNotifier($factory))->prepare($notification, 'en');

		$other = $this->createMock(INotification::class);
		$other->method('getApp')->willReturn('integriq');
		$other->method('getSubject')->willReturn('something_else');
		$this->expectException(\InvalidArgumentException::class);
		(new StatusPushNotifier($factory))->prepare($other, 'en');

	}//end testNotifierRendersSubjectAndRetryLabel()
}//end class
