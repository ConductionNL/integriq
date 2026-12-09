<?php

/**
 * Unit tests for choosing and measuring the operation of a GraphQL document.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Endpoint
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-gateway-graphql-and-streaming-protocols/specs/endpoint-runtime/spec.md#requirement-a-graphql-api-is-proxied-with-operation-aware-policies-req-gqlp-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Endpoint;

use OCA\Integriq\Service\Endpoint\GraphqlOperation;
use OCA\Integriq\Service\Endpoint\GraphqlOperationMeasure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Operation choice, depth through fields, inline fragments and spreads, and
 * root fields, from parsed definitions.
 */
#[CoversClass(GraphqlOperationMeasure::class)]
#[UsesClass(GraphqlOperation::class)]
class GraphqlOperationMeasureTest extends TestCase {

	/**
	 * A field selection.
	 *
	 * @param string                     $name       The field name.
	 * @param list<array<string, mixed>> $selections Its selections.
	 *
	 * @return array<string, mixed>
	 */
	private static function field(string $name, array $selections=[]): array {
		return ['kind' => 'field', 'name' => $name, 'selections' => $selections];
	}

	/**
	 * An inline fragment.
	 *
	 * @param list<array<string, mixed>> $selections Its selections.
	 *
	 * @return array<string, mixed>
	 */
	private static function inline(array $selections): array {
		return ['kind' => 'inline', 'selections' => $selections];
	}

	/**
	 * A fragment spread.
	 *
	 * @param string $name The fragment name.
	 *
	 * @return array<string, mixed>
	 */
	private static function spread(string $name): array {
		return ['kind' => 'spread', 'name' => $name];
	}

	/**
	 * An operation definition.
	 *
	 * @param string                     $type       The operation type.
	 * @param string|null                $name       The operation name.
	 * @param list<array<string, mixed>> $selections Its selections.
	 *
	 * @return array<string, mixed>
	 */
	private static function operation(string $type, ?string $name, array $selections): array {
		return ['type' => $type, 'name' => $name, 'selections' => $selections];
	}

	/**
	 * The single operation is chosen without a name, and measured.
	 *
	 * @return void
	 */
	public function testTheSingleOperationIsMeasured(): void {
		$result = (new GraphqlOperationMeasure())->measure(
			operations: [
				self::operation(
					type: 'query',
					name: null,
					selections: [
						self::field(name: 'a', selections: [self::field(name: 'b', selections: [self::field(name: 'c')])]),
						self::field(name: 'd'),
						self::field(name: 'a'),
					]
				),
			],
			fragments: [],
			operationName: null
		);

		$this->assertSame('query', $result->type);
		$this->assertNull($result->name);
		$this->assertSame(3, $result->depth);
		$this->assertSame(['a', 'd'], $result->rootFields);
	}

	/**
	 * An empty operationName counts as none.
	 *
	 * @return void
	 */
	public function testAnEmptyOperationNameCountsAsNone(): void {
		$result = (new GraphqlOperationMeasure())->measure(
			operations: [self::operation(type: 'mutation', name: 'M', selections: [self::field(name: 'x')])],
			fragments: [],
			operationName: ''
		);

		$this->assertSame('mutation', $result->type);
		$this->assertSame('M', $result->name);
		$this->assertSame(1, $result->depth);
		$this->assertSame(['x'], $result->rootFields);
	}

	/**
	 * The operation named in operationName is chosen among several.
	 *
	 * @return void
	 */
	public function testTheNamedOperationIsChosen(): void {
		$result = (new GraphqlOperationMeasure())->measure(
			operations: [
				self::operation(type: 'query', name: 'First', selections: [self::field(name: 'one')]),
				self::operation(type: 'subscription', name: 'Second', selections: [self::field(name: 'two')]),
			],
			fragments: [],
			operationName: 'Second'
		);

		$this->assertSame('subscription', $result->type);
		$this->assertSame('Second', $result->name);
		$this->assertSame(['two'], $result->rootFields);
	}

