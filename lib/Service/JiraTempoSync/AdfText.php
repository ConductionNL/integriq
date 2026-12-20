<?php

/**
 * Atlassian Document Format as plain text, as the jira-migration importer flattens it.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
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

namespace OCA\Integriq\Service\JiraTempoSync;

/**
 * A port of jira-migration `importer/transform.py` `adf_to_text()` / `adf_plain()`.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
 */
final class AdfText {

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
	 * A document as trimmed plain text.
	 *
	 * @param mixed $node An ADF document, node or list of nodes.
	 *
	 * @return string The text.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function plain(mixed $node): string {
		return trim($this->text(node: $node, depth: 0));
	}//end plain()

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
			return $this->scalar(node: $node);
		}

		if (array_is_list($node) === true) {
			return $this->children(nodes: $node, depth: $depth);
		}

		return $this->leaf(node: $node) ?? $this->branch(node: $node, depth: $depth);
	}//end text()

	/**
	 * A string or other scalar as text; null and anything else as ''.
	 *
	 * @param mixed $node The value.
	 *
	 * @return string The text.
	 */
	private function scalar(mixed $node): string {
		if (is_scalar($node) === true) {
			return (string)$node;
		}

		return '';
	}//end scalar()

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
			'media' => '[media:' . (string)($attrs['id'] ?? $attrs['url'] ?? 'attachment') . ']',
			default => null,
		};
	}//end leaf()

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
