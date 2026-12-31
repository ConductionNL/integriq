<?php

/**
 * The inline Markdown reader, checked on its own.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Twig\Format
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Twig\Format;

use OCA\Integriq\Twig\Format\MarkdownInline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Emphasis, code and links become marked text; anything that does not close stays literal.
 *
 * @covers \OCA\Integriq\Twig\Format\MarkdownInline
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
class MarkdownInlineTest extends TestCase {

	/**
	 * Text and its marks, as the reader gives them.
	 *
	 * @return array<string, array{string, array<int, array<string, mixed>>}>
	 */
	public static function readings(): array {
		$link = static fn (string $href): array => ['type' => 'link', 'attrs' => ['href' => $href]];

		return [
			'plain text'                  => ['plain', [['type' => 'text', 'text' => 'plain']]],
			'strong'                      => ['**bold**', [['type' => 'text', 'text' => 'bold', 'marks' => [['type' => 'strong']]]]],
			'underscore emphasis'         => ['_a_', [['type' => 'text', 'text' => 'a', 'marks' => [['type' => 'em']]]]],
			'inline code'                 => ['`code`', [['type' => 'text', 'text' => 'code', 'marks' => [['type' => 'code']]]]],
			'a link'                      => ['[x](https://a.nl)', [['type' => 'text', 'text' => 'x', 'marks' => [$link('https://a.nl')]]]],
			'strong inside a link'        => [
				'[**b**](http://x.nl/(1))',
				[['type' => 'text', 'text' => 'b', 'marks' => [['type' => 'strong'], $link('http://x.nl/(1)')]]],
			],
			'a word in underscores'       => ['snake_case_word', [['type' => 'text', 'text' => 'snake_case_word']]],
			'an unclosed delimiter'       => ['**open', [['type' => 'text', 'text' => '**open']]],
			'a space after the opener'    => ['** no**', [['type' => 'text', 'text' => '** no**']]],
			'lone stars between spaces'   => ['a * b * c', [['type' => 'text', 'text' => 'a * b * c']]],
			'empty code'                  => ['``', [['type' => 'text', 'text' => '``']]],
			'a link that is not http'     => ['[x](ftp://a.nl)', [['type' => 'text', 'text' => '[x](ftp://a.nl)']]],
			'an escaped delimiter'        => ['\\*lit\\*', [['type' => 'text', 'text' => '*lit*']]],
		];
	}//end readings()

	/**
	 * Each input reads as the marked text listed for it.
	 *
	 * @param string                           $markdown The inline Markdown.
	 * @param array<int, array<string, mixed>> $expected The nodes it reads as.
	 *
	 * @return void
	 */
	#[DataProvider('readings')]
	public function testReadsInlineMarkdown(string $markdown, array $expected): void {
		$this->assertSame(expected: $expected, actual: (new MarkdownInline())->nodes(text: $markdown));
	}//end testReadsInlineMarkdown()

	/**
	 * Marked and plain stretches in one line stay in order and merge only when they carry the same marks.
	 *
	 * @return void
	 */
	public function testMixedLineKeepsItsOrder(): void {
		$nodes = (new MarkdownInline())->nodes(text: '*it* and ~~gone~~');

		$this->assertSame(
			expected: [
				['type' => 'text', 'text' => 'it', 'marks' => [['type' => 'em']]],
				['type' => 'text', 'text' => ' and '],
				['type' => 'text', 'text' => 'gone', 'marks' => [['type' => 'strike']]],
			],
			actual: $nodes
		);
	}//end testMixedLineKeepsItsOrder()
}//end class
