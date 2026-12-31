<?php

/**
 * Integriq Outbound Failure Notice
 *
 * Tells the DSO handlers when an outbound status or besluit message could not be delivered.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Dso
 *
 * @author    Conduction Development Team <dev@conduction.nl>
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

namespace OCA\Integriq\Service\FailedPush;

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
	 * @param StatusPushFailure $failure The failed message; its retry parameters carry the type and fields.
	 *
	 * @return int How many handlers were notified.
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-failed-status-push-retried
	 */
	public function failed(StatusPushFailure $failure): int {
		$recipients = $this->handlers();
		if ($recipients === []) {
			return 0;
		}

		return $this->alerts->notify(failure: $failure, recipients: $recipients);

	}//end failed()

	/**
	 * The user ids of the DSO handlers group; empty without the group or members.
	 *
	 * @return array<string> The user ids.
	 */
	private function handlers(): array {
		$group = $this->groupManager->get(IntakeGroupsInterface::DSO_HANDLERS);
		if ($group === null) {
			return [];
		}

		return array_map(static fn ($user): string => $user->getUID(), $group->getUsers());
	}//end handlers()
}//end class
