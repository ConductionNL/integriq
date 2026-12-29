<?php

/**
 * Integriq NoteIdsMigration: moves the comment ids of existing synced notes onto their contracts.
 *
 * @category Service
 * @package  OCA\Integriq\Command\ContractIds
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://github.com/ConductionNL/integriq
 *
 * @spec openspec/changes/notes-by-contract/specs/integrations/spec.md#scenario-existing-notes-are-moved
 */

declare(strict_types=1);

namespace OCA\Integriq\Command\ContractIds;

use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\ListQuery;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteReaderInterface;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteWriterInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectNotesQuery;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Pages through every dossiq case and pipelinq lead and ticket, and through each one's notes.
 * A note copied from Jira or GitHub that still holds its comment id gets the `jira-comments` or
 * `github-comments` contract the flows now write: the comment id as originId, the note id as
 * targetId, the author's account id or login as originKey. The note then loses its comment id and
 * its source link (which carried the author id) through OpenRegister's `unlinkNote`; its text,
 * author and visibility stay. A dry run only counts.
 *
 * @spec openspec/changes/notes-by-contract/specs/integrations/spec.md#scenario-existing-notes-are-moved
 */
class NoteIdsMigration {

	/**
	 * The contract synchronization per source system, and the source metadata key of the author.
	 */
	public const SYSTEMS = [
		'jira'   => ['synchronization' => 'jira-comments', 'authorKey' => 'originalAuthorId'],
		'github' => ['synchronization' => 'github-comments', 'authorKey' => 'githubLogin'],
	];

	/**
	 * The objects whose notes the Jira and GitHub flows copy comments onto.
	 */
	public const OBJECTS = [['dossiq', 'case'], ['pipelinq', 'lead'], ['pipelinq', 'ticket']];

	/**
	 * Objects and notes read per page.
	 */
	private const PAGE = 200;

	/**
	 * Whether this run saves (false: a dry run).
	 *
	 * @var boolean
	 */
	private bool $apply = false;

	/**
	 * The counts of this run.
	 *
	 * @var array<string, int>
	 */
	private array $counts = [];

