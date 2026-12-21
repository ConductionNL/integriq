<?php

/**
 * The scalar leaf of an Atlassian Document Format tree as text.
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
 * What AdfToText and AdfToMarkdown both draw for a node that is no element.
 *
 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
final class AdfScalar {

	/**
	 * A string or other scalar as text; null and anything else as ''.
	 *
	 * @param mixed $node The value.
	 *
	 * @return string The text.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function text(mixed $node): string {
		if (is_scalar($node) === true) {
			return (string)$node;
		}

		return '';
	}//end text()
}//end class
