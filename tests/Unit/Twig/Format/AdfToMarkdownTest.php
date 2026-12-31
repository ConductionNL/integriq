<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Twig\Format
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

namespace OCA\Integriq\Tests\Unit\Twig\Format;

use OCA\Integriq\Twig\Format\AdfToMarkdown;
use PHPUnit\Framework\TestCase;

/**
 * The adf to markdown converter.
 */
class AdfToMarkdownTest extends TestCase {

	/**
	 * Every node type it handles, against the fixture's expected Markdown.
	 *
	 * @return void
	 */
	public function testMarkdownEqualsTheFixture(): void {
		$fixture = json_decode((string)file_get_contents(__DIR__ . '/fixtures/adf-markdown.json'), true);

		$this->assertSame(expected: $fixture['markdown'], actual: (new AdfToMarkdown())->convert(value: $fixture['doc']));
	}//end testMarkdownEqualsTheFixture()

	/**
	 * Nothing, a string and an empty table.
	 *
	 * @return void
	 */
	public function testEmptyAndPlainValues(): void {
		$this->assertSame(expected: '', actual: (new AdfToMarkdown())->convert(value: null));
		$this->assertSame(expected: 'tekst', actual: (new AdfToMarkdown())->convert(value: ' tekst '));
		$this->assertSame(expected: '42', actual: (new AdfToMarkdown())->convert(value: 42));
		$this->assertSame(expected: '', actual: (new AdfToMarkdown())->convert(value: ['type' => 'table', 'content' => []]));
	}//end testEmptyAndPlainValues()

	/**
	 * It names its format pair.
	 *
	 * @return void
	 */
	public function testThePair(): void {
		$this->assertSame(expected: ['adf', 'markdown'], actual: [(new AdfToMarkdown())->sourceFormat(), (new AdfToMarkdown())->targetFormat()]);
	}//end testThePair()
}//end class
