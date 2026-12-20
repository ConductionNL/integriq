<?php

/**
 * Tests for AdfMarkdown.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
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

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\AdfMarkdown;
use PHPUnit\Framework\TestCase;

/**
 * Descriptions render as the importer's `adf_md` renders them.
 */
class AdfMarkdownTest extends TestCase {

	/**
	 * Every node type the importer handles, against its own output
	 * (`fixtures/adf-markdown.json`, generated with `transform.adf_md`).
	 *
	 * @return void
	 */
	public function testMarkdownEqualsTheImporters(): void {
		$fixture = json_decode((string)file_get_contents(__DIR__ . '/fixtures/adf-markdown.json'), true);

		$this->assertSame(expected: $fixture['markdown'], actual: (new AdfMarkdown())->markdown(node: $fixture['doc']));
	}//end testMarkdownEqualsTheImporters()

	/**
	 * Nothing, a string and a scalar pass as the importer passes them.
	 *
	 * @return void
	 */
	public function testEmptyAndPlainValues(): void {
		$this->assertSame(expected: '', actual: (new AdfMarkdown())->markdown(node: null));
		$this->assertSame(expected: 'tekst', actual: (new AdfMarkdown())->markdown(node: ' tekst '));
		$this->assertSame(expected: '', actual: (new AdfMarkdown())->markdown(node: ['type' => 'table', 'content' => []]));
	}//end testEmptyAndPlainValues()
}//end class
