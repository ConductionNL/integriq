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
	 * A document as trimmed plain text.
	 *
	 * @param mixed $node An ADF document, node or list of nodes.
	 *
	 * @return string The text.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public static function plain(mixed $node): string {
		return trim(self::text(node: $node, depth: 0));
	}//end plain()

	/**
	 * One node as text.
	 *
	 * @param mixed $node  The node.
	 * @param int   $depth The list depth.
	 *
	 * @return string The text.
	 */
	private static function text(mixed $node, int $depth): string {
		if ($node === null) {
			return '';
		}

		if (is_string($node) === true) {
			return $node;
		}

		if (is_array($node) === true && array_is_list($node) === true) {
			return self::children(nodes: $node, depth: $depth);
		}

		if (is_array($node) === false) {
			if (is_scalar($node) === true) {
				return (string)$node;
			}

			return '';
		}

		$type  = (string)($node['type'] ?? '');
		$inner = $depth;
		if ($type === 'bulletList' || $type === 'orderedList') {
			$inner = ($depth + 1);
		}

		$kids = self::children(nodes: (array)($node['content'] ?? []), depth: $inner);

		return self::render(type: $type, node: $node, kids: $kids, depth: $depth);
	}//end text()

	/**
	 * Nodes as text, concatenated.
	 *
	 * @param array<mixed> $nodes The nodes.
	 * @param int          $depth The list depth.
	 *
	 * @return string The text.
	 */
	private static function children(array $nodes, int $depth): string {
		$out = '';
		foreach ($nodes as $child) {
			$out .= self::text(node: $child, depth: $depth);
		}

		return $out;
	}//end children()

	/**
	 * A node of a known type as text.
	 *
	 * @param string              $type  The node type.
	 * @param array<string,mixed> $node  The node.
	 * @param string              $kids  Its children as text.
	 * @param int                 $depth The list depth.
	 *
	 * @return string The text.
	 */
	private static function render(string $type, array $node, string $kids, int $depth): string {
		$attrs = (array)($node['attrs'] ?? []);

		return match (true) {
			$type === 'text' => (string)($node['text'] ?? ''),
			$type === 'hardBreak' => "\n",
			$type === 'mention' => '@' . ltrim((string)($attrs['text'] ?? ''), '@'),
			$type === 'emoji' => (string)($attrs['shortName'] ?? ''),
			in_array($type, self::LINE_NODES, true) => $kids . "\n",
			$type === 'listItem' => str_repeat('  ', max($depth - 1, 0)) . '- ' . $kids,
			$type === 'codeBlock' => "```\n" . $kids . "```\n",
			$type === 'blockquote' => '> ' . $kids,
			$type === 'rule' => "---\n",
			$type === 'inlineCard' || $type === 'blockCard' => (string)($attrs['url'] ?? ''),
			$type === 'media' => '[media:' . (string)($attrs['id'] ?? $attrs['url'] ?? 'attachment') . ']',
			$type === 'tableRow' => rtrim($kids, ' |') . "\n",
			$type === 'tableCell' || $type === 'tableHeader' => trim($kids) . ' | ',
			default => $kids,
		};
	}//end render()
}//end class
