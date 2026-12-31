<?php

/**
 * Unit tests: the mail HTML sanitizer reads URL schemes as the browser does (integriq#2106).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Mail
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-is-a-source-and-a-message-is-an-object-req-mail-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Mail;

use OCA\Integriq\Service\Mail\HtmlSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * HtmlSanitizer.
 */
class HtmlSanitizerTest extends TestCase {

	/**
	 * Script URLs, however they are spelled.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function scriptLinks(): array {
		return [
			'plain'                       => ['<a href="javascript:alert(1)">x</a>'],
			'mixed case'                  => ['<a href="JaVaScRiPt:alert(1)">x</a>'],
			'decimal entity'              => ['<a href="javascrip&#116;:alert(1)">x</a>'],
			'decimal entity, no semicolon' => ['<a href="javascrip&#116:alert(1)">x</a>'],
			'hex entity'                  => ['<a href="&#x6A;avascript:alert(1)">x</a>'],
			'named colon'                 => ['<a href="javascript&colon;alert(1)">x</a>'],
			'tab inside the scheme'       => ["<a href=\"java\tscript:alert(1)\">x</a>"],
			'encoded tab'                 => ['<a href="java&Tab;script:alert(1)">x</a>'],
			'leading control character'   => ["<a href=\"\x01javascript:alert(1)\">x</a>"],
			'single quotes'               => ["<a href='javascript:alert(1)'>x</a>"],
			'unquoted'                    => ['<a href=javascript:alert(1)>x</a>'],
			'vbscript'                    => ['<a href="vbscript:msgbox(1)">x</a>'],
			'data'                        => ['<img src="data:text/html;base64,PHNjcmlwdD4=">'],
			'form action'                 => ['<button formaction="javascript:alert(1)">x</button>'],
		];
	}//end scriptLinks()

	/**
	 * Every spelling of a script URL is neutralised.
	 *
	 * @param string $html The body.
	 *
	 * @return void
	 */
	#[DataProvider('scriptLinks')]
	public function testAScriptUrlIsNeutralised(string $html): void {
		$clean = (new HtmlSanitizer())->sanitize(html: $html);

		$this->assertStringContainsString(needle: '="#"', haystack: $clean);
		$this->assertStringNotContainsStringIgnoringCase(needle: 'alert', haystack: $clean);
	}//end testAScriptUrlIsNeutralised()

	/**
	 * Ordinary links, including ones that mention a scheme later on, are left alone.
	 *
	 * @return void
	 */
	public function testOrdinaryLinksSurvive(): void {
		$html = '<a href="https://example.nl/?q=javascript:x">a</a> <a href=\'mailto:info@example.nl\'>b</a> <img src="/x.png">';

		$this->assertSame(expected: $html, actual: (new HtmlSanitizer())->sanitize(html: $html));
	}//end testOrdinaryLinksSurvive()
}//end class
