<?php

/**
 * Mapping rules whose result is a list land as a list, run on OpenRegister's own mapping engine.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Twig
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

namespace OCA\Integriq\Tests\Unit\Twig;

use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\TestCase;

/**
 * A list-valued rule keeps its native type through the mapping engine instead of becoming a JSON string.
 *
 * @spec openspec/changes/mapping-structured-results/specs/flow-sync-steps/spec.md#scenario-a-split-lands-as-a-list
 */
final class MappingStructuredResultsTest extends TestCase {

	/**
	 * The mapping engine.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * Set up the engine.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this);
	}//end setUp()

	/**
	 * A mapping with the one rule, run on an input.
	 *
	 * @param string       $rule  The rule's expression.
	 * @param array<mixed> $input The input.
	 *
	 * @return mixed The rule's mapped value.
	 */
	private function rule(string $rule, array $input): mixed {
		$mapping = ['mapping' => ['value' => $rule], 'cast' => [], 'unset' => [], 'passThrough' => false];

		return $this->engine->executeMapping($mapping, $input)['value'];
	}//end rule()

	/**
	 * A text split lands as a list of chunks, not a JSON string.
	 *
	 * @return void
	 */
	public function testASplitLandsAsAList(): void {
		$chunks = $this->rule(rule: '{{ textChunks(body, 9) }}', input: ['body' => 'alpha beta gamma']);

		$this->assertIsArray(actual: $chunks);
		$this->assertGreaterThan(expected: 1, actual: count($chunks));
		$this->assertContainsOnly(type: 'string', haystack: $chunks);
	}//end testASplitLandsAsAList()

	/**
	 * A quantity split lands as numbers.
	 *
	 * @return void
	 */
	public function testAQuantitySplitLandsAsNumbers(): void {
		$parts = $this->rule(rule: '{{ splitQuantity(hours, 24) }}', input: ['hours' => 50]);

		$this->assertSame(expected: [16.67, 16.67, 16.66], actual: $parts);
	}//end testAQuantitySplitLandsAsNumbers()

	/**
	 * A filtered result is asked for with structured() and lands as the sorted list of numbers.
	 *
	 * @return void
	 */
	public function testAFilteredResultIsAskedForExplicitly(): void {
		$sorted = $this->rule(
			rule: '{{ structured(sortBy(items, "n", "number")|column("n")) }}',
			input: ['items' => [['n' => 3], ['n' => 1], ['n' => 2]]]
		);

		$this->assertSame(expected: [1, 2, 3], actual: $sorted);
	}//end testAFilteredResultIsAskedForExplicitly()
}//end class
