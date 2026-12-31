<?php

/**
 * The reconciliation matcher indexes listed items, matches an object to one
 * of them, and evaluates a synchronization's conditions.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/staff-timetable-sync/spec.md#requirement-a-nightly-run-repairs-drift-without-making-teachers-inactive-on-a-partial-read-req-hrs-004
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use OCA\Integriq\Service\Synchronization\ReconciliationMatcher;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ReconciliationMatcher.
 */
final class ReconciliationMatcherTest extends TestCase {

	/**
	 * The matcher under test.
	 *
	 * @var ReconciliationMatcher
	 */
	private ReconciliationMatcher $matcher;

	/**
	 * Build the matcher.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->matcher = new ReconciliationMatcher();
	}//end setUp()

	/**
	 * Items are keyed by the id at a dot path; an item without a usable id is left out.
	 *
	 * @return void
	 */
	public function testIndexByIdKeysItemsAndSkipsThoseWithoutAnId(): void {
		$byId = $this->matcher->indexById(
			items: [
				['meta' => ['id' => 7], 'name' => 'seven'],
				['meta' => ['id' => 'b'], 'name' => 'bee'],
				['meta' => ['id' => ''], 'name' => 'empty'],
				['meta' => ['id' => ['x']], 'name' => 'array'],
				['name' => 'none'],
			],
			idPosition: 'meta.id'
		);

		$this->assertSame(expected: ['7', 'b'], actual: array_map(callback: 'strval', array: array_keys(array: $byId)));
		$this->assertSame(expected: 'seven', actual: $byId['7']['name']);
		$this->assertSame(expected: 'bee', actual: $byId['b']['name']);
	}//end testIndexByIdKeysItemsAndSkipsThoseWithoutAnId()

	/**
	 * Pairs are tried in order: the first pair whose source value matches an item wins.
	 *
	 * @return void
	 */
	public function testFindMatchTriesThePairsInOrder(): void {
		$items = [
			'1' => ['email' => 'a@example.nl', 'code' => 'T1'],
			'2' => ['email' => 'b@example.nl', 'code' => 'T2'],
		];
		$pairs = [
			['source' => 'employee.code', 'target' => 'code'],
			['source' => 'employee.mail', 'target' => 'email'],
		];

		$found = $this->matcher->findMatch(
			pairs: $pairs,
			object: ['employee' => ['code' => 'T2', 'mail' => 'a@example.nl']],
			items: $items,
			claimed: []
		);

		$this->assertSame(expected: '2', actual: $found);
	}//end testFindMatchTriesThePairsInOrder()

	/**
	 * A pair whose source value is empty or not scalar is skipped, and the next pair is tried.
	 *
	 * @return void
	 */
	public function testFindMatchSkipsAPairWithoutASourceValue(): void {
		$items = ['1' => ['email' => 'a@example.nl', 'code' => '']];
		$pairs = [
			['source' => 'code', 'target' => 'code'],
			['source' => 'tags', 'target' => 'code'],
			['source' => 'mail', 'target' => 'email'],
		];

		$found = $this->matcher->findMatch(
			pairs: $pairs,
			object: ['code' => '', 'tags' => ['x'], 'mail' => 'a@example.nl'],
			items: $items,
			claimed: []
		);

		$this->assertSame(expected: '1', actual: $found);
	}//end testFindMatchSkipsAPairWithoutASourceValue()

	/**
	 * An item already claimed by another object is never matched again.
	 *
	 * @return void
	 */
	public function testFindMatchIgnoresClaimedItems(): void {
		$items = [
			'1' => ['email' => 'a@example.nl'],
			'2' => ['email' => 'a@example.nl'],
		];
		$pairs = [['source' => 'mail', 'target' => 'email']];
		$object = ['mail' => 'a@example.nl'];

		$this->assertSame(expected: '1', actual: $this->matcher->findMatch(pairs: $pairs, object: $object, items: $items, claimed: []));
		$this->assertSame(
			expected: '2',
			actual: $this->matcher->findMatch(pairs: $pairs, object: $object, items: $items, claimed: ['1' => true])
		);
		$this->assertNull(
			actual: $this->matcher->findMatch(pairs: $pairs, object: $object, items: $items, claimed: ['1' => true, '2' => true])
		);
	}//end testFindMatchIgnoresClaimedItems()

	/**
	 * Values are compared as strings, so a numeric source matches a string target.
	 *
	 * @return void
	 */
	public function testFindMatchComparesValuesAsStrings(): void {
		$found = $this->matcher->findMatch(
			pairs: [['source' => 'number', 'target' => 'nr']],
			object: ['number' => 42],
			items: ['x' => ['nr' => '42']],
			claimed: []
		);

		$this->assertSame(expected: 'x', actual: $found);
	}//end testFindMatchComparesValuesAsStrings()

	/**
	 * Nothing matches when no item carries the value.
	 *
	 * @return void
	 */
	public function testFindMatchReturnsNullWithoutAMatch(): void {
		$found = $this->matcher->findMatch(
			pairs: [['source' => 'mail', 'target' => 'email']],
			object: ['mail' => 'nobody@example.nl'],
			items: ['1' => ['email' => 'a@example.nl']],
			claimed: []
		);

		$this->assertNull(actual: $found);
	}//end testFindMatchReturnsNullWithoutAMatch()

	/**
	 * No conditions always hold.
	 *
	 * @return void
	 */
	public function testNoConditionsHold(): void {
		$this->assertTrue(condition: $this->matcher->conditionsHold(conditions: [], data: []));
		$this->assertTrue(condition: $this->matcher->conditionsHold(conditions: null, data: []));
	}//end testNoConditionsHold()

	/**
	 * A single JsonLogic object is evaluated against the data.
	 *
	 * @return void
	 */
	public function testASingleJsonLogicConditionIsEvaluated(): void {
		$conditions = ['==' => [['var' => 'status'], 'active']];

		$this->assertTrue(condition: $this->matcher->conditionsHold(conditions: $conditions, data: ['status' => 'active']));
		$this->assertFalse(condition: $this->matcher->conditionsHold(conditions: $conditions, data: ['status' => 'left']));
	}//end testASingleJsonLogicConditionIsEvaluated()

	/**
	 * A list holds only when every group in it holds.
	 *
	 * @return void
	 */
	public function testAListHoldsOnlyWhenEveryGroupHolds(): void {
		$conditions = [
			['==' => [['var' => 'status'], 'active']],
			['>' => [['var' => 'hours'], 0]],
		];

		$this->assertTrue(condition: $this->matcher->conditionsHold(conditions: $conditions, data: ['status' => 'active', 'hours' => 8]));
		$this->assertFalse(condition: $this->matcher->conditionsHold(conditions: $conditions, data: ['status' => 'active', 'hours' => 0]));
	}//end testAListHoldsOnlyWhenEveryGroupHolds()

	/**
	 * Only a literal false fails a group: a falsy result such as null or 0 does not.
	 *
	 * @return void
	 */
	public function testOnlyALiteralFalseFailsAGroup(): void {
		$this->assertTrue(condition: $this->matcher->conditionsHold(conditions: ['var' => 'missing'], data: []));
		$this->assertTrue(condition: $this->matcher->conditionsHold(conditions: ['var' => 'zero'], data: ['zero' => 0]));
	}//end testOnlyALiteralFalseFailsAGroup()
}//end class