	/**
	 * Inline fragments and spreads add no depth themselves; their root fields count at the root.
	 *
	 * @return void
	 */
	public function testFragmentsAreExpanded(): void {
		$fragments = [
			'Outer' => [self::field(name: 'fromOuter'), self::spread(name: 'Inner')],
			'Inner' => [self::field(name: 'deep', selections: [self::field(name: 'deeper', selections: [self::field(name: 'deepest')])])],
		];

		$result = (new GraphqlOperationMeasure())->measure(
			operations: [
				self::operation(
					type: 'query',
					name: 'Q',
					selections: [
						self::inline(selections: [self::field(name: 'inInline'), self::spread(name: 'Inner')]),
						self::spread(name: 'Outer'),
						self::field(name: 'plain', selections: [self::spread(name: 'Inner')]),
					]
				),
			],
			fragments: $fragments,
			operationName: 'Q'
		);

		$this->assertSame(4, $result->depth);
		$this->assertSame(['inInline', 'deep', 'fromOuter', 'plain'], $result->rootFields);
	}

	/**
	 * The same fragment spread twice side by side is not a cycle.
	 *
	 * @return void
	 */
	public function testAFragmentSpreadTwiceIsNotACycle(): void {
		$result = (new GraphqlOperationMeasure())->measure(
			operations: [self::operation(type: 'query', name: null, selections: [self::spread(name: 'F'), self::spread(name: 'F')])],
			fragments: ['F' => [self::field(name: 'f')]],
			operationName: null
		);

		$this->assertSame(1, $result->depth);
		$this->assertSame(['f'], $result->rootFields);
	}

	/**
	 * A document without operations is refused.
	 *
	 * @return void
	 */
	public function testNoOperationIsRefused(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('holds no operation.');

		(new GraphqlOperationMeasure())->measure(operations: [], fragments: [], operationName: 'Q');
	}

	/**
	 * Several operations without a name are refused.
	 *
	 * @return void
	 */
	public function testSeveralOperationsWithoutANameAreRefused(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('several operations');

		(new GraphqlOperationMeasure())->measure(
			operations: [
				self::operation(type: 'query', name: 'A', selections: []),
				self::operation(type: 'query', name: 'B', selections: []),
			],
			fragments: [],
			operationName: null
		);
	}

	/**
	 * An operationName that matches no operation is refused.
	 *
	 * @return void
	 */
	public function testAnUnknownOperationNameIsRefused(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('holds no operation named "C".');

		(new GraphqlOperationMeasure())->measure(
			operations: [self::operation(type: 'query', name: 'A', selections: [])],
			fragments: [],
			operationName: 'C'
		);
	}

	/**
	 * A spread of an undefined fragment is refused.
	 *
	 * @return void
	 */
	public function testAnUndefinedFragmentIsRefused(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('The fragment "Missing" is not defined.');

		(new GraphqlOperationMeasure())->measure(
			operations: [self::operation(type: 'query', name: null, selections: [self::spread(name: 'Missing')])],
			fragments: [],
			operationName: null
		);
	}

	/**
	 * A fragment that spreads itself through another is refused.
	 *
	 * @return void
	 */
	public function testACyclicFragmentIsRefused(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('The fragment "A" spreads itself.');

		(new GraphqlOperationMeasure())->measure(
			operations: [self::operation(type: 'query', name: null, selections: [self::field(name: 'x', selections: [self::spread(name: 'A')])])],
			fragments: [
				'A' => [self::field(name: 'a', selections: [self::spread(name: 'B')])],
				'B' => [self::spread(name: 'A')],
			],
			operationName: null
		);
	}

	/**
	 * A cycle reached only through root fields is refused too.
	 *
	 * @return void
	 */
	public function testACyclicFragmentAtTheRootIsRefused(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('spreads itself');

		(new GraphqlOperationMeasure())->measure(
			operations: [self::operation(type: 'query', name: null, selections: [self::spread(name: 'A')])],
			fragments: ['A' => [self::spread(name: 'A')]],
			operationName: null
		);
	}
}//end class
