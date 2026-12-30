<?php

/**
 * OCC command: integriq:contracts:adopt-case-jira-ids.
 *
 * Moves the Jira ids that dossiq cases carried before the Jira package stopped writing them
 * (`originSystem`, `originIdentifier`, the `externeSleutel` and `issueUrl` properties) onto the
 * cases' `jira-issues` contracts, then removes them from the cases. Dry run unless --apply.
 *
 * Usage:
 *   occ integriq:contracts:adopt-case-jira-ids          # dry run: counts only
 *   occ integriq:contracts:adopt-case-jira-ids --apply  # move the ids
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Command
 * @package  OCA\Integriq\Command
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://github.com/ConductionNL/integriq
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Command;

use OCA\Integriq\Command\ContractIds\CaseJiraIdsMigration;

/**
 * Runs CaseJiraIdsMigration and prints its counts.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
 */
class AdoptCaseJiraIds extends AdoptIdsCommand {

	/**
	 * Constructor.
	 *
	 * @param CaseJiraIdsMigration $migration The migration.
	 */
	public function __construct(CaseJiraIdsMigration $migration) {
		parent::__construct(migration: $migration);
	}//end __construct()

	/**
	 * Name, description and the --apply option.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	protected function configure(): void {
		$this->withApply(
			name: 'integriq:contracts:adopt-case-jira-ids',
			description: 'Move the Jira ids of existing dossiq cases onto their jira-issues contracts and remove them from the cases. '
			. 'Dry run unless --apply is given.'
		);
	}//end configure()
}//end class
