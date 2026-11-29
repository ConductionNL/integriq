<?php

/**
 * Integriq OneRosterClassRosterRead
 *
 * Reads `classes`, `enrollments` and `users` from a OneRoster 1.1 source
 * and turns them into the records of a `class-roster` import job, one per
 * class, through {@see OneRosterClassRoster}.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Exchange
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/class-roster-import-target/specs/exchange-jobs/spec.md#requirement-a-class-roster-import-job-reads-the-schools-classes-from-the-oneroster-source-its-scope-names
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Exchange;

use OCA\Integriq\Adapters\Support\SupplierCallException;
use OCA\Integriq\Adapters\Support\SupplierSourceCall;

/**
 * The read half of a `class-roster` import: a OneRoster source to job records.
 *
 * Every collection is read page by page (`limit`/`offset`) until a page
 * answers fewer rows than asked. A read that would need more than
 * {@see self::MAX_PAGES} pages stops with an error instead of handing over
 * part of a school: a class missing from a partial read would read as a
 * class whose pupils all left. Pupil names stay out of the call log.
 *
 * @spec openspec/changes/class-roster-import-target/specs/exchange-jobs/spec.md#requirement-a-class-roster-import-job-reads-the-schools-classes-from-the-oneroster-source-its-scope-names
 */
class OneRosterClassRosterRead {

	/**
	 * The OneRoster 1.1 rostering path below the source's address.
	 *
	 * @var string
	 */
	public const BASE_PATH = '/ims/oneroster/v1p1';

	/**
	 * Rows asked per page.
	 *
	 * @var int
	 */
	public const PAGE_SIZE = 100;

	/**
	 * Pages read per collection before the read stops as incomplete.
	 *
	 * @var int
	 */
	public const MAX_PAGES = 500;

	/**
	 * Constructor.
	 *
	 * @param SupplierSourceCall   $calls  Calls the school's OneRoster source.
	 * @param OneRosterClassRoster $roster Maps the read to class-roster records.
	 */
	public function __construct(
		private readonly SupplierSourceCall $calls,
		private readonly OneRosterClassRoster $roster,
	) {
	}//end __construct()

	/**
	 * The job records of one source: `{recordId, data}` per active class.
	 *
	 * @param string $sourceSlug     The OneRoster source's slug in register integriq.
	 * @param string $externalSource The student administration the records name, e.g. `magister`.
	 *
	 * @return array<int, array{recordId: string, data: array<string, mixed>}> One record per class.
	 *
	 * @throws SupplierCallException When the source is missing, refuses, answers no collection or has too many pages.
	 *
	 * @spec openspec/changes/class-roster-import-target/specs/exchange-jobs/spec.md#requirement-a-class-roster-import-job-reads-the-schools-classes-from-the-oneroster-source-its-scope-names
	 */
	public function records(string $sourceSlug, string $externalSource): array {
		$classes     = $this->collection(sourceSlug: $sourceSlug, name: 'classes');
		$enrollments = $this->collection(sourceSlug: $sourceSlug, name: 'enrollments');
		$usernames   = $this->usernames(users: $this->collection(sourceSlug: $sourceSlug, name: 'users'));

		$records = [];
		foreach ($this->roster->records(classes: $classes, enrollments: $enrollments, source: $externalSource, usernames: $usernames) as $record) {
			$records[] = ['recordId' => (string) $record['externalId'], 'data' => $record];
		}

		return $records;
	}//end records()

	/**
	 * Every row of one OneRoster collection, page by page.
	 *
	 * @param string $sourceSlug The source's slug.
	 * @param string $name       `classes`, `enrollments` or `users`.
	 *
	 * @return array<int, array<string, mixed>> The rows.
	 *
	 * @throws SupplierCallException When a page fails, carries no collection, or the pages run out.
	 */
	private function collection(string $sourceSlug, string $name): array {
		$rows = [];
		for ($page = 0; $page < self::MAX_PAGES; $page++) {
			$answer = $this->calls->json(
				slug: $sourceSlug,
				endpoint: self::BASE_PATH.'/'.$name,
				config: ['query' => ['limit' => self::PAGE_SIZE, 'offset' => ($page * self::PAGE_SIZE)]],
				withholdBodies: true
			);

			$pageRows = ($answer[$name] ?? null);
			if (is_array($pageRows) === false) {
				throw new SupplierCallException(message: sprintf('%s answered %s without %s.', $sourceSlug, self::BASE_PATH.'/'.$name, $name));
			}

			$pageRows = array_values(array_filter($pageRows, 'is_array'));
			$rows     = array_merge($rows, $pageRows);
			if (count($pageRows) < self::PAGE_SIZE) {
				return $rows;
			}
		}

		throw new SupplierCallException(
			message: sprintf('%s has more than %d pages of %s; nothing is imported.', $sourceSlug, self::MAX_PAGES, $name)
		);
	}//end collection()

	/**
	 * User `sourcedId` to `username`, for the users that carry one.
	 *
	 * @param array<int, array<string, mixed>> $users The `users` rows.
	 *
	 * @return array<string, string>
	 */
	private function usernames(array $users): array {
		$names = [];
		foreach ($users as $user) {
			$id   = (string) ($user['sourcedId'] ?? '');
			$name = (string) ($user['username'] ?? '');
			if ($id !== '' && $name !== '') {
				$names[$id] = $name;
			}
		}

		return $names;
	}//end usernames()
}//end class
