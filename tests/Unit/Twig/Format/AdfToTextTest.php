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

use OCA\Integriq\Twig\Format\AdfToText;
use PHPUnit\Framework\TestCase;

/**
 * The adf to text converter.
 */
class AdfToTextTest extends TestCase {

	/**
	 * A document with a mention, a list, a table, media and code.
	 *
	 * @return array<string, mixed> The document.
	 */
	public static function document(): array {
		$paragraph = static fn (string $text): array => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];

		return [
			'type' => 'doc',
			'content' => [
				['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hallo '], ['type' => 'mention', 'attrs' => ['text' => '@Jan']]]],
				['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [$paragraph('een')]]]],
				[
					'type' => 'table',
					'content' => [
						[
							'type' => 'tableRow',
							'content' => [['type' => 'tableHeader', 'content' => [$paragraph('a')]], ['type' => 'tableCell', 'content' => [$paragraph('b')]]],
						],
					],
				],
				['type' => 'mediaSingle', 'content' => [['type' => 'media', 'attrs' => ['id' => 'm1']]]],
				['type' => 'codeBlock', 'content' => [['type' => 'text', 'text' => "x=1\n"]]],
			],
		];
	}//end document()

	/**
	 * The document flattens to plain lines.
	 *
	 * @return void
	 */
	public function testADocumentFlattens(): void {
		$this->assertSame(expected: "Hallo @Jan\n- een\na | b\n[attachment: m1]```\nx=1\n```", actual: (new AdfToText())->convert(value: self::document()));
	}//end testADocumentFlattens()

	/**
	 * Inline media name the attachment's file, the name it is stored under with its case.
	 *
	 * @return void
	 */
	public function testMediaNameTheStoredFile(): void {
		$document = [
			'type' => 'doc',
			'content' => [
				['type' => 'mediaSingle', 'content' => [['type' => 'media', 'attrs' => ['id' => '6e1f-uuid', 'alt' => 'screenshot.png']]]],
				[
					'type' => 'paragraph',
					'content' => [['type' => 'text', 'text' => 'zie '], ['type' => 'mediaInline', 'attrs' => ['id' => 'a2', 'alt' => 'offerte.pdf']]],
				],
			],
		];

		$this->assertSame(expected: "[attachment: screenshot.png]zie [attachment: offerte.pdf]", actual: (new AdfToText())->convert(value: $document));
	}//end testMediaNameTheStoredFile()

	/**
	 * A scalar passes through as text; nothing is empty.
	 *
	 * @return void
	 */
	public function testScalarsPassThrough(): void {
		$this->assertSame(expected: 'tekst', actual: (new AdfToText())->convert(value: ' tekst '));
		$this->assertSame(expected: '', actual: (new AdfToText())->convert(value: null));
		$this->assertSame(expected: ['adf', 'text'], actual: [(new AdfToText())->sourceFormat(), (new AdfToText())->targetFormat()]);
	}//end testScalarsPassThrough()
}//end class
