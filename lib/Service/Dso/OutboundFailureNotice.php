<?php

/**
 * Integriq Outbound Failure Notice
 *
 * Tells the DSO handlers when an outbound status or besluit message could not be delivered.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Dso
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/dso-omgevingsloket/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Dso;

use OCA\Integriq\Service\Intake\IntakeGroupsInterface;
use OCP\IGroupManager;

/**
 * Sends the Retry notification to every member of the DSO handlers group.
 *
 * @spec openspec/specs/dso-omgevingsloket/spec.md
 */
class OutboundFailureNotice {
	/**
	 * Constructor for OutboundFailureNotice.
	 *
	 * @param IGroupManager           $groupManager The Nextcloud group manager.
	 * @param StatusPushFailureAlerts $alerts       Sends the notification with its Retry action.
	 *
	 * @spec exclude Dependency wiring; no behaviour.
	 */
	public function __construct(
		private readonly IGroupManager $groupManager,
		private readonly StatusPushFailureAlerts $alerts,
	) {

	}//end __construct()

	/**
	 * Notify the handlers that a message to DSO-LV failed.
	 *
	 * @param string $requestUuid The `dso_verzoek` uuid, which the Retry action posts to.
	 * @param string $type        The message kind that failed (`status` or `besluit`).
	 * @param array<string, mixed> $fields The fields of the failed message, carried in the Retry link so the retry resends it whole.
	 *
	 * @return int How many handlers were notified.
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md
	 */
	public function failed(string $requestUuid, string $type, array $fields = []): int {
		$group = $this->groupManager->get(IntakeGroupsInterface::DSO_HANDLERS);
		if ($group === null) {
			return 0;
		}

		$recipients = array_map(
			static fn ($user): string => $user->getUID(),
			$group->getUsers()
		);

		if ($recipients === []) {
			return 0;
		}

		return $this->alerts->notify(
			requestId: $requestUuid,
			dsoStatus: $type,
			recipients: $recipients,
			retryParams: array_merge($fields, ['type' => $type])
		);

	}//end failed()
}//end class
