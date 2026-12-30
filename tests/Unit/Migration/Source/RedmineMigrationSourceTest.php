<?php

/**
 * Integriq — Redmine migration adapter tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Migration\Source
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

namespace OCA\Integriq\Tests\Unit\Migration\Source;

use OCA\Integriq\Migration\Source\RedmineMigrationSource;
use OCA\Integriq\PropertySource\Exception\SourceUnreachableException;
use OCA\Integriq\PropertySource\RegistrySourceGateway;
use PHPUnit\Framework\TestCase;

/**
 * REQ-MSA-003 and REQ-MSA-004, against a mock-mode fixture rather than a live
 * Redmine, which cannot be staged on CI.
 *
 * @spec openspec/specs/migration-sources/spec.md#requirement-a-named-incumbent-has-an-adapter-and-a-supported-path-is-rehearsable-req-msa-003
 */
class RedmineMigrationSourceTest extends TestCase {
	/**
	 * A gateway double restricted to the method the real class has.
	 *
	 * @return RegistrySourceGateway The double.
	 */
	private function gateway(): RegistrySourceGateway {
		return $this->getMockBuilder(className: RegistrySourceGateway::class)
			->disableOriginalConstructor()
			->onlyMethods(['read'])
			->getMock();
	}//end gateway()

	/**
	 * describe() names the kinds, and says plainly that a journal entry has no
	 * stable key.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/migration-sources/spec.md#scenario-a-source-with-no-stable-identifier-says-so-before-the-run
	 */
	public function testDescribeDeclaresWhichKindsHaveAStableKey(): void {
		$described = (new RedmineMigrationSource($this->gateway()))->describe();

		$kinds = array_column($described['kinds'], 'stableIdentifier', 'kind');
		$this->assertTrue(condition: $kinds['issue']);
		$this->assertTrue(condition: $kinds['project']);
		$this->assertFalse(condition: $kinds['journal'], message: 'A journal entry is not addressable, so the adapter says so.');
	}//end testDescribeDeclaresWhichKindsHaveAStableKey()

	/**
	 * A count is the source's own total, and it is complete.
	 *
	 * @return void
	 */
	public function testACountIsTheSourcesOwnTotal(): void {
		$gateway = $this->gateway();
		$gateway->method('read')->willReturn(['total_count' => 14000, 'issues' => []]);

		$counted = (new RedmineMigrationSource($gateway))->count('issue');

		$this->assertSame(expected: 14000, actual: $counted['count']);
		$this->assertTrue(condition: $counted['complete']);
	}//end testACountIsTheSourcesOwnTotal()

	/**
	 * A source that does not answer is an unknown count reported as
	 * incomplete, never a count of zero that reads like an empty system.
	 *
	 * @return void
	 */
	public function testAnUnreachableSourceIsIncompleteNotZero(): void {
		$gateway = $this->gateway();
		$gateway->method('read')->willThrowException(new SourceUnreachableException('redmine', 'down'));

		$counted = (new RedmineMigrationSource($gateway))->count('issue');

		$this->assertFalse(condition: $counted['complete'], message: 'An unreachable source must not report a complete count.');
	}//end testAnUnreachableSourceIsIncompleteNotZero()

	/**
	 * A kind the adapter does not yield counts nothing and reads nothing.
	 *
	 * @return void
	 */
	public function testAnUnknownKindYieldsNothing(): void {
		$gateway = $this->gateway();
		$gateway->expects($this->never())->method('read');

		$adapter = new RedmineMigrationSource($gateway);

		$this->assertSame(expected: ['count' => 0, 'complete' => false], actual: $adapter->count('invoice'));
		$this->assertSame(expected: [], actual: (array)$adapter->read('invoice'));
	}//end testAnUnknownKindYieldsNothing()

	/**
	 * A read pages through the source and stops when it has everything.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/migration-sources/spec.md#scenario-an-adapter-yields-records-and-writes-nothing
	 */
	public function testAReadPagesThroughTheSource(): void {
		$gateway = $this->gateway();
		$gateway->method('read')->willReturnOnConsecutiveCalls(
			['total_count' => 3, 'issues' => [['id' => 1, 'subject' => 'een'], ['id' => 2, 'subject' => 'twee']]],
			['total_count' => 3, 'issues' => [['id' => 3, 'subject' => 'drie']]]
		);

		$records = (array)(new RedmineMigrationSource($gateway))->read('issue');

		$this->assertCount(expectedCount: 3, haystack: $records);
		$this->assertSame(expected: '3', actual: $records[2]->getForeignId());
		$this->assertSame(expected: 'drie', actual: $records[2]->getData()['subject']);
	}//end testAReadPagesThroughTheSource()

	/**
	 * Every issue carries its Redmine id as its foreign identity, in the
	 * provenance shape the property-source change already defines.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/migration-sources/spec.md#scenario-a-re-run-matches-rather-than-duplicates
	 */
	public function testEveryIssueCarriesItsRedmineIdentity(): void {
		$gateway = $this->gateway();
		$gateway->method('read')->willReturn(['total_count' => 1, 'issues' => [['id' => 42, 'subject' => 'een zaak']]]);

		$sample = (new RedmineMigrationSource($gateway))->sample('issue', [], 5);

		$this->assertCount(expectedCount: 1, haystack: $sample);
		$shape = $sample[0]->toArray();
		$this->assertSame(expected: 'redmine', actual: $shape['provenance']['provider']);
		$this->assertSame(expected: '42', actual: $shape['provenance']['sourceIdentifier']);
		$this->assertTrue(condition: $shape['match']['matchable']);
	}//end testEveryIssueCarriesItsRedmineIdentity()

