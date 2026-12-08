<?php

/**
 * Integriq: write the mailbox handler groups' read rules onto mail_message after the register import.
 *
 * The import writes `mail_message`'s block from 99-mail-schemas-lockdown.json
 * (read: nobody), which knows nothing of the handler group each mailbox source
 * names. This step runs after InitializeRegister and writes them back (Ruben's
 * decision on integriq#2105). Never throws: it runs under <install> too.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-s-handler-group-reads-that-mailbox-s-mail-req-mail-011
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\Integriq\Service\Mail\MailHandlerAccess;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Re-applies the mailbox handler groups after every register import.
 *
 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-s-handler-group-reads-that-mailbox-s-mail-req-mail-011
 */
class ApplyMailHandlerAccess implements IRepairStep {

	/**
	 * Constructor.
	 *
	 * @param MailHandlerAccess $access Writes the rules.
	 */
	public function __construct(
		private readonly MailHandlerAccess $access,
	) {
	}//end __construct()

	/**
	 * Get the name of this repair step.
	 *
	 * @return string
	 */
	public function getName(): string {
		return 'Let each mailbox source\'s handler group read that mailbox\'s mail';
	}//end getName()

	/**
	 * Apply the handler groups.
	 *
	 * @param IOutput $output The output interface.
	 *
	 * @return void
	 */
	public function run(IOutput $output): void {
		if (class_exists('\\OCA\\OpenRegister\\Db\\SchemaMapper') === false) {
			$output->info('Integriq: OpenRegister not available; mailbox handler groups not applied.');
			return;
		}

		if ($this->access->apply() === false) {
			$output->warning('Integriq: mailbox handler groups not applied to mail_message; tried again on the next run or mailbox save.');
			return;
		}

		$output->info('Integriq: mailbox handler groups applied to mail_message.');
	}//end run()
}//end class
