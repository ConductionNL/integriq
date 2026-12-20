<?php

/**
 * Lists the cases the Jira sync wrote, through OpenRegister.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\JiraTempoSync;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use Throwable;

/**
 * A {@see CaseIndex} and {@see PipelineIndex} over OpenRegister's ObjectService, page by page.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class OpenRegisterCaseIndex implements CaseIndex, PipelineIndex, TimeEntryIndex {
	/**
	 * Cases per page.
	 */
	public const PAGE_SIZE = 500;

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister's object service.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
	) {
	}//end __construct()

	/**
	 * Every case of a case type.
	 *
	 * @param array<string, mixed> $target   `register` and `schema` (slugs).
	 * @param string               $caseType The case type uuid.
	 *
	 * @return list<array<string, mixed>> The cases.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function cases(array $target, string $caseType): array {
		return $this->rows(filters: self::filters(target: $target) + ['caseType' => $caseType]);
	}//end cases()

	/**
	 * Every pipeline with this title.
	 *
	 * @param array<string, mixed> $target `register` and `schema` (slugs).
	 * @param string               $title  The pipeline title.
	 *
	 * @return list<array<string, mixed>> The pipelines.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function pipelines(array $target, string $title): array {
		return $this->rows(filters: self::filters(target: $target) + ['title' => $title]);
	}//end pipelines()

	/**
	 * The register and schema filters of a target.
	 *
	 * @param array<string, mixed> $target `register` and `schema`.
	 *
	 * @return array{register: string, schema: string} The filters.
	 */
	private static function filters(array $target): array {
		return ['register' => (string) ($target['register'] ?? ''), 'schema' => (string) ($target['schema'] ?? '')];
	}//end filters()

	/**
	 * One stored case by its uuid.
	 *
	 * @param string $uuid The case uuid.
	 *
	 * @return array<string, mixed>|null The case with its `id`, or null when it is not stored.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function find(string $uuid): array|null {
		$found = $this->stored(uuid: $uuid);
		if ($found === null) {
			return null;
		}

		return self::asArray(row: $found);
	}//end find()

	/**
	 * The stored object, or null when it is missing or cannot be read.
	 *
	 * @param string $uuid The object uuid.
	 *
	 * @return mixed The object, or null.
	 */
	private function stored(string $uuid): mixed {
		try {
			return $this->objectService->find(id: $uuid, _rbac: false, _multitenancy: false);
		} catch (Throwable) {
			return null;
		}
	}//end stored()

	/**
	 * {@inheritDoc}
	 *
	 * @param string $register The register slug.
	 * @param string $schema   The schema slug.
	 *
	 * @return list<array<string, mixed>> The entries.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function migrated(string $register, string $schema): array {
		return $this->rows(filters: ['register' => $register, 'schema' => $schema, 'origin' => 'migration']);
	}//end migrated()

	/**
	 * Every object matching the filters, page by page.
	 *
	 * @param array<string, string> $filters The filters.
	 *
	 * @return list<array<string, mixed>> The objects, each with its `id`.
	 */
	private function rows(array $filters): array {
		$cases  = [];
		$offset = 0;
		do {
			$rows = $this->page(filters: $filters, offset: $offset);
			$size = count($rows);
			array_push($cases, ...array_map(static fn (mixed $row): array => self::asArray(row: $row), $rows));
			$offset += self::PAGE_SIZE;
		} while ($size === self::PAGE_SIZE);

		return $cases;
	}//end rows()

	/**
	 * One page of objects; a paged answer gives its `results`.
	 *
	 * @param array<string, string> $filters The filters.
	 * @param int                   $offset  The first object of the page.
	 *
	 * @return list<mixed> The rows.
	 */
	private function page(array $filters, int $offset): array {
		$found = $this->objectService->findAll(
			config: ['filters' => $filters, 'limit' => self::PAGE_SIZE, 'offset' => $offset],
			_rbac: false,
			_multitenancy: false
		);
		if (is_array($found) === true && isset($found['results']) === true) {
			$found = $found['results'];
		}

		return array_values((array)$found);
	}//end page()

	/**
	 * One row as an array with its `id`.
	 *
	 * @param mixed $row The row.
	 *
	 * @return array<string, mixed> The case.
	 */
	private static function asArray(mixed $row): array {
		if ($row instanceof ObjectEntity) {
			$data       = (array)$row->getObject();
			$data['id'] = (string)$row->getUuid();
			return $data;
		}

		if (is_array($row) === true) {
			$row['id'] ??= ($row['@self']['id'] ?? null);
			return $row;
		}

		return [];
	}//end asArray()
}//end class
