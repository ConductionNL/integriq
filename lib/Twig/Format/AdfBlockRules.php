<?php

/**
 * The block rules of the Atlassian Document Format that Jira enforces.
 *
 * @category Twig
 * @package  OCA\Integriq\Twig\Format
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

namespace OCA\Integriq\Twig\Format;

/**
 * The block rules of Jira's ADF schema: a list item starts with a paragraph, and a quote holds only
 * the blocks it allows, any other block written as a paragraph with its text.
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
final class AdfBlockRules {

	/**
	 * The block nodes Jira's ADF schema allows inside a blockquote.
	 */
	private const QUOTE_BLOCKS = ['paragraph', 'bulletList', 'orderedList', 'codeBlock', 'mediaGroup', 'mediaSingle'];

	/**
	 * A list item's blocks, led by a paragraph as ADF requires: an empty one when the item has no text of its own.
	 *
	 * @param array<int,array<string,mixed>> $blocks The item's blocks.
	 *
	 * @return array<int,array<string,mixed>> The blocks, starting with a paragraph.
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function listItem(array $blocks): array {
		if (($blocks[0]['type'] ?? null) === 'paragraph') {
			return $blocks;
		}

		return [['type' => 'paragraph', 'content' => []], ...$blocks];
	}//end listItem()

	/**
	 * A quote's blocks as ADF allows them there.
	 *
	 * @param array<int,array<string,mixed>> $blocks The quoted blocks.
	 *
	 * @return array<int,array<string,mixed>> The blocks, each allowed or written as a paragraph.
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function quoted(array $blocks): array {
		return array_map(self::allowed(...), $blocks);
	}//end quoted()

	/**
	 * A block as ADF allows it inside a quote: kept when allowed, otherwise written as a paragraph.
	 *
	 * @param array<string,mixed> $block The block.
	 *
	 * @return array<string,mixed> The block, or a paragraph that carries its text.
	 */
	private static function allowed(array $block): array {
		if (in_array($block['type'], self::QUOTE_BLOCKS, true) === true) {
			return $block;
		}

		return match ($block['type']) {
			'rule' => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '---']]],
			'table' => ['type' => 'paragraph', 'content' => self::tableText(table: $block)],
			default => ['type' => 'paragraph', 'content' => self::inlineOf(block: $block)],
		};
	}//end allowed()

	/**
	 * A table's text as inline nodes: cells separated by ` | `, rows by a line break.
	 *
	 * @param array<string,mixed> $table The table.
	 *
	 * @return array<int,array<string,mixed>> The inline nodes.
	 */
	private static function tableText(array $table): array {
		$rows = [];
		foreach ($table['content'] as $row) {
			$cells  = array_map(static fn (array $cell): array => self::inlineOf(block: $cell), $row['content']);
			$rows[] = self::joined(parts: $cells, separator: ['type' => 'text', 'text' => ' | ']);
		}

		return self::joined(parts: $rows, separator: ['type' => 'hardBreak']);
	}//end tableText()

	/**
	 * Lists of inline nodes as one list, with a separator node between each two.
	 *
	 * @param array<int,array<int,array<string,mixed>>> $parts     The lists of nodes.
	 * @param array<string,mixed>                       $separator The node between two lists.
	 *
	 * @return array<int,array<string,mixed>> The joined nodes.
	 */
	private static function joined(array $parts, array $separator): array {
		$nodes = [];
		foreach (array_values($parts) as $index => $part) {
			if ($index > 0) {
				$nodes[] = $separator;
			}

			$nodes = array_merge($nodes, $part);
		}

		return $nodes;
	}//end tableText()

	/**
	 * The inline nodes of a block: its own when it holds inline content, else those of its child blocks.
	 *
	 * @param array<string,mixed> $block The block.
	 *
	 * @return array<int,array<string,mixed>> The inline nodes.
	 */
	private static function inlineOf(array $block): array {
		$nodes = [];
		foreach (($block['content'] ?? []) as $child) {
			if (isset($child['content']) === true) {
				$nodes = array_merge($nodes, self::inlineOf(block: $child));
				continue;
			}

			$nodes[] = $child;
		}

		return $nodes;
	}//end inlineOf()
}//end class
