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
 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-a-persistent-push-failure-creates-a-manual-retry
 */

declare(strict_types=1);

namespace OCA\Integriq\Notification;

use InvalidArgumentException;
use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\Dso\StatusPushFailureAlerts;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;

/**
 * Renders the "status could not be pushed" notification and its Retry action.
 *
 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-a-persistent-push-failure-creates-a-manual-retry
 */
class DsoStatusPushNotifier implements INotifier {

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
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-a-persistent-push-failure-creates-a-manual-retry
	 */
	public function getID(): string {
		return AppIdentity::APP_ID . '_dso_status_push';
	}//end getID()

	/**
	 * The notifier name.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-a-persistent-push-failure-creates-a-manual-retry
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
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-a-persistent-push-failure-creates-a-manual-retry
	 */
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== AppIdentity::APP_ID || $notification->getSubject() !== StatusPushFailureAlerts::SUBJECT) {
			throw new InvalidArgumentException('Unknown notification');
		}

		$l = $this->l10nFactory->get(AppIdentity::APP_ID, $languageCode);
		$params = $notification->getSubjectParameters();
		$notification->setParsedSubject(
			$l->t(
				'The status "%1$s" of DSO verzoek %2$s could not be sent to DSO-LV.',
				[(string)($params['dsoStatus'] ?? ''), (string)($params['verzoekId'] ?? '')]
			)
		);

		foreach ($notification->getActions() as $action) {
			$notification->addParsedAction($action->setParsedLabel($l->t('Retry')));
		}

		return $notification;
	}//end prepare()
}//end class