	/**
	 * A journal entry yields a record that says it cannot be matched, rather
	 * than borrowing an identifier from somewhere else.
	 *
	 * @return void
	 */
	public function testAJournalEntryIsNotMatchable(): void {
		$gateway = $this->gateway();
		$gateway->method('read')->willReturn(['total_count' => 1, 'journals' => [['notes' => 'een notitie']]]);

		$sample = (new RedmineMigrationSource($gateway))->sample('journal');

		$this->assertCount(expectedCount: 1, haystack: $sample);
		$this->assertNull(actual: $sample[0]->getForeignId());
		$this->assertFalse(condition: $sample[0]->isMatchable());
	}//end testAJournalEntryIsNotMatchable()

	/**
	 * The adapter reads the configured source and asks for nothing else: a
	 * rehearsal reads and writes nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/migration-sources/spec.md#scenario-an-adapter-yields-records-and-writes-nothing
	 * @spec openspec/specs/migration-sources/spec.md#scenario-a-rehearsal-reads-the-real-system-and-writes-nothing
	 */
	public function testARehearsalOnlyEverReads(): void {
		$gateway = $this->gateway();
		$gateway->expects($this->atLeastOnce())
			->method('read')
			->with('redmine', 'redmine-acceptatie', $this->anything(), $this->anything())
			->willReturn(['total_count' => 0, 'issues' => []]);

		(new RedmineMigrationSource($gateway))->count('issue', ['source' => 'redmine-acceptatie']);
	}//end testARehearsalOnlyEverReads()
	/**
	 * The adapter's source id.
	 *
	 * @return void
	 */
	public function testTheAdapterIdIsRedmine(): void {
		$this->assertSame(expected: RedmineMigrationSource::ID, actual: (new RedmineMigrationSource($this->gateway()))->sourceId());
		$this->assertSame(expected: 'redmine', actual: RedmineMigrationSource::ID);
	}//end testTheAdapterIdIsRedmine()

	/**
	 * A source that stops answering mid-read keeps what was read so far;
	 * a non-array row is skipped.
	 *
	 * @return void
	 */
	public function testAReadStopsAtAnUnreachablePageAndSkipsNonRows(): void {
		$gateway = $this->gateway();
		$gateway->expects($this->exactly(count: 2))->method('read')->willReturnCallback(
			static function (string $id, string $slug, string $endpoint, array $query): array {
				if ($query['offset'] > 0) {
					throw new SourceUnreachableException('redmine', 'down');
				}

				return ['total_count' => 10, 'issues' => [['id' => 1, 'subject' => 'Een'], 'garbage', ['id' => 2, 'subject' => 'Twee']]];
			}
		);

		$records = (array)(new RedmineMigrationSource($gateway))->read('issue');

		$this->assertCount(expectedCount: 2, haystack: $records);
		$this->assertSame(expected: ['1', '2'], actual: array_map(static fn ($record) => $record->getForeignId(), $records));
	}//end testAReadStopsAtAnUnreachablePageAndSkipsNonRows()

	/**
	 * An empty page ends a read even when the total promises more.
	 *
	 * @return void
	 */
	public function testAnEmptyPageEndsARead(): void {
		$gateway = $this->gateway();
		$gateway->expects($this->once())->method('read')->willReturn(['total_count' => 99, 'issues' => []]);

		$this->assertSame(expected: [], actual: (array)(new RedmineMigrationSource($gateway))->read('issue'));
	}//end testAnEmptyPageEndsARead()

	/**
	 * A sample is bounded, skips non-rows, and is empty for an unknown kind.
	 *
	 * @return void
	 */
	public function testASampleIsBoundedAndSkipsNonRows(): void {
		$gateway = $this->gateway();
		$gateway->expects($this->once())->method('read')
			->with('redmine', $this->anything(), '/projects.json', ['limit' => 2])
			->willReturn(['projects' => ['garbage', ['id' => 7], ['id' => 8], ['id' => 9]]]);

		$adapter = new RedmineMigrationSource($gateway);
		$sample = $adapter->sample('project', [], 2);

		$this->assertSame(expected: ['7', '8'], actual: array_map(static fn ($record) => $record->getForeignId(), $sample));
		$this->assertSame(expected: [], actual: $adapter->sample('invoice'));
	}//end testASampleIsBoundedAndSkipsNonRows()

	/**
	 * A sample of an unreachable source is empty.
	 *
	 * @return void
	 */
	public function testASampleOfAnUnreachableSourceIsEmpty(): void {
		$gateway = $this->gateway();
		$gateway->method('read')->willThrowException(new SourceUnreachableException('redmine', 'down'));

		$this->assertSame(expected: [], actual: (new RedmineMigrationSource($gateway))->sample('issue'));
	}//end testASampleOfAnUnreachableSourceIsEmpty()
}//end class
