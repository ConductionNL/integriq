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
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
interface IssueCaseStore {
	/**
	 * The case with this external key.
	 *
	 * @param IssueSyncConfig $config    The configuration (register and schema of a case).
	 * @param string          $reference The external key.
	 *
	 * @return array<string, mixed>|null The case, with its `id` and `_updated` (the epoch of its last change; 0 when unknown), or null when none exists.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function findByReference(IssueSyncConfig $config, string $reference): ?array;

	/**
	 * Create or update a case.
	 *
	 * @param IssueSyncConfig                                          $config The configuration (register and schema of a case).
	 * @param array{fields: array<string, mixed>, id: string|null}    $case   The case fields, and the id to update (null to create).
	 *
	 * @return string The case id.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function save(IssueSyncConfig $config, array $case): string;

	/**
	 * File a note on a case.
	 *
	 * @param string                                     $caseId The case id.
	 * @param array{message: string, userId: string|null} $note   The text, and the Nextcloud user it is filed under (null for the acting account).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function addNote(string $caseId, array $note): void;

	/**
	 * The external reference of a case, or null when the case is gone or carries none.
	 *
	 * @param string $caseId The case id.
	 *
	 * @return string|null The reference.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function referenceOf(string $caseId): ?string;
}//end interface
