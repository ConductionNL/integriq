<?php

/**
 * The OpenRegister case store of the issue-tracker sync.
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

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteWriterInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\NoteAuthor;
use OCA\OpenRegister\Kernel\Contracts\Value\NoteDraft;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;

/**
 * Finds and writes the cases of the issue-tracker sync through OpenRegister's ObjectService, the
 * same route the form-destination writes into dossiq take.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class OpenRegisterIssueCaseStore implements IssueCaseStore {
	/**
	 * Constructor.
	 *
	 * @param ObjectService       $objectService OpenRegister's object service.
	 * @param NoteWriterInterface $notes         OpenRegister's note writer.
	 * @param InboundWriteGuard   $guard         Marks the saves as inbound, so they are not written back.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly NoteWriterInterface $notes,
		private readonly InboundWriteGuard $guard=new InboundWriteGuard(),
	) {
	}//end __construct()

	/**
	 * The case with this external key.
	 *
	 * @param IssueSyncConfig $config    The configuration (register and schema of a case).
	 * @param string          $reference The external key.
	 *
	 * @return array<string, mixed>|null The case, with its `id` and `_updated` (the epoch of its last change), or null when none exists.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function findByReference(IssueSyncConfig $config, string $reference): ?array {
		$filters = ['register' => $config->register, 'schema' => $config->schema, IssueCaseMapper::REFERENCE_PROPERTY => $reference];
		$found   = $this->objectService->findAll(config: ['filters' => $filters, 'limit' => 1], _rbac: false, _multitenancy: false);
		foreach (self::rowsOf(found: $found) as $row) {
			$case = self::asArray(row: $row);
			if (($case[IssueCaseMapper::REFERENCE_PROPERTY] ?? null) === $reference) {
				return $case;
			}
		}

		return null;
	}//end findByReference()

	/**
	 * Create or update a case.
	 *
	 * OpenRegister's save replaces the whole object, so an update writes the tracker fields over
	 * the case as stored: the case's own fields (its status, its generated identifier, its dates)
	 * are kept instead of dropped, and dossiq does not refuse the save for a renumbered identifier.
	 *
	 * @param IssueSyncConfig                                       $config The configuration (register and schema of a case).
	 * @param array{fields: array<string, mixed>, id: string|null} $case   The case fields, and the id to update (null to create).
	 *
	 * @return string The case id.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function save(IssueSyncConfig $config, array $case): string {
		$options = new ObjectSaveOptions(target: new ObjectFindTarget(register: $config->register, schema: $config->schema), uuid: $case['id']);
		$object  = $this->withStored(caseId: $case['id'], fields: $case['fields']);
		$saved   = $this->guard->during(
			write: fn () => $this->objectService->saveObject(object: $object, options: $options, _rbac: false, _multitenancy: false)
		);

		return (string) $saved->getUuid();
	}//end save()

	/**
	 * The fields written over the stored case; the fields alone for a new case or one not found.
	 *
	 * @param string|null          $caseId The case to update, or null to create.
	 * @param array<string, mixed> $fields The tracker fields.
	 *
	 * @return array<string, mixed> The object to save.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private function withStored(?string $caseId, array $fields): array {
		if ($caseId === null) {
			return $fields;
		}

		$stored = $this->objectService->find(id: $caseId, _rbac: false, _multitenancy: false);
		if ($stored === null) {
			return $fields;
		}

		return array_replace($stored->getObject(), $fields);
	}//end withStored()

	/**
	 * File a note on a case, under the mapped user or as the acting account.
	 *
	 * @param string                                       $caseId The case id.
	 * @param array{message: string, userId: string|null} $note   The text and the user it is filed under.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function addNote(string $caseId, array $note): void {
		$draft = new NoteDraft(objectUuid: $caseId, message: $note['message']);
		if ($note['userId'] === null) {
			$this->guard->during(write: fn () => $this->notes->createNote(draft: $draft));
			return;
		}

		$author = new NoteAuthor(type: 'users', id: $note['userId']);
		$this->guard->during(write: fn () => $this->notes->postNote(draft: $draft, author: $author));
	}//end addNote()

	/**
	 * The external reference of a case, read without RBAC: the write-back job runs for a case the
	 * acting user just saved or annotated.
	 *
	 * @param string $caseId The case id.
	 *
	 * @return string|null The reference.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function referenceOf(string $caseId): ?string {
		$case      = $this->objectService->find(id: $caseId, _rbac: false, _multitenancy: false);
		$reference = ($case?->getObject()[IssueCaseMapper::REFERENCE_PROPERTY] ?? null);
		if (is_string($reference) === false) {
			return null;
		}

		return $reference;
	}//end referenceOf()

	/**
	 * The rows of a findAll answer, paged (`results`) or plain.
	 *
	 * @param mixed $found The answer.
	 *
	 * @return array<mixed>
	 */
	private static function rowsOf(mixed $found): array {
		if (is_array($found) === true && isset($found['results']) === true) {
			return (array) $found['results'];
		}

		return (array) $found;
	}//end rowsOf()

	/**
	 * A found row as an array with its `id` and `_updated`.
	 *
	 * @param mixed $row The row.
	 *
	 * @return array<string, mixed>
	 */
	private static function asArray(mixed $row): array {
		if ($row instanceof ObjectEntity) {
			$data             = (array) $row->getObject();
			$data['id']       = (string) $row->getUuid();
			$data['_updated'] = (int) $row->getUpdated()?->getTimestamp();
			return $data;
		}

		if (is_array($row) === true) {
			return $row;
		}

		return [];
	}//end asArray()
}//end class
