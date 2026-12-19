<?php

/**
 * Where synced cases are found and written.
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\IssueTrackerSync;

/**
 * The case side of the sync: find a case by its external key and write its fields. The
 * OpenRegister implementation is {@see OpenRegisterIssueCaseStore}; tests use a fake.
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
interface IssueCaseStore {
	/**
	 * The case with this external key.
	 *
	 * @param string $register  The register.
	 * @param string $schema    The schema.
	 * @param string $reference The external key.
	 *
	 * @return array<string, mixed>|null The case, with its `id`, or null when none exists.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function findByReference(string $register, string $schema, string $reference): ?array;

	/**
	 * Create or update a case.
	 *
	 * @param string               $register The register.
	 * @param string               $schema   The schema.
	 * @param array<string, mixed> $fields   The case fields.
	 * @param string|null          $id       The case id to update, null to create.
	 *
	 * @return string The case id.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function save(string $register, string $schema, array $fields, ?string $id): string;

	/**
	 * File a note on a case.
	 *
	 * @param string      $caseId  The case id.
	 * @param string      $message The note text.
	 * @param string|null $userId  The Nextcloud user the note is filed under, null for the acting account.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function addNote(string $caseId, string $message, ?string $userId): void;
}//end interface
