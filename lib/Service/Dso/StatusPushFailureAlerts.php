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
 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-a-persistent-push-failure-creates-a-manual-retry
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Dso;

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
 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-a-persistent-push-failure-creates-a-manual-retry
 */
class StatusPushFailureAlerts {

	/**
	 * Subject of the notification, read by DsoStatusPushNotifier.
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
	 * @param string       $requestId  The DSO verzoek identifier.
	 * @param string       $dsoStatus  The DSO status that could not be pushed.
	 * @param array<string> $recipients The user ids to tell.
	 * @param array<string, mixed> $retryParams Extra query parameters of the Retry link (type and fields), so a retry resends the same message.
	 *
	 * @return int How many notifications went out.
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-a-persistent-push-failure-creates-a-manual-retry
	 */
	public function notify(string $requestId, string $dsoStatus, array $recipients, array $retryParams = []): int {
		$sent = 0;
		foreach (array_unique($recipients) as $userId) {
			try {
				$notification = $this->notificationFor(
					userId: (string)$userId,
					requestId: $requestId,
					dsoStatus: $dsoStatus,
					retryParams: $retryParams
				);
				$this->notificationManager->notify($notification);
				$sent++;
			} catch (Throwable $exception) {
				$this->logger->warning(
					'[StatusPushFailureAlerts] could not notify a recipient',
					['verzoekId' => $requestId, 'exception' => $exception->getMessage()]
				);
			}
		}

		return $sent;

	}//end notify()

	/**
	 * The notification for one recipient, with a Retry action that posts the status again.
	 *
	 * @param string $userId    The recipient.
	 * @param string $requestId The DSO verzoek identifier.
	 * @param string $dsoStatus The DSO status that could not be pushed.
	 * @param array<string, mixed> $retryParams Extra query parameters of the Retry link.
	 *
	 * @return \OCP\Notification\INotification
	 */
	private function notificationFor(string $userId, string $requestId, string $dsoStatus, array $retryParams): \OCP\Notification\INotification {
		$notification = $this->notificationManager->createNotification();
		$retry = $notification->createAction()
			->setLabel('retry')
			->setLink(
				$this->urlGenerator->linkToRouteAbsolute('integriq.dSO.postOutbound', array_merge($retryParams, ['id' => $requestId])),
				'POST'
			);

		$notification->setApp(AppIdentity::APP_ID)
			->setUser($userId)
			->setDateTime((new DateTime())->setTimestamp($this->timeFactory->getTime()))
			->setObject('dso_status_push', $requestId)
			->setSubject(self::SUBJECT, ['verzoekId' => $requestId, 'dsoStatus' => $dsoStatus])
			->addAction($retry);

		return $notification;

	}//end notificationFor()
}//end class
