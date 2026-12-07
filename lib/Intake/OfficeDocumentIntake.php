<?php

/**
 * Integriq OfficeDocumentIntake.
 *
 * Takes one document sent from the Word or Excel task pane in: it becomes an
 * `office-document` intake message and is routed by the rules, or held with
 * its file.
 *
 * @category Intake
 * @package  OCA\Integriq\Intake
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Intake;

use OCA\Integriq\Exception\IntakeChannelException;
use OCA\Integriq\Intake\Adapter\OfficeDocumentAdapter;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IUser;

/**
 * Routes a sent Word or Excel document.
 *
 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
 */
class OfficeDocumentIntake {

	/**
	 * Constructor.
	 *
	 * @param OfficeDocumentAdapter         $adapter Turns the document into an intake message.
	 * @param IntakeRoutingServiceInterface $routing Routes it by the rules, or holds it.
	 */
	public function __construct(
		private readonly OfficeDocumentAdapter $adapter,
		private readonly IntakeRoutingServiceInterface $routing,
	) {

	}//end __construct()

	/**
	 * Take one document in and route it.
	 *
	 * @param IUser                $user     The sender.
	 * @param array<string,string> $document `raw` (the bytes), `title`, `host`, `fileName` and `mime`.
	 *
	 * @return ObjectEntity The stored `intake_message`: `routed` with its target, or `held` with the reason.
	 *
	 * @throws IntakeChannelException When the document names no known application or carries no bytes.
	 *
	 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
	 */
	public function send(IUser $user, array $document): ObjectEntity {
		return $this->routing->route(message: $this->adapter->fromDocument(user: $user, document: $document));

	}//end send()
}//end class
