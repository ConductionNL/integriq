<?php

/**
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


declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Twig\Format;

use OCA\Integriq\Twig\Format\AdfBlockRules;
use PHPUnit\Framework\TestCase;

/**
 * The structure rules ADF puts on list items and quotes.
 *
 * @covers \OCA\Integriq\Twig\Format\AdfBlockRules
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
class AdfBlockRulesTest extends TestCase {

	/**
	 * A text node.
	 *
	 * @param string $text The text.
	 *
	 * @return array<string,string> The node.
	 */
	private static function text(string $text): array {
		return ['type' => 'text', 'text' => $text];
	}//end text()

	/**
	 * A list item that starts with a paragraph is kept as it is.
	 *
	 * @return void
	 */
	public function testAListItemThatStartsWithAParagraphIsKept(): void {
		$blocks = [['type' => 'paragraph', 'content' => [self::text(text: 'a')]], ['type' => 'bulletList', 'content' => []]];

		self::assertSame(expected: $blocks, actual: (new AdfBlockRules())->listItem(blocks: $blocks));
	}//end testAListItemThatStartsWithAParagraphIsKept()

	/**
	 * A list item that starts with anything else, or with nothing, gets an empty paragraph in front.
	 *
	 * @return void
	 */
	public function testAListItemWithoutALeadingParagraphGetsAnEmptyOne(): void {
		$rules  = new AdfBlockRules();
		$nested = [['type' => 'bulletList', 'content' => []]];
		$empty  = ['type' => 'paragraph', 'content' => []];

		self::assertSame(expected: [$empty, ...$nested], actual: $rules->listItem(blocks: $nested));
		self::assertSame(expected: [$empty], actual: $rules->listItem(blocks: []));
	}//end testAListItemWithoutALeadingParagraphGetsAnEmptyOne()

	/**
	 * Blocks a quote may hold pass through unchanged.
	 *
	 * @return void
	 */
	public function testQuotableBlocksPassThrough(): void {
		$blocks = [];
		foreach (['paragraph', 'bulletList', 'orderedList', 'codeBlock', 'mediaGroup', 'mediaSingle'] as $type) {
			$blocks[] = ['type' => $type, 'content' => [self::text(text: $type)]];
		}

		self::assertSame(expected: $blocks, actual: (new AdfBlockRules())->quoted(blocks: $blocks));
	}//end testQuotableBlocksPassThrough()

	/**
	 * A rule becomes a paragraph of three dashes.
	 *
	 * @return void
	 */
	public function testARuleBecomesDashes(): void {
		$quoted = (new AdfBlockRules())->quoted(blocks: [['type' => 'rule']]);

		self::assertSame(expected: [['type' => 'paragraph', 'content' => [self::text(text: '---')]]], actual: $quoted);
	}//end testARuleBecomesDashes()

	/**
	 * A table becomes one paragraph: cells joined by a pipe, rows by a hard break.
	 *
	 * @return void
	 */
	public function testATableBecomesOneParagraph(): void {
		$cell  = static fn (string $text): array => [
			'type'    => 'tableCell',
			'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
		];
		$row   = static fn (array ...$cells): array => ['type' => 'tableRow', 'content' => $cells];
		$table = ['type' => 'table', 'content' => [$row($cell('a'), $cell('b')), $row($cell('c'), $cell('d'))]];

		$quoted = (new AdfBlockRules())->quoted(blocks: [$table]);

		$expected = [
			self::text(text: 'a'),
			self::text(text: ' | '),
			self::text(text: 'b'),
			['type' => 'hardBreak'],
			self::text(text: 'c'),
			self::text(text: ' | '),
			self::text(text: 'd'),
		];
		self::assertSame(expected: [['type' => 'paragraph', 'content' => $expected]], actual: $quoted);
	}//end testATableBecomesOneParagraph()

	/**
	 * Any other block, such as a heading, becomes a paragraph of its inline text, nested content flattened.
	 *
	 * @return void
	 */
	public function testAnyOtherBlockBecomesAParagraphOfItsInlineText(): void {
		$heading = ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [self::text(text: 'Title')]];
		$panel   = ['type' => 'panel', 'content' => [['type' => 'paragraph', 'content' => [self::text(text: 'x'), self::text(text: 'y')]]]];

		$quoted = (new AdfBlockRules())->quoted(blocks: [$heading, $panel]);

		self::assertSame(
			expected: [
				['type' => 'paragraph', 'content' => [self::text(text: 'Title')]],
				['type' => 'paragraph', 'content' => [self::text(text: 'x'), self::text(text: 'y')]],
			],
			actual: $quoted
		);
	}//end testAnyOtherBlockBecomesAParagraphOfItsInlineText()
}//end class