	/**
	 * Constructor.
	 *
	 * @param OrObjectService                         $objects     Reads the cases, leads and tickets.
	 * @param NoteReaderInterface                     $noteReader  Reads an object's notes.
	 * @param NoteWriterInterface                     $noteWriter  Removes a note's source link.
	 * @param SynchronizationContractServiceInterface $contracts   Reads and claims contracts.
	 * @param LoggerInterface                         $logger      Records a note that could not be moved.
	 */
	public function __construct(
		private readonly OrObjectService $objects,
		private readonly NoteReaderInterface $noteReader,
		private readonly NoteWriterInterface $noteWriter,
		private readonly SynchronizationContractServiceInterface $contracts,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Move the comment ids of every synced note, or count what a move would do.
	 *
	 * @param boolean $apply False for a dry run.
	 *
	 * @return array<string, int> `objects`, `notes`, `syncedNotes`, `contractsCreated`, `contractsFound`, `contractsFilled`, `notesCleared`, `otherIds`
	 *     (notes with a source id from no Jira or GitHub link, left as they are), `failed`.
	 *
	 * @spec openspec/changes/notes-by-contract/specs/integrations/spec.md#scenario-existing-notes-are-moved
	 */
	public function run(bool $apply): array {
		$this->apply = $apply;
		$this->counts = [
			'objects' => 0, 'notes' => 0, 'syncedNotes' => 0, 'contractsCreated' => 0,
			'contractsFound' => 0, 'contractsFilled' => 0, 'notesCleared' => 0, 'otherIds' => 0, 'failed' => 0,
		];
		foreach (self::OBJECTS as [$register, $schema]) {
			$offset = 0;
			do {
				$page = $this->page(register: $register, schema: $schema, offset: $offset);
				foreach ($page as $object) {
					$this->counts['objects']++;
					$this->notesOf(objectUuid: (string)$object->getUuid());
				}

				$offset += self::PAGE;
			} while (count($page) === self::PAGE);
		}

		return $this->counts;
	}//end run()

	/**
	 * The contract a synced note gets, or null when the note holds no comment id from Jira or GitHub.
	 *
	 * @param array<string, mixed> $note The note as OpenRegister lists it.
	 *
	 * @return array<string, mixed>|null The contract, under the uuid the flow's contract step derives.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) The flow's contract step derives the uuid through the same static.
	 *
	 * @spec openspec/changes/notes-by-contract/specs/integrations/spec.md#scenario-existing-notes-are-moved
	 */
	public function contractOf(array $note): ?array {
		$commentId = $this->text(value: ($note['externalId'] ?? null));
		$source = ($note['sourceLink'] ?? null);
		if ($commentId === '' || is_array($source) === false) {
			return null;
		}

		$system = self::SYSTEMS[strtolower($this->text(value: ($source['system'] ?? null)))] ?? null;
		$noteId = $this->text(value: ($note['id'] ?? null));
		if ($system === null || $noteId === '') {
			return null;
		}

		$metadata = $source['metadata'] ?? [];
		if (is_array($metadata) === false) {
			$metadata = [];
		}

		$contract = [
			'uuid' => SynchronizationContractService::deriveContractUuid(synchronizationId: $system['synchronization'], originId: $commentId),
			'synchronizationId' => $system['synchronization'],
			'originId' => $commentId,
			'targetId' => $noteId,
			'originKey' => $this->text(value: ($metadata[$system['authorKey']] ?? null)),
			'originUrl' => $this->text(value: ($source['url'] ?? null)),
		];

		return array_filter($contract, static fn (string $value): bool => $value !== '');
	}//end contractOf()

	/**
	 * Every note of one object, page by page.
	 *
	 * @param string $objectUuid The object.
	 *
	 * @return void
	 */
	private function notesOf(string $objectUuid): void {
		$offset = 0;
		do {
			$notes = $this->noteReader->listNotes(
				query: new ObjectNotesQuery(objectUuid: $objectUuid, page: new ListQuery(limit: self::PAGE, offset: $offset))
			);
			foreach ($notes as $note) {
				$this->counts['notes']++;
				$this->one(note: $note);
			}

			$offset += self::PAGE;
		} while (count($notes) === self::PAGE);
	}//end notesOf()

	/**
	 * One note; a failure is counted and logged, and the note keeps its ids.
	 *
	 * @param array<string, mixed> $note The note.
	 *
	 * @return void
	 */
	private function one(array $note): void {
		$contract = $this->contractOf(note: $note);
		if ($contract === null) {
			$this->counts['otherIds'] += (int)($this->text(value: ($note['externalId'] ?? null)) !== '');
			return;
		}

		$this->counts['syncedNotes']++;
		try {
			$this->link(contract: $contract);
			if ($this->apply === true) {
				$this->noteWriter->unlinkNote(noteId: (int)$contract['targetId']);
			}

			$this->counts['notesCleared']++;
		} catch (Throwable $exception) {
			$this->counts['failed']++;
			$this->logger->error(
				'[NoteIdsMigration] A note kept its comment id: ' . $exception->getMessage(),
				['note' => $contract['targetId'], 'exception' => $exception]
			);
		}
	}//end one()

	/**
	 * Name the note on a comment's contract that names no note yet.
	 *
	 * A comment read before its note could be found by note id has a contract without a target.
	 * That contract is completed rather than a second one claimed.
	 *
	 * @param array<string, mixed> $existing The comment's contract, without a target.
	 * @param array<string, mixed> $contract The contract the note gets.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the contract has no id to update it by.
	 */
	private function fill(array $existing, array $contract): void {
		$id = $this->text(value: ($existing['uuid'] ?? ($existing['id'] ?? null)));
		if ($id === '') {
			throw new RuntimeException('Comment ' . $contract['originId'] . ' has a contract without an id.');
		}

		if ($this->apply === true) {
			$this->contracts->updateFromArray(id: $id, object: array_merge($existing, $contract, ['uuid' => $id]));
		}

		$this->counts['contractsFilled']++;
	}//end fill()

	/**
	 * Make sure the comment's contract names this note.
	 *
	 * @param array<string, mixed> $contract The contract the note gets.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the comment's contract names another note.
	 */
	private function link(array $contract): void {
		$existing = $this->contracts->findBySyncAndOrigin(
			synchronizationId: (string)$contract['synchronizationId'],
			originId: (string)$contract['originId']
		);
		if ($existing !== null && $this->text(value: ($existing['targetId'] ?? null)) === '') {
			$this->fill(existing: $existing, contract: $contract);
			return;
		}

		if ($existing !== null) {
			if ($this->text(value: ($existing['targetId'] ?? null)) !== $contract['targetId']) {
				throw new RuntimeException('Comment ' . $contract['originId'] . ' already has a contract for another note.');
			}

			$this->counts['contractsFound']++;
			return;
		}

		if ($this->apply === true && $this->contracts->claim(contract: $contract) === null) {
			throw new RuntimeException('Comment ' . $contract['originId'] . ' got a contract for another note during this run.');
		}

		$this->counts['contractsCreated']++;
	}//end link()

	/**
	 * One page of objects of one schema, oldest first.
	 *
	 * @param string  $register The register.
	 * @param string  $schema   The schema.
	 * @param integer $offset   The first row.
	 *
	 * @return list<ObjectEntity> The objects.
	 */
	private function page(string $register, string $schema, int $offset): array {
		$result = $this->objects->findAll(
			config: ['filters' => ['register' => $register, 'schema' => $schema], 'limit' => self::PAGE, 'offset' => $offset, 'sort' => ['created' => 'ASC']],
			_rbac: false,
			_multitenancy: false
		);

		return array_values(array_filter(($result['results'] ?? $result), static fn ($item): bool => $item instanceof ObjectEntity));
	}//end page()

	/**
	 * A scalar as trimmed text, '' otherwise.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string The text.
	 */
	private function text(mixed $value): string {
		if (is_scalar($value) === false) {
			return '';
		}

		return trim((string)$value);
	}//end text()
}//end class
