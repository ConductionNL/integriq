<?php

/**
 * DSO status push failure alerts
 *
 * @category Service
 * @package  OCA\Integriq\Service\Dso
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

namespace OCA\Integriq\Service\FailedPush;

use DateTime;
use OCA\Integriq\Kernel\AppIdentity;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IURLGenerator;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Tells the people handling a verzoek that its status could not be pushed to DSO-LV, with a Retry action.
 *
 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-failed-status-push-retried
 */
class StatusPushFailureAlerts {

	/**
	 * Subject of the notification, read by StatusPushNotifier.
	 *
	 * @var string
	 */
	public const SUBJECT = 'dso_status_push_failed';

	/**
	 * Constructor.
	 *
	 * @param INotificationManager $notificationManager Sends the notification.
	 * @param IURLGenerator        $urlGenerator        Builds the Retry link.
	 * @param ITimeFactory         $timeFactory         The clock.
	 * @param LoggerInterface      $logger              Diagnostics.
	 */
	public function __construct(
		private readonly INotificationManager $notificationManager,
		private readonly IURLGenerator $urlGenerator,
		private readonly ITimeFactory $timeFactory,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Notify each recipient; a recipient that cannot be notified is logged, not thrown.
	 *
	 * @param StatusPushFailure $failure    The failed message.
	 * @param array<string>     $recipients The user ids to tell.
	 *
	 * @return int How many notifications went out.
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-failed-status-push-retried
	 */
	public function notify(StatusPushFailure $failure, array $recipients): int {
		$sent = 0;
		foreach (array_unique($recipients) as $userId) {
			$sent += (int)$this->notifyOne(userId: (string)$userId, failure: $failure);
		}

		return $sent;

	}//end notify()

	/**
	 * Send the notification to one recipient, logging a failure instead of throwing.
	 *
	 * @param string            $userId  The recipient.
	 * @param StatusPushFailure $failure The failed message.
	 *
	 * @return bool Whether the notification went out.
	 */
	private function notifyOne(string $userId, StatusPushFailure $failure): bool {
		try {
			$this->notificationManager->notify($this->notificationFor(userId: $userId, failure: $failure));
		} catch (Throwable $exception) {
			$this->logger->warning(
				'[StatusPushFailureAlerts] could not notify a recipient',
				['verzoekId' => $failure->requestId, 'exception' => $exception->getMessage()]
			);
			return false;
		}

		return true;
	}//end notifyOne()

	/**
	 * The notification for one recipient, with a Retry action that posts the message again.
	 *
	 * @param string            $userId  The recipient.
	 * @param StatusPushFailure $failure The failed message.
	 *
	 * @return \OCP\Notification\INotification
	 */
	private function notificationFor(string $userId, StatusPushFailure $failure): \OCP\Notification\INotification {
		$notification = $this->notificationManager->createNotification();
		$notification->setApp(AppIdentity::APP_ID)
			->setUser($userId)
			->setDateTime((new DateTime())->setTimestamp($this->timeFactory->getTime()))
			->setObject('dso_status_push', $failure->requestId)
			->setSubject(self::SUBJECT, ['verzoekId' => $failure->requestId, 'dsoStatus' => $failure->dsoStatus])
			->addAction($this->retryAction(notification: $notification, failure: $failure));

		return $notification;

	}//end notificationFor()

	/**
	 * The Retry action: a POST to the outbound route that carries the failed message.
	 *
	 * @param \OCP\Notification\INotification $notification The notification the action belongs to.
	 * @param StatusPushFailure                 $failure      The failed message.
	 *
	 * @return \OCP\Notification\IAction
	 */
	private function retryAction(\OCP\Notification\INotification $notification, StatusPushFailure $failure): \OCP\Notification\IAction {
		$link = $this->urlGenerator->linkToRouteAbsolute(
			'integriq.dSO.postOutbound',
			array_merge($failure->retryParams, ['id' => $failure->requestId])
		);

		return $notification->createAction()->setLabel('retry')->setLink($link, 'POST');
	}//end retryAction()
}//end class
