<?php

/**
 * The status push notifier renders the failed message and its Retry action.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Notification
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-a-persistent-push-failure-creates-a-manual-retry
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Notification;

use InvalidArgumentException;
use OCA\Integriq\Notification\DsoStatusPushNotifier;
use OCA\Integriq\Service\Dso\StatusPushFailureAlerts;
use OCP\IL10N;
use OCP\L10N\IFactory;
use OCP\Notification\IAction;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;

/**
 * DsoStatusPushNotifier::prepare() and its identity.
 */
class DsoStatusPushNotifierTest extends TestCase {

	/**
	 * The notifier under test, with a translator that fills in the placeholders.
	 *
	 * @return DsoStatusPushNotifier
	 */
	private function notifier(): DsoStatusPushNotifier {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters)
		);
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l10n);

		return new DsoStatusPushNotifier(l10nFactory: $factory);

	}//end notifier()

	/**
	 * A notification of the given app and subject, with the actions it carries.
	 *
	 * @param string          $app     The app of the notification.
	 * @param string          $subject The subject of the notification.
	 * @param array<IAction>  $actions The actions it carries.
	 * @param string|null     $parsed  Filled with the parsed subject.
	 * @param array<IAction>  $added   Filled with the parsed actions added.
	 *
	 * @return INotification
	 */
	private function notification(string $app, string $subject, array $actions, ?string &$parsed, array &$added): INotification {
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn($app);
		$notification->method('getSubject')->willReturn($subject);
		$notification->method('getSubjectParameters')->willReturn(['verzoekId' => 'v-42', 'dsoStatus' => 'ontvangen']);
		$notification->method('getActions')->willReturn($actions);
		$notification->method('setParsedSubject')->willReturnCallback(
			function (string $text) use (&$parsed, $notification): INotification {
				$parsed = $text;
				return $notification;
			}
		);
		$notification->method('addParsedAction')->willReturnCallback(
			function (IAction $action) use (&$added, $notification): INotification {
				$added[] = $action;
				return $notification;
			}
		);

		return $notification;

	}//end notification()

	/**
	 * The subject names the DSO status and the verzoek, and the action is labelled Retry.
	 *
	 * @return void
	 */
	public function testAFailedPushNamesTheStatusAndTheVerzoekAndOffersRetry(): void {
		$action = $this->createMock(IAction::class);
		$action->expects($this->once())->method('setParsedLabel')->with('Retry')->willReturnSelf();

		$parsed = null;
		$added = [];
		$notification = $this->notification('integriq', StatusPushFailureAlerts::SUBJECT, [$action], $parsed, $added);

		$result = $this->notifier()->prepare($notification, 'nl');

		$this->assertSame($notification, $result);
		$this->assertSame('The status "ontvangen" of DSO verzoek v-42 could not be sent to DSO-LV.', $parsed);
		$this->assertSame([$action], $added);

	}//end testAFailedPushNamesTheStatusAndTheVerzoekAndOffersRetry()

	/**
	 * A notification of another app or subject is refused, so the next notifier can take it.
	 *
	 * @return void
	 */
	public function testAForeignNotificationIsRefused(): void {
		$parsed = null;
		$added = [];

		foreach ([['other', StatusPushFailureAlerts::SUBJECT], ['integriq', 'another_subject']] as [$app, $subject]) {
			try {
				$this->notifier()->prepare($this->notification($app, $subject, [], $parsed, $added), 'nl');
				$this->fail('A foreign notification must be refused.');
			} catch (InvalidArgumentException $exception) {
				$this->assertSame('Unknown notification', $exception->getMessage());
			}
		}

		$this->assertNull($parsed);

	}//end testAForeignNotificationIsRefused()

	/**
	 * The notifier id is the app id with the push suffix, which is what Nextcloud stores.
	 *
	 * @return void
	 */
	public function testTheIdIsTheAppIdWithTheStatusPushSuffix(): void {
		$this->assertSame('integriq_dso_status_push', $this->notifier()->getID());
		$this->assertSame('DSO status push', $this->notifier()->getName());

	}//end testTheIdIsTheAppIdWithTheStatusPushSuffix()
}//end class
