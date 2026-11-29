<?php

/**
 * OneRosterClassRosterRead tests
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
 * @spec openspec/changes/class-roster-import-target/specs/exchange-jobs/spec.md#requirement-a-class-roster-import-job-reads-the-schools-classes-from-the-oneroster-source-its-scope-names
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Exchange;

use OCA\Integriq\Adapters\Support\SupplierCallException;
use OCA\Integriq\Adapters\Support\SupplierSourceCall;
use OCA\Integriq\Service\Exchange\OneRosterClassRoster;
use OCA\Integriq\Service\Exchange\OneRosterClassRosterRead;
use PHPUnit\Framework\TestCase;

/**
 * A OneRoster source is read page by page into class-roster job records.
 *
 * @covers \OCA\Integriq\Service\Exchange\OneRosterClassRosterRead
 */
final class OneRosterClassRosterReadTest extends TestCase {

	/**
	 * Every call: [slug, endpoint, offset, limit, withholdBodies].
	 *
	 * @var array<int, array{0: string, 1: string, 2: int, 3: int, 4: bool}>
	 */
	private array $calls = [];

	/**
	 * A read whose source answers each collection from the given rows, page by page.
	 *
	 * @param array<string, array<int, mixed>|null> $collections Collection name to all its rows; null answers without the collection.
	 *
	 * @return OneRosterClassRosterRead
	 */
	private function read(array $collections): OneRosterClassRosterRead {
		$calls = $this->createMock(originalClassName: SupplierSourceCall::class);
		$calls->method('json')->willReturnCallback(
			function (string $slug, string $endpoint, string $method='GET', array $config=[], bool $withholdBodies=false) use ($collections): array {
				$offset        = (int) $config['query']['offset'];
				$limit         = (int) $config['query']['limit'];
				$this->calls[] = [$slug, $endpoint, $offset, $limit, $withholdBodies];
				$name          = substr($endpoint, (strrpos($endpoint, '/') + 1));
				if (($collections[$name] ?? null) === null) {
					return ['statusInfoSet' => []];
				}

				return [$name => array_slice($collections[$name], $offset, $limit)];
			}
		);

		return new OneRosterClassRosterRead(calls: $calls, roster: new OneRosterClassRoster());
	}//end read()

	/**
	 * The three collections are read and mapped to one `{recordId, data}` per active class, named by username.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/class-roster-import-target/specs/exchange-jobs/spec.md#scenario-the-job-reads-its-source-and-hands-the-classes-to-learniq
	 */
	public function testTheCollectionsBecomeOneRecordPerClass(): void {
		$records = $this->read(
			collections: [
				'classes'     => [
					['sourcedId' => 'cls-3h1', 'title' => '3H1', 'terms' => [['schoolYear' => '2027']], 'grades' => ['09']],
					['sourcedId' => 'cls-old', 'title' => '2H1', 'status' => 'tobedeleted'],
				],
				'enrollments' => [
					['class' => ['sourcedId' => 'cls-3h1'], 'user' => ['sourcedId' => 'u-121'], 'role' => 'student'],
					['class' => ['sourcedId' => 'cls-3h1'], 'user' => ['sourcedId' => 'u-t1'], 'role' => 'teacher'],
				],
				'users'       => [
					['sourcedId' => 'u-121', 'username' => 'vo-leerling-121'],
					['sourcedId' => 'u-t1', 'username' => ''],
				],
			]
		)->records(sourceSlug: 'oneroster-school', externalSource: 'somtoday');

		self::assertSame(
			expected: [
				[
					'recordId' => 'cls-3h1',
					'data'     => [
						'externalId'     => 'cls-3h1',
						'externalSource' => 'somtoday',
						'name'           => '3H1',
						'academicYear'   => '2026-2027',
						'programmeYear'  => 9,
						'learnerIds'     => ['vo-leerling-121'],
						'teacherIds'     => ['u-t1'],
					],
				],
			],
			actual: $records
		);
		self::assertSame(
			expected: [
				['oneroster-school', '/ims/oneroster/v1p1/classes', 0, 100, true],
				['oneroster-school', '/ims/oneroster/v1p1/enrollments', 0, 100, true],
				['oneroster-school', '/ims/oneroster/v1p1/users', 0, 100, true],
			],
			actual: $this->calls,
			message: 'One page each, pupil names withheld from the call log.'
		);
	}//end testTheCollectionsBecomeOneRecordPerClass()

	/**
	 * A collection longer than a page is read on until a short page.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/class-roster-import-target/specs/exchange-jobs/spec.md#scenario-a-school-with-more-classes-than-one-page
	 */
	public function testALongCollectionIsReadPageByPage(): void {
		$classes = [];
		for ($i = 0; $i < 101; $i++) {
			$classes[] = ['sourcedId' => 'cls-'.$i, 'title' => 'K'.$i];
		}

		$records = $this->read(collections: ['classes' => $classes, 'enrollments' => [], 'users' => []])
			->records(sourceSlug: 'oneroster-school', externalSource: 'magister');

		self::assertCount(expectedCount: 101, haystack: $records);
		self::assertSame(expected: 'cls-100', actual: $records[100]['recordId']);
		self::assertSame(
			expected: [0, 100],
			actual: array_column(array_filter($this->calls, static fn (array $call): bool => str_ends_with($call[1], '/classes')), 2)
		);
	}//end testALongCollectionIsReadPageByPage()

	/**
	 * An answer without the collection stops the read: nothing is handed over.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/class-roster-import-target/specs/exchange-jobs/spec.md#scenario-a-job-without-a-source-or-with-a-failing-source-hands-nothing-over
	 */
	public function testAnAnswerWithoutTheCollectionStopsTheRead(): void {
		$this->expectException(exception: SupplierCallException::class);
		$this->expectExceptionMessage(message: 'oneroster-school answered /ims/oneroster/v1p1/enrollments without enrollments.');

		$this->read(collections: ['classes' => [], 'enrollments' => null, 'users' => []])
			->records(sourceSlug: 'oneroster-school', externalSource: 'magister');
	}//end testAnAnswerWithoutTheCollectionStopsTheRead()

	/**
	 * A source that never answers a short page stops at the page limit instead of handing over part of a school.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/class-roster-import-target/specs/exchange-jobs/spec.md#scenario-a-school-with-more-classes-than-one-page
	 */
	public function testAReadWithoutEndStopsAtThePageLimit(): void {
		$calls = $this->createMock(originalClassName: SupplierSourceCall::class);
		$calls->method('json')->willReturn(['classes' => array_fill(0, OneRosterClassRosterRead::PAGE_SIZE, ['sourcedId' => 'cls-same'])]);
		$read = new OneRosterClassRosterRead(calls: $calls, roster: new OneRosterClassRoster());

		$this->expectException(exception: SupplierCallException::class);
		$this->expectExceptionMessage(message: 'oneroster-school has more than 500 pages of classes; nothing is imported.');

		$read->records(sourceSlug: 'oneroster-school', externalSource: 'magister');
	}//end testAReadWithoutEndStopsAtThePageLimit()
}//end class
