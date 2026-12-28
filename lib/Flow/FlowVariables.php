<?php

/**
 * Integriq Flow Variables.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Renders a flow step's template variables against one item, for a step that
 * hands them to something that merges them over values of its own (the source
 * webhook registration merges them over the source's `webhook.variables`).
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#scenario-the-caller-supplies-the-projects
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

/**
 * Per-item rendering of a step's template variables.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) FlowTemplate::renderValue() is the shared, pure item renderer every node uses.
 *
 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#scenario-the-caller-supplies-the-projects
 */
final class FlowVariables {

	/**
	 * Render a step's template variables against one item.
	 *
	 * Each value renders as `FlowTemplate::renderValue` does, so a whole
	 * placeholder such as `{{ settings.projects }}` hands over the list itself.
	 * Like a reference, the item may be named as `json` too. A variable that
	 * resolves to nothing (null) is left out, so a value the caller merges these
	 * over stays.
	 *
	 * @param array $variables The authored variables.
	 * @param array $json      The current item's record.
	 *
	 * @return array<array-key, mixed> The rendered variables, without the null ones.
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#scenario-the-caller-supplies-the-projects
	 */
	public static function render(array $variables, array $json): array {
		// The cast only narrows the type: renderValue returns an array for an array input.
		$rendered = (array) FlowTemplate::renderValue(value: $variables, json: ($json + ['json' => $json]));

		return array_filter(array: $rendered, callback: static fn (mixed $value): bool => $value !== null);
	}//end render()
}//end class
