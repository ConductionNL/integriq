<?php

/**
 * Integriq NoteJiraIdsMigration: gives the synced notes of existing Jira cases their jira-comments contracts.
 *
 * @category Service
 * @package  OCA\Integriq\Service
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
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-synced-notes-hand-their-jira-comment-ids-to-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteReaderInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Pages through every dossiq case. A case that is the target of a `jira-issues` contract has its
 * notes read; each note that came from a Jira comment gets a `jira-comments` contract with the
 * comment id as `originId` and the note as target. A contract that already holds the comment id
 * but no target (a comment that was a note before the contracts existed) gets the note as its
 * target. A note written in dossiq is left alone. A dry run only counts.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-synced-notes-hand-their-jira-comment-ids-to-contracts
 */
class NoteJiraIdsMigration {

	/**
	 * Cases read per page.
	 */
	private const PAGE = 200;

	/**
	 * The ids each synchronization's contracts may carry (slug and uuid), by slug.
	 *
	 * @var array<string, list<string>>
	 */
	private array $syncIds = [];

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
	 * @param OrObjectService                         $objects   Reads the cases and the synchronizations.
	 * @param SynchronizationContractServiceInterface $contracts Reads, creates and updates contracts.
	 * @param NoteReaderInterface                     $notes     Reads a case's notes.
	 * @param NoteJiraIdLinks                         $links     Reads a note's comment id and builds its contract.
	 * @param LoggerInterface                         $logger    Records a note that could not be linked.
	 */
	public function __construct(
		private readonly OrObjectService $objects,
		private readonly SynchronizationContractServiceInterface $contracts,
		private readonly NoteReaderInterface $notes,
		private readonly NoteJiraIdLinks $links,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Link the synced notes of every Jira case, or count what linking would do.
	 *
	 * @param boolean $apply False for a dry run.
	 *
	 * @return array<string, int> `cases`, `scanned`, `jiraNotes`, `contractsCreated`, `targetsFilled`, `failed`.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-synced-notes-hand-their-jira-comment-ids-to-contracts
	 */
	public function run(bool $apply): array {
		$this->apply  = $apply;
		$this->counts = ['cases' => 0, 'scanned' => 0, 'jiraNotes' => 0, 'contractsCreated' => 0, 'targetsFilled' => 0, 'failed' => 0];
		$offset       = 0;
		do {
			$page = $this->page(offset: $offset);
			foreach ($page as $case) {
				$this->oneCase(caseUuid: (string) $case->getUuid());
			}

			$offset += self::PAGE;
			$full    = (count($page) === self::PAGE);
		} while ($full === true);

		return $this->counts;
	}//end run()

	/**
	 * One case: its notes, when a `jira-issues` contract targets it.
	 *
	 * @param string $caseUuid The case uuid.
	 *
	 * @return void
	 */
	private function oneCase(string $caseUuid): void {
		if ($this->contractsOf(synchronization: CaseJiraIdsMigration::SYNCHRONIZATION, filters: ['targetId' => $caseUuid]) === []) {
			return;
		}

		$this->counts['cases']++;
		foreach ($this->notes->getNotesForObject(objectUuid: $caseUuid) as $note) {
			$this->counts['scanned']++;
			$this->attempt(note: (array) $note);
		}
	}//end oneCase()

	/**
	 * Link one note; a failure is counted and logged.
	 *
	 * @param array<string, mixed> $note The note.
	 *
	 * @return void
	 */
	private function attempt(array $note): void {
		$commentId = $this->links->commentIdOf(note: $note);
		if ($commentId === null) {
			return;
		}

		$this->counts['jiraNotes']++;
		try {
			$this->link(note: $note, commentId: $commentId);
		} catch (Throwable $exception) {
			$this->counts['failed']++;
			$this->logger->error(
				'[NoteJiraIdsMigration] A synced note got no jira-comments contract: ' . $exception->getMessage(),
				['note' => ($note['id'] ?? null), 'exception' => $exception]
			);
		}
	}//end attempt()

	/**
	 * Create the note's contract, or give an existing contract without a target the note.
	 *
	 * @param array<string, mixed> $note      The note.
	 * @param string               $commentId Its Jira comment id.
	 *
	 * @return void
	 */
	private function link(array $note, string $commentId): void {
		$existing = $this->contractsOf(synchronization: NoteJiraIdLinks::SYNCHRONIZATION, filters: ['originId' => $commentId]);
		if ($existing === []) {
			foreach ($this->links->missing(notes: [$note], linked: []) as $contract) {
				if ($this->apply === true) {
					$this->contracts->createFromArray(object: $contract);
				}

				$this->counts['contractsCreated']++;
			}

			return;
		}

		foreach ($existing as $contract) {
			if (trim((string) ($contract['targetId'] ?? '')) !== '') {
				continue;
			}

			if ($this->apply === true) {
				$this->contracts->updateFromArray(id: (string) $contract['uuid'], object: ['targetId' => (string) ($note['id'] ?? '')]);
			}

			$this->counts['targetsFilled']++;
		}
	}//end link()

	/**
	 * The contracts of one synchronization that match the filters.
	 *
	 * @param string               $synchronization The synchronization slug.
	 * @param array<string, mixed> $filters         The filters, without the synchronization.
	 *
	 * @return list<array<string, mixed>> Each contract's data with its `uuid`.
	 */
	private function contractsOf(string $synchronization, array $filters): array {
		$found = [];
		foreach ($this->contracts->findAllObjects(filters: $filters) as $contract) {
			$data = ($contract->getObject() ?? []);
			if (in_array((string) ($data['synchronizationId'] ?? ''), $this->syncIds(slug: $synchronization), true) === true) {
				$found[] = array_merge($data, ['uuid' => (string) $contract->getUuid()]);
			}
		}

		return $found;
	}//end contractsOf()

	/**
	 * The slug and, when the synchronization exists, the uuid it is stored under.
	 *
	 * @param string $slug The synchronization slug.
	 *
	 * @return list<string> The ids.
	 */
	private function syncIds(string $slug): array {
		if (isset($this->syncIds[$slug]) === false) {
			$this->syncIds[$slug] = [$slug];
			try {
				$options = new ObjectFindOptions(register: 'integriq', schema: 'synchronization');
				$sync    = $this->objects->find(id: $slug, options: $options, _rbac: false);
				if ($sync !== null) {
					$this->syncIds[$slug][] = (string) $sync->getUuid();
				}
			} catch (Throwable) {
				// Without the synchronization object, contracts carry its slug only.
				$this->syncIds[$slug] = [$slug];
			}
		}

		return $this->syncIds[$slug];
	}//end syncIds()

	/**
	 * One page of cases, oldest first.
	 *
	 * @param integer $offset The first row.
	 *
	 * @return list<ObjectEntity> The cases.
	 */
	private function page(int $offset): array {
		$result = $this->objects->findAll(
			config: ['filters' => ['register' => 'dossiq', 'schema' => 'case'], 'limit' => self::PAGE, 'offset' => $offset, 'sort' => ['created' => 'ASC']],
			_rbac: false,
			_multitenancy: false
		);

		return array_values(array_filter(($result['results'] ?? $result), static fn ($item): bool => $item instanceof ObjectEntity));
	}//end page()
}//end class
