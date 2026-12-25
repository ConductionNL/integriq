<?php

/**
 * A Markdown pipe table as an Atlassian Document Format table.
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
 * A Markdown pipe table as an ADF table: the first row as header cells.
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
final class MarkdownTable {

	/**
	 * Builds the table parser.
	 *
	 * @param MarkdownInline $inline The inline parser for cell text.
	 */
	public function __construct(
		private readonly MarkdownInline $inline,
	) {
	}//end __construct()

	/**
	 * Whether a pipe table starts at a line: a row, then a separator row.
	 *
	 * @param array<int,string> $lines The lines.
	 * @param int               $pos   The line.
	 *
	 * @return bool True when it does.
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function starts(array $lines, int $pos): bool {
		return str_starts_with(trim($lines[$pos]), '|') === true
			&& isset($lines[$pos + 1]) === true
			&& preg_match('/^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)*\|?\s*$/', $lines[$pos + 1]) === 1;
	}//end isTable()

	/**
	 * A pipe table: the first row as header cells, the rest as cells.
	 *
	 * @param array<int,string> $lines The lines.
	 * @param int               $pos   The header row.
	 *
	 * @return array{0:array<string,mixed>,1:int} The table and the next position.
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function read(array $lines, int $pos): array {
		$rows = [$this->row(line: $lines[$pos], cell: 'tableHeader')];
		$next  = ($pos + 2);
		$count = count($lines);
		while ($next < $count && str_starts_with(trim($lines[$next]), '|') === true) {
			$rows[] = $this->row(line: $lines[$next], cell: 'tableCell');
			$next++;
		}

		return [['type' => 'table', 'content' => $rows], $next];
	}//end table()

	/**
	 * One table row; an escaped pipe stays in its cell.
	 *
	 * @param string $line The row.
	 * @param string $cell The cell type.
	 *
	 * @return array<string,mixed> The row.
	 */
	private function row(string $line, string $cell): array {
		$inner = (string)preg_replace('/^\s*\|(.*?)\|?\s*$/', '$1', $line);
		$cells = [];
		foreach ((array)preg_split('/(?<!\\\\)\|/', $inner) as $text) {
			$paragraph = ['type' => 'paragraph', 'content' => $this->inline->nodes(text: trim((string)$text))];
			$cells[]   = ['type' => $cell, 'content' => [$paragraph]];
		}

		return ['type' => 'tableRow', 'content' => $cells];
	}//end row()
}//end class
