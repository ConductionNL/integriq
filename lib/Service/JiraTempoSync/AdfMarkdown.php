<?php

/**
 * Atlassian Document Format as Markdown, as the importer renders a case description.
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

use OCA\Integriq\Twig\Format\AdfToMarkdown;

/**
 * The PHP port of the importer's `adf_md` (jira-migration `importer/transform.py`).
 *
 * Keeps what the plain flattening loses: bold, italics, inline code, strike,
 * links, headings, numbered lists, code block languages, quotes and tables. A
 * mention is `@name`; media become `[attachment: <name>]`, because the file
 * travels separately. Comments keep the plain flattening (AdfText).
 *
 * The rendering is the mapping converter's ({@see AdfToMarkdown}), so the sync
 * and a flow mapping write the same Markdown from one implementation.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
 */
final class AdfMarkdown {

	/**
	 * A document as Markdown, surplus blank lines removed.
	 *
	 * @param mixed $node An ADF document, node, list of nodes or string.
	 *
	 * @return string The Markdown.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function markdown(mixed $node): string {
		return (new AdfToMarkdown())->convert(value: $node);
	}//end markdown()
}//end class
