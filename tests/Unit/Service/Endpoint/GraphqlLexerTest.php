<?php

/**
 * Unit tests for splitting a GraphQL document into tokens.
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

use OCA\Integriq\Service\Endpoint\GraphqlLexer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Tokens of names, numbers, punctuators, spreads and strings, and the
 * documents the lexer refuses.
 */
#[CoversClass(GraphqlLexer::class)]
class GraphqlLexerTest extends TestCase {

	/**
	 * Names, punctuators and spreads come out in order; whitespace, commas and comments do not.
	 *
	 * @return void
	 */
	public function testNamesPunctuatorsAndSpreads(): void {
		$tokens = (new GraphqlLexer())->tokenize(
			source: "query Q(\$a: [Int!]!) @dir {\n  # a comment, ignored\n  a, b | ...F & = }"
		);

		$this->assertSame(
			[
				['name', 'query'],
				['name', 'Q'],
				['punct', '('],
				['punct', '$'],
				['name', 'a'],
				['punct', ':'],
				['punct', '['],
				['name', 'Int'],
				['punct', '!'],
				['punct', ']'],
				['punct', '!'],
				['punct', ')'],
				['punct', '@'],
				['name', 'dir'],
				['punct', '{'],
				['name', 'a'],
				['name', 'b'],
				['punct', '|'],
				['punct', '...'],
				['name', 'F'],
				['punct', '&'],
				['punct', '='],
				['punct', '}'],
			],
			$tokens
		);
	}

	/**
	 * A leading byte order mark is skipped.
	 *
	 * @return void
	 */
	public function testAByteOrderMarkIsSkipped(): void {
		$this->assertSame([['name', '_x9']], (new GraphqlLexer())->tokenize(source: "\xEF\xBB\xBF_x9"));
	}

	/**
	 * An empty or ignorable-only document has no tokens.
	 *
	 * @return void
	 */
	public function testAnEmptyDocumentHasNoTokens(): void {
		$lexer = new GraphqlLexer();
		$this->assertSame([], $lexer->tokenize(source: ''));
		$this->assertSame([], $lexer->tokenize(source: " ,\t\r\n# only a comment"));
	}

	/**
	 * Numbers of every shape.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function numbers(): array {
		return [
			'zero'           => ['0'],
			'int'            => ['42'],
			'negative'       => ['-7'],
			'float'          => ['3.14'],
			'exponent'       => ['1e10'],
			'signed exp'     => ['-2.5E-3'],
			'positive exp'   => ['6e+2'],
		];
	}

	/**
	 * A number is one token with its whole text.
	 *
	 * @param string $number The number.
	 *
	 * @return void
	 */
	#[DataProvider('numbers')]
	public function testANumberIsOneToken(string $number): void {
		$this->assertSame(
			[['name', 'f'], ['punct', ':'], ['number', $number], ['punct', ')']],
			(new GraphqlLexer())->tokenize(source: 'f:' . $number . ')')
		);
	}

	/**
	 * Strings of every shape become one empty string token, brackets inside them included.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function strings(): array {
		return [
			'empty'                => ['""'],
			'plain'                => ['"a { b } ( c"'],
			'escaped quote'        => ['"say \"hi\" }"'],
			'escaped backslash'    => ['"a\\\\"'],
			'block'                => ["\"\"\"multi\nline { \"quoted\" }\"\"\""],
			'block escaped quotes' => ['"""a \\""" still inside"""'],
			'empty block'          => ['""""""'],
		];
	}

	/**
	 * A string is one empty string token and lexing continues after it.
	 *
	 * @param string $string The string literal.
	 *
	 * @return void
	 */
	#[DataProvider('strings')]
	public function testAStringIsOneEmptyToken(string $string): void {
		$this->assertSame(
			[['punct', '('], ['string', ''], ['name', 'after']],
			(new GraphqlLexer())->tokenize(source: '(' . $string . ' after')
		);
	}

	/**
	 * Documents the grammar does not allow, with the reason given.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function malformed(): array {
		return [
			'lone dot'              => ['a . b', 'lone "."'],
			'double dot'            => ['..a', 'lone "."'],
			'dot at end'            => ['a..', 'lone "."'],
			'bad character'         => ['a % b', 'character the grammar does not allow'],
			'lone minus'            => ['-', 'character the grammar does not allow'],
			'minus before name'     => ['-x', 'character the grammar does not allow'],
			'unclosed string'       => ['"abc', 'string that does not close'],
			'string over a newline' => ["\"abc\ndef\"", 'string that does not close'],
			'string over a return'  => ["\"abc\rdef\"", 'string that does not close'],
			'escape at the end'     => ['"abc\\', 'string that does not close'],
			'unclosed block'        => ['"""abc ""', 'block string that does not close'],
			'block escaped close'   => ['"""abc \\"""', 'block string that does not close'],
		];
	}

	/**
	 * The lexer refuses a document the grammar does not allow.
	 *
	 * @param string $source  The document.
	 * @param string $message Part of the expected message.
	 *
	 * @return void
	 */
	#[DataProvider('malformed')]
	public function testAMalformedDocumentIsRefused(string $source, string $message): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage($message);

		(new GraphqlLexer())->tokenize(source: $source);
	}
}//end class
