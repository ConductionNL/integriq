<?php

/**
 * Notifier for DSO status push failures
 *
 * @category Notification
 * @package  OCA\Integriq\Notification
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

namespace OCA\Integriq\Notification;

use InvalidArgumentException;
use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\FailedPush\StatusPushFailureAlerts;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;

/**
 * Renders the "status could not be pushed" notification and its Retry action.
 *
 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-failed-status-push-retried
 */
class StatusPushNotifier implements INotifier {

	/**
	 * Constructor.
	 *
	 * @param IFactory $l10nFactory Localisation.
	 */
	public function __construct(
		private readonly IFactory $l10nFactory,
	) {
	}//end __construct()

	/**
	 * The notifier id.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-failed-status-push-retried
	 */
	public function getID(): string {
		return AppIdentity::APP_ID . '_dso_status_push';
	}//end getID()

	/**
	 * The notifier name.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-failed-status-push-retried
	 */
	public function getName(): string {
		return $this->l10nFactory->get(AppIdentity::APP_ID)->t('DSO status push');
	}//end getName()

	/**
	 * Prepare a status push failure for display.
	 *
	 * @param INotification $notification The notification.
	 * @param string        $languageCode The language code.
	 *
	 * @return INotification The prepared notification.
	 *
	 * @throws InvalidArgumentException When the notification is not a status push failure.
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-failed-status-push-retried
	 */
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== AppIdentity::APP_ID || $notification->getSubject() !== StatusPushFailureAlerts::SUBJECT) {
			throw new InvalidArgumentException('Unknown notification');
		}

		$l = $this->l10nFactory->get(AppIdentity::APP_ID, $languageCode);
		$notification->setParsedSubject($this->subjectOf(notification: $notification, l: $l));

		foreach ($notification->getActions() as $action) {
			$notification->addParsedAction($action->setParsedLabel($l->t('Retry')));
		}

		return $notification;
	}//end prepare()

	/**
	 * The parsed subject: which status of which verzoek could not be sent.
	 *
	 * @param INotification $notification The notification, with its subject parameters.
	 * @param \OCP\IL10N    $l            The translator in the reader's language.
	 *
	 * @return string The subject.
	 */
	private function subjectOf(INotification $notification, \OCP\IL10N $l): string {
		$params = $notification->getSubjectParameters();

		return $l->t(
			'The status "%1$s" of DSO verzoek %2$s could not be sent to DSO-LV.',
			[(string)($params['dsoStatus'] ?? ''), (string)($params['verzoekId'] ?? '')]
		);
	}//end subjectOf()
}//end class
