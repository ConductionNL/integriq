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

namespace OCA\Integriq\Tests\Unit\Twig\Format;

use OCA\Integriq\Twig\Format\AdfBlockRules;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * What an Atlassian document allows inside a list item and inside a quote.
 */
#[CoversClass(AdfBlockRules::class)]
class AdfBlockRulesTest extends TestCase {

	/**
	 * A list item that starts with a paragraph is left as it is.
	 *
	 * @return void
	 */
	public function testListItemKeepsABlockListThatStartsWithAParagraph(): void {
		$blocks = [['type' => 'paragraph', 'content' => []], ['type' => 'bulletList', 'content' => []]];

		$this->assertSame($blocks, (new AdfBlockRules())->listItem(blocks: $blocks));
	}//end testListItemKeepsABlockListThatStartsWithAParagraph()

	/**
	 * A list item that starts with anything else gets an empty paragraph put first.
	 *
	 * @return void
	 */
	public function testListItemGetsAnEmptyParagraphFirstWhenItDoesNotStartWithOne(): void {
		$list = ['type' => 'bulletList', 'content' => []];

		$this->assertSame(
			[['type' => 'paragraph', 'content' => []], $list],
			(new AdfBlockRules())->listItem(blocks: [$list])
		);
		$this->assertSame([['type' => 'paragraph', 'content' => []]], (new AdfBlockRules())->listItem(blocks: []));
	}//end testListItemGetsAnEmptyParagraphFirstWhenItDoesNotStartWithOne()

	/**
	 * The blocks a quote may hold pass through unchanged.
	 *
	 * @return void
	 */
	public function testQuotedKeepsTheBlocksAQuoteMayHold(): void {
		$blocks = [];
		foreach (['paragraph', 'bulletList', 'orderedList', 'codeBlock', 'mediaGroup', 'mediaSingle'] as $type) {
			$blocks[] = ['type' => $type, 'content' => [['type' => 'text', 'text' => $type]]];
		}

		$this->assertSame($blocks, (new AdfBlockRules())->quoted(blocks: $blocks));
	}//end testQuotedKeepsTheBlocksAQuoteMayHold()

	/**
	 * A rule becomes a paragraph of dashes.
	 *
	 * @return void
	 */
	public function testQuotedTurnsARuleIntoDashes(): void {
		$this->assertSame(
			[['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '---']]]],
			(new AdfBlockRules())->quoted(blocks: [['type' => 'rule']])
		);
	}//end testQuotedTurnsARuleIntoDashes()

	/**
	 * A table becomes one paragraph: cells joined by a bar, rows by a hard break.
	 *
	 * @return void
	 */
	public function testQuotedFlattensATableToJoinedText(): void {
		$cell = static fn (string $text): array => [
			'type' => 'tableCell',
			'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
		];
		$table = ['type' => 'table', 'content' => [
			['type' => 'tableRow', 'content' => [$cell('a'), $cell('b')]],
			['type' => 'tableRow', 'content' => [$cell('c'), $cell('d')]],
		]];

		$out = (new AdfBlockRules())->quoted(blocks: [$table]);

		$this->assertSame([[
			'type' => 'paragraph',
			'content' => [
				['type' => 'text', 'text' => 'a'],
				['type' => 'text', 'text' => ' | '],
				['type' => 'text', 'text' => 'b'],
				['type' => 'hardBreak'],
				['type' => 'text', 'text' => 'c'],
				['type' => 'text', 'text' => ' | '],
				['type' => 'text', 'text' => 'd'],
			],
		]], $out);
	}//end testQuotedFlattensATableToJoinedText()

	/**
	 * Any other block is flattened to a paragraph of its inline nodes, however deep they sit.
	 *
	 * @return void
	 */
	public function testQuotedFlattensAnyOtherBlockToItsInlineNodes(): void {
		$panel = ['type' => 'panel', 'content' => [
			['type' => 'heading', 'content' => [['type' => 'text', 'text' => 'Title']]],
			['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Body']]],
		]];

		$this->assertSame(
			[['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Title'], ['type' => 'text', 'text' => 'Body']]]],
			(new AdfBlockRules())->quoted(blocks: [$panel])
		);
		$this->assertSame(
			[['type' => 'paragraph', 'content' => []]],
			(new AdfBlockRules())->quoted(blocks: [['type' => 'panel']])
		);
	}//end testQuotedFlattensAnyOtherBlockToItsInlineNodes()
}//end class
