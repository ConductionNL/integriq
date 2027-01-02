<?php

/**
 * How a change feed's rows become subscription changes.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Registry;

use OCA\Integriq\Service\Registry\ChangeRowShape;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-provider-per-registry-req-rsc-001
 */
final class ChangeRowShapeTest extends TestCase {

	/**
	 * The shape of a feed that keys its rows by bsn and its events by eventId.
	 *
	 * @return ChangeRowShape
	 */
	private static function shape(): ChangeRowShape {
		return new ChangeRowShape(identityKey: 'bsn', referenceKey: 'eventId');
	}//end shape()

	/**
	 * A row becomes a change with its identity, changed properties and the registry's event id.
	 *
	 * @return void
	 */
	public function testARowBecomesAChange(): void {
		$changes = self::shape()->changesIn(
			rows: [['bsn' => '123', 'eventId' => 'e-1', 'gewijzigd' => ['naam' => 'Jansen']]]
		);

		$this->assertCount(expectedCount: 1, haystack: $changes);
		$this->assertSame(expected: '123', actual: $changes[0]->getIdentity());
		$this->assertSame(expected: ['naam' => 'Jansen'], actual: $changes[0]->getProperties());
		$this->assertSame(expected: 'e-1', actual: $changes[0]->getEventReference());
	}//end testARowBecomesAChange()

	/**
	 * Changes keep the order of the rows.
	 *
	 * @return void
	 */
	public function testChangesKeepTheOrderOfTheRows(): void {
		$changes = self::shape()->changesIn(
			rows: [
				['bsn' => '2', 'gewijzigd' => ['a' => 1]],
				['bsn' => '1', 'gewijzigd' => ['a' => 2]],
			]
		);

		$this->assertSame(expected: ['2', '1'], actual: array_map(callback: static fn ($change): string => $change->getIdentity(), array: $changes));
	}//end testChangesKeepTheOrderOfTheRows()

	/**
	 * Without the feed's own event key the row's eventReference is the reference, and without both it is empty.
	 *
	 * @return void
	 */
	public function testTheEventReferenceFallsBackToTheRowsOwn(): void {
		$changes = self::shape()->changesIn(
			rows: [
				['bsn' => '1', 'eventReference' => 'fallback', 'gewijzigd' => ['a' => 1]],
				['bsn' => '2', 'gewijzigd' => ['a' => 1]],
			]
		);

		$this->assertSame(expected: 'fallback', actual: $changes[0]->getEventReference());
		$this->assertSame(expected: '', actual: $changes[1]->getEventReference());
	}//end testTheEventReferenceFallsBackToTheRowsOwn()

	/**
	 * Rows that are not arrays, have no identity or carry no changed properties are skipped, the others kept.
	 *
	 * @return void
	 */
	public function testRowsWithoutAnIdentityOrChangesAreSkipped(): void {
		$changes = self::shape()->changesIn(
			rows: [
				'not a row',
				['bsn' => '', 'gewijzigd' => ['a' => 1]],
				['gewijzigd' => ['a' => 1]],
				['bsn' => '3'],
				['bsn' => '4', 'gewijzigd' => []],
				['bsn' => '5', 'gewijzigd' => 'text'],
				['bsn' => '6', 'gewijzigd' => ['a' => 1]],
			]
		);

		$this->assertCount(expectedCount: 1, haystack: $changes);
		$this->assertSame(expected: '6', actual: $changes[0]->getIdentity());
	}//end testRowsWithoutAnIdentityOrChangesAreSkipped()

	/**
	 * A feed that is not a list of rows gives no changes.
	 *
	 * @return void
	 */
	public function testAFeedThatIsNotIterableGivesNoChanges(): void {
		$this->assertSame(expected: [], actual: self::shape()->changesIn(rows: null));
		$this->assertSame(expected: [], actual: self::shape()->changesIn(rows: 'rows'));
		$this->assertSame(expected: [], actual: self::shape()->changesIn(rows: []));
	}//end testAFeedThatIsNotIterableGivesNoChanges()

	/**
	 * The identity and reference keys are the ones the shape was built with.
	 *
	 * @return void
	 */
	public function testTheShapeReadsItsOwnKeys(): void {
		$shape   = new ChangeRowShape(identityKey: 'kvk', referenceKey: 'ref');
		$changes = $shape->changesIn(rows: [['kvk' => '9', 'bsn' => '1', 'ref' => 'r', 'eventId' => 'x', 'gewijzigd' => ['a' => 1]]]);

		$this->assertSame(expected: '9', actual: $changes[0]->getIdentity());
		$this->assertSame(expected: 'r', actual: $changes[0]->getEventReference());
	}//end testTheShapeReadsItsOwnKeys()
}//end class
