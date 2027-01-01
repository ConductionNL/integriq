<?php

/**
 * OneRosterClassRoster tests
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Exchange
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/exchange-jobs/spec.md#requirement-an-import-job-may-hand-a-schools-classes-to-learniq-as-class-roster-records
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Exchange;

use OCA\Integriq\Service\Exchange\OneRosterClassRoster;
use PHPUnit\Framework\TestCase;

/**
 * A OneRoster read of classes and enrollments becomes one class-roster record per class.
 */
class OneRosterClassRosterTest extends TestCase {

	/**
	 * Two classes, their pupils and teachers, a leaver and an aide.
	 *
	 * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
	 */
	private function read(): array {
		$classes = [
			['sourcedId' => 'cls-3h1', 'title' => '3H1', 'status' => 'active', 'terms' => [['sourcedId' => 't1', 'schoolYear' => '2027']], 'grades' => ['09']],
			['sourcedId' => 'cls-old', 'title' => '2H1', 'status' => 'tobedeleted'],
			['sourcedId' => 'cls-4v2', 'classCode' => '4V2'],
		];
		$enrollments = [
			['class' => ['sourcedId' => 'cls-3h1'], 'user' => ['sourcedId' => 'u-121'], 'role' => 'student'],
			['class' => ['sourcedId' => 'cls-3h1'], 'user' => ['sourcedId' => 'u-122'], 'role' => 'student'],
			['class' => ['sourcedId' => 'cls-3h1'], 'user' => ['sourcedId' => 'u-122'], 'role' => 'student'],
			['class' => ['sourcedId' => 'cls-3h1'], 'user' => ['sourcedId' => 'u-123'], 'role' => 'student', 'status' => 'tobedeleted'],
			['class' => ['sourcedId' => 'cls-3h1'], 'user' => ['sourcedId' => 'u-t1'], 'role' => 'teacher'],
			['class' => ['sourcedId' => 'cls-3h1'], 'user' => ['sourcedId' => 'u-aide'], 'role' => 'aide'],
			['class' => ['sourcedId' => 'cls-4v2'], 'user' => ['sourcedId' => 'u-201'], 'role' => 'student'],
		];

		return [$classes, $enrollments];
	}//end read()

	/**
	 * Each active class is one record with its current members, named by username when known.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#scenario-a-class-with-a-leaver
	 */
	public function testEachActiveClassIsOneRecordWithItsCurrentMembers(): void {
		[$classes, $enrollments] = $this->read();
		$records = (new OneRosterClassRoster())->records(
			classes: $classes,
			enrollments: $enrollments,
			source: 'magister',
			usernames: ['u-121' => 'vo-leerling-121', 'u-t1' => 'vo-docent-01']
		);

		self::assertSame(
			expected: [
				[
					'externalId'     => 'cls-3h1',
					'externalSource' => 'magister',
					'name'           => '3H1',
					'academicYear'   => '2026-2027',
					'programmeYear'  => 9,
					'learnerIds'     => ['vo-leerling-121', 'u-122'],
					'teacherIds'     => ['vo-docent-01'],
				],
				[
					'externalId'     => 'cls-4v2',
					'externalSource' => 'magister',
					'name'           => '4V2',
					'academicYear'   => '',
					'programmeYear'  => null,
					'learnerIds'     => ['u-201'],
					'teacherIds'     => [],
				],
			],
			actual: $records
		);
	}//end testEachActiveClassIsOneRecordWithItsCurrentMembers()

	/**
	 * A class without a sourcedId, and enrollments that name no class or user, add nothing.
	 *
	 * @return void
	 */
	public function testRowsWithoutIdsAddNothing(): void {
		$records = (new OneRosterClassRoster())->records(
			classes: [['title' => 'No id']],
			enrollments: [['role' => 'student'], ['class' => ['sourcedId' => 'x'], 'role' => 'student']],
			source: 'somtoday'
		);

		self::assertSame(expected: [], actual: $records);
	}//end testRowsWithoutIdsAddNothing()
}//end class
