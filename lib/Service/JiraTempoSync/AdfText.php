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

use OCA\Integriq\Twig\Format\AdfToText;

/**
 * A port of jira-migration `importer/transform.py` `adf_to_text()` / `adf_plain()`.
 *
 * The flattening is the mapping converter's ({@see AdfToText}), so the sync and
 * a flow mapping write the same text from one implementation.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
 */
final class AdfText {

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
		return (new AdfToText())->convert(value: $node);
	}//end plain()
}//end class
