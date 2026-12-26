<?php

/**
 * Unit tests for FlowVariables.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#scenario-the-caller-supplies-the-projects
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\FlowVariables;
use PHPUnit\Framework\TestCase;

/**
 * FlowVariables renders a step's variables per item.
 */
class FlowVariablesTest extends TestCase {

	/**
	 * Variables keep the type of a whole placeholder, and one that resolves to nothing is left out.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#scenario-the-caller-supplies-the-projects
	 */
	public function testKeepsListsAndDropsWhatResolvesToNothing(): void {
		$variables = ['projects' => '{{ settings.projects }}', 'scope' => 'all', 'zone' => '{{ json.settings.timeZone }}'];

		$this->assertSame(
			expected: ['projects' => ['ALPHA', 'GO'], 'scope' => 'all', 'zone' => 'Europe/Amsterdam'],
			actual: FlowVariables::render(
				variables: $variables,
				json: ['settings' => ['projects' => ['ALPHA', 'GO'], 'timeZone' => 'Europe/Amsterdam']]
			)
		);
		$this->assertSame(
			expected: ['scope' => 'all'],
			actual: FlowVariables::render(variables: $variables, json: ['settings' => []])
		);
	}//end testKeepsListsAndDropsWhatResolvesToNothing()
}//end class
