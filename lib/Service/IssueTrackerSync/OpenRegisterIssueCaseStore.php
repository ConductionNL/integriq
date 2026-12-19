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
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class OpenRegisterIssueCaseStore implements IssueCaseStore {
	/**
	 * Constructor.
	 *
	 * @param ObjectService       $objectService OpenRegister's object service.
	 * @param NoteWriterInterface $notes         OpenRegister's note writer.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly NoteWriterInterface $notes,
	) {
	}//end __construct()

	/**
	 * The case with this external key.
	 *
	 * @param string $register  The register.
	 * @param string $schema    The schema.
	 * @param string $reference The external key.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function findByReference(string $register, string $schema, string $reference): ?array {
		$found = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => $register,
					'schema' => $schema,
					IssueCaseMapper::REFERENCE_PROPERTY => $reference,
				],
				'limit' => 1,
			],
			_rbac: false,
			_multitenancy: false
		);

		$rows = $found;
		if (is_array($found) === true && isset($found['results']) === true) {
			$rows = $found['results'];
		}

		foreach ((array) $rows as $row) {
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
	 * @param string               $register The register.
	 * @param string               $schema   The schema.
	 * @param array<string, mixed> $fields   The case fields.
	 * @param string|null          $id       The case id to update, null to create.
	 *
	 * @return string The case id.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function save(string $register, string $schema, array $fields, ?string $id): string {
		$saved = $this->objectService->saveObject(
			object: $fields,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $register, schema: $schema),
				uuid: $id
			),
			_rbac: false,
			_multitenancy: false
		);

		return (string) $saved->getUuid();
	}//end save()

	/**
	 * File a note on a case, under the mapped user or else the acting account.
	 *
	 * @param string      $caseId  The case id.
	 * @param string      $message The note text.
	 * @param string|null $userId  The Nextcloud user, null for the acting account.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function addNote(string $caseId, string $message, ?string $userId): void {
		$draft = new NoteDraft(objectUuid: $caseId, message: $message);
		if ($userId === null) {
			$this->notes->createNote(draft: $draft);
			return;
		}

		$this->notes->postNote(draft: $draft, author: new NoteAuthor(type: 'users', id: $userId));
	}//end addNote()

	/**
	 * A found row as an array with its `id`.
	 *
	 * @param mixed $row The row.
	 *
	 * @return array<string, mixed>
	 */
	private static function asArray(mixed $row): array {
		if ($row instanceof ObjectEntity) {
			$data       = (array) $row->getObject();
			$data['id'] = (string) $row->getUuid();
			return $data;
		}

		if (is_array($row) === true) {
			return $row;
		}

		return [];
	}//end asArray()
}//end class
