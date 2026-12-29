<?php

/**
 * One migration that moves external references off existing core objects onto their contracts.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Command
 * @package  OCA\Integriq\Command\ContractIds
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://github.com/ConductionNL/integriq
 *
 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Command\ContractIds;

/**
 * What `integriq:contracts:adopt-external-refs` asks of each migration: run it (or count), and
 * read from its own counts how many objects it changes and how many had no contract.
 *
 * @category Command
 * @package  OCA\Integriq\Command\ContractIds
 * @author   Conduction Development Team <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/integriq
 *
 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
 */
interface ExternalReferenceMigration {

	/**
	 * The schema and source this migration cleans, for the report.
	 *
	 * @return string E.g. `dossiq case (Jira)`.
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	public function label(): string;

	/**
	 * Move the references, or only count them.
	 *
	 * @param bool $apply Whether to write.
	 *
	 * @return array<string, int> The migration's own counts, `failed` among them.
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	public function run(bool $apply): array;

	/**
	 * How many objects the run changes (or would change), from its counts.
	 *
	 * @param array<string, int> $counts The counts run() returned.
	 *
	 * @return int
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	public function changed(array $counts): int;

	/**
	 * How many of the objects with a reference had no contract, from its counts.
	 *
	 * @param array<string, int> $counts The counts run() returned.
	 *
	 * @return int
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	public function withoutContract(array $counts): int;
}//end interface
