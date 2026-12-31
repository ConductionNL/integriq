<?php

/**
 * Direct tests for the filter dialects EventService::evaluateFilters applies.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://integriq.app
 *
 * @spec openspec/specs/events-cloudevents/spec.md#requirement-cloudevent-fan-out-to-matching-subscriptions-req-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\EventService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The exact, prefix and suffix dialects match strictly, and a field missing from the event is an empty string for prefix and suffix.
 */
class EventServiceFilterDialectsTest extends TestCase {

	/**
	 * Run the private filter evaluation on a service built without its collaborators (it uses none).
	 *
	 * @param array $eventData The event data.
	 * @param array $filters The subscription filters.
	 *
	 * @return bool
	 */
	private function passes(array $eventData, array $filters): bool {
		$service = (new ReflectionClass(EventService::class))->newInstanceWithoutConstructor();
		$method = new ReflectionMethod(EventService::class, 'evaluateFilters');

		return $method->invoke($service, $eventData, $filters);
	}//end passes()

	/**
	 * An exact filter is an identical comparison, not a loose one.
	 *
	 * @return void
	 */
	public function testExactIsIdentical(): void {
		$this->assertTrue(condition: $this->passes(eventData: ['n' => 1], filters: [['exact' => ['n' => 1]]]));
		$this->assertFalse(condition: $this->passes(eventData: ['n' => '1'], filters: [['exact' => ['n' => 1]]]));
		$this->assertFalse(condition: $this->passes(eventData: [], filters: [['exact' => ['n' => 0]]]));
	}//end testExactIsIdentical()

	/**
	 * A missing field is an empty string for prefix and suffix: only an empty wanted value matches it.
	 *
	 * @return void
	 */
	public function testAMissingFieldIsAnEmptyStringForPrefixAndSuffix(): void {
		$this->assertTrue(condition: $this->passes(eventData: [], filters: [['prefix' => ['t' => '']]]));
		$this->assertFalse(condition: $this->passes(eventData: [], filters: [['prefix' => ['t' => 'x']]]));
		$this->assertTrue(condition: $this->passes(eventData: [], filters: [['suffix' => ['t' => '']]]));
		$this->assertFalse(condition: $this->passes(eventData: [], filters: [['suffix' => ['t' => 'x']]]));
	}//end testAMissingFieldIsAnEmptyStringForPrefixAndSuffix()

	/**
	 * Every filter and every field must hold; an unknown dialect holds.
	 *
	 * @return void
	 */
	public function testEveryFieldAndFilterMustHold(): void {
		$event = ['type' => 'nl.x.created', 'id' => 'a-1'];
		$both = [['prefix' => ['type' => 'nl.'], 'suffix' => ['id' => '-1']], ['unknown' => 'x']];
		$this->assertTrue(condition: $this->passes(eventData: $event, filters: $both));
		$this->assertFalse(condition: $this->passes(eventData: $event, filters: [['prefix' => ['type' => 'nl.', 'id' => 'b']]]));
		$this->assertFalse(condition: $this->passes(eventData: $event, filters: [['prefix' => ['type' => 'nl.']], ['suffix' => ['id' => '-2']]]));
	}//end testEveryFieldAndFilterMustHold()
}//end class
