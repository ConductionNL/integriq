<?php

/**
 * Unit tests for the cursor over the tokens of a GraphQL document.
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

use OCA\Integriq\Service\Endpoint\GraphqlTokenStream;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Peeking, taking, requiring and skipping tokens.
 */
#[CoversClass(GraphqlTokenStream::class)]
class GraphqlTokenStreamTest extends TestCase {

	/**
	 * Peek looks without taking; next takes; both give null at the end and next stays there.
	 *
	 * @return void
	 */
	public function testPeekNextAndSkip(): void {
		$stream = new GraphqlTokenStream(tokens: [['name', 'a'], ['name', 'b'], ['name', 'c']]);

		$this->assertSame(['name', 'a'], $stream->peek());
		$this->assertSame(['name', 'a'], $stream->peek());
		$this->assertSame(['name', 'a'], $stream->next());
		$stream->skip();
		$this->assertSame(['name', 'c'], $stream->next());
		$this->assertNull($stream->peek());
		$this->assertNull($stream->next());
		$this->assertNull($stream->next());
	}

	/**
	 * Expect takes the matching token and refuses any other, including the end.
	 *
	 * @return void
	 */
	public function testExpect(): void {
		$stream = new GraphqlTokenStream(tokens: [['punct', '{'], ['name', '{']]);
		$stream->expect(kind: 'punct', value: '{');

		try {
			$stream->expect(kind: 'punct', value: '{');
			$this->fail('A name "{" was taken as the punctuator "{".');
		} catch (UnexpectedValueException $e) {
			$this->assertSame('The GraphQL document is malformed: expected "{".', $e->getMessage());
		}

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('expected "}"');
		$stream->expect(kind: 'punct', value: '}');
	}

	/**
	 * ExpectName returns the name.
	 *
	 * @return void
	 */
	public function testExpectNameReturnsTheName(): void {
		$stream = new GraphqlTokenStream(tokens: [['name', 'zaak'], ['punct', '}']]);

		$this->assertSame('zaak', $stream->expectName());
		$this->assertSame(['punct', '}'], $stream->peek());
	}

	/**
	 * ExpectName refuses a token of another kind.
	 *
	 * @return void
	 */
	public function testExpectNameRefusesAnotherKind(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('expected a name');

		(new GraphqlTokenStream(tokens: [['number', '1']]))->expectName();
	}

	/**
	 * ExpectName refuses the end of the document.
	 *
	 * @return void
	 */
	public function testExpectNameRefusesTheEnd(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('expected a name');

		(new GraphqlTokenStream(tokens: []))->expectName();
	}

	/**
	 * A nested balanced group is skipped up to and including its close, and no further.
	 *
	 * @return void
	 */
	public function testSkipBalancedSkipsANestedGroup(): void {
		$stream = new GraphqlTokenStream(
			tokens: [
				['punct', '('],
				['name', 'a'],
				['punct', '('],
				['punct', ')'],
				['punct', '['],
				['punct', ')'],
				['name', 'after'],
			]
		);

		$stream->skipBalanced(open: '(', close: ')');

		$this->assertSame(['name', 'after'], $stream->next());
	}

	/**
	 * A group that does not close is refused, naming its opener.
	 *
	 * @return void
	 */
	public function testSkipBalancedRefusesAnOpenGroup(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('The GraphQL document ends inside "(".');

		(new GraphqlTokenStream(tokens: [['punct', '('], ['punct', '('], ['punct', ')']]))
			->skipBalanced(open: '(', close: ')');
	}

	/**
	 * SkipArguments skips a following argument list and leaves anything else alone.
	 *
	 * @return void
	 */
	public function testSkipArguments(): void {
		$stream = new GraphqlTokenStream(
			tokens: [['punct', '('], ['name', 'id'], ['punct', ':'], ['number', '1'], ['punct', ')'], ['punct', '{']]
		);

		$stream->skipArguments();
		$this->assertSame(['punct', '{'], $stream->peek());

		$stream->skipArguments();
		$this->assertSame(['punct', '{'], $stream->peek());
	}

	/**
	 * Directives with and without arguments are skipped; the selection after them is not.
	 *
	 * @return void
	 */
	public function testDirectivesAreSkipped(): void {
		$stream = new GraphqlTokenStream(
			tokens: [
				['punct', '@'],
				['name', 'include'],
				['punct', '('],
				['name', 'if'],
				['punct', ':'],
				['punct', '$'],
				['name', 'x'],
				['punct', ')'],
				['punct', '@'],
				['name', 'cached'],
				['punct', '{'],
			]
		);

		$stream->directives();

		$this->assertSame(['punct', '{'], $stream->peek());
	}

	/**
	 * Without a directive nothing is taken.
	 *
	 * @return void
	 */
	public function testNoDirectivesTakesNothing(): void {
		$stream = new GraphqlTokenStream(tokens: [['name', '@']]);

		$stream->directives();

		$this->assertSame(['name', '@'], $stream->peek());
	}

	/**
	 * A directive without a name is refused.
	 *
	 * @return void
	 */
	public function testADirectiveWithoutANameIsRefused(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('expected a name');

		(new GraphqlTokenStream(tokens: [['punct', '@'], ['punct', '(']]))->directives();
	}
}//end class
