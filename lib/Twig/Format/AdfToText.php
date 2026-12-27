<?php

/**
 * The `adf` to `text` format converter.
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
 * Atlassian Document Format flattened to plain text: one line per paragraph or
 * heading, `- ` list items indented per level, fenced code, `> ` quotes and
 * `|`-separated table cells.
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
final class AdfToText implements FormatConverter {

	/**
	 * Node types whose text is their children followed by a newline.
	 */
	private const LINE_NODES = ['paragraph', 'heading'];

	/**
	 * Node types whose items render one list level deeper.
	 */
	private const LIST_NODES = ['bulletList', 'orderedList'];

	/**
	 * Node types that are one table cell.
	 */
	private const CELL_NODES = ['tableCell', 'tableHeader'];

	/**
	 * The format this converter reads.
	 *
	 * @return string The format name.
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function sourceFormat(): string {
		return 'adf';
	}//end sourceFormat()

	/**
	 * The format this converter writes.
	 *
	 * @return string The format name.
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function targetFormat(): string {
		return 'text';
	}//end targetFormat()

	/**
	 * A document as trimmed plain text.
	 *
	 * @param mixed $value An ADF document, node or list of nodes.
	 *
	 * @return string The text.
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function convert(mixed $value): string {
		return trim($this->text(node: $value, depth: 0));
	}//end convert()

	/**
	 * One node as text.
	 *
	 * @param mixed $node  The node.
	 * @param int   $depth The list depth.
	 *
	 * @return string The text.
	 */
	private function text(mixed $node, int $depth): string {
		if (is_array($node) === false) {
			return (new AdfScalar())->text(node: $node);
		}

		if (array_is_list($node) === true) {
			return $this->children(nodes: $node, depth: $depth);
		}

		return $this->leaf(node: $node) ?? $this->branch(node: $node, depth: $depth);
	}//end text()

	/**
	 * Nodes as text, concatenated.
	 *
	 * @param array<mixed> $nodes The nodes.
	 * @param int          $depth The list depth.
	 *
	 * @return string The text.
	 */
	private function children(array $nodes, int $depth): string {
		$out = '';
		foreach ($nodes as $child) {
			$out .= $this->text(node: $child, depth: $depth);
		}

		return $out;
	}//end children()

	/**
	 * A node whose text does not come from its children, or null for any other.
	 *
	 * @param array<string,mixed> $node The node.
	 *
	 * @return string|null The text, or null.
	 */
	private function leaf(array $node): string|null {
		$attrs = (array)($node['attrs'] ?? []);

		return match ((string)($node['type'] ?? '')) {
			'text' => (string)($node['text'] ?? ''),
			'hardBreak' => "\n",
			'mention' => '@' . ltrim((string)($attrs['text'] ?? ''), '@'),
			'emoji' => (string)($attrs['shortName'] ?? ''),
			'rule' => "---\n",
			'inlineCard', 'blockCard' => (string)($attrs['url'] ?? ''),
			'media', 'mediaInline' => '[attachment: ' . $this->mediaName(attrs: $attrs) . ']',
			default => null,
		};
	}//end leaf()

	/**
	 * The name a media node shows: alt text, else id, else url.
	 *
	 * Jira writes the attachment's file name as the alt text, and the file is
	 * stored with its case under that name, so the reference names the stored
	 * file instead of a media id that only Jira can resolve.
	 *
	 * @param array<string,mixed> $attrs The media attributes.
	 *
	 * @return string The name.
	 */
	private function mediaName(array $attrs): string {
		foreach (['alt', 'id', 'url'] as $name) {
			if (empty($attrs[$name]) === false) {
				return (string)$attrs[$name];
			}
		}

		return 'attachment';
	}//end mediaName()

	/**
	 * A node drawn from its children; lists render their items one level deeper.
	 *
	 * @param array<string,mixed> $node  The node.
	 * @param int                 $depth The list depth.
	 *
	 * @return string The text.
	 */
	private function branch(array $node, int $depth): string {
		$type = (string)($node['type'] ?? '');
		$kids = $this->children(nodes: (array)($node['content'] ?? []), depth: $this->innerDepth(type: $type, depth: $depth));

		return match (true) {
			in_array($type, self::LINE_NODES, true) => $kids . "\n",
			$type === 'listItem' => str_repeat('  ', max($depth - 1, 0)) . '- ' . $kids,
			$type === 'codeBlock' => "```\n" . $kids . "```\n",
			$type === 'blockquote' => '> ' . $kids,
			$type === 'tableRow' => rtrim($kids, ' |') . "\n",
			in_array($type, self::CELL_NODES, true) => trim($kids) . ' | ',
			default => $kids,
		};
	}//end branch()

	/**
	 * The list depth of a node's children: one deeper inside a list.
	 *
	 * @param string $type  The node type.
	 * @param int    $depth The node's list depth.
	 *
	 * @return int The children's depth.
	 */
	private function innerDepth(string $type, int $depth): int {
		if (in_array($type, self::LIST_NODES, true) === true) {
			return ($depth + 1);
		}

		return $depth;
	}//end innerDepth()
}//end class
