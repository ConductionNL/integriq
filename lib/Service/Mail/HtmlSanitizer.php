<?php

/**
 * Integriq HtmlSanitizer.
 *
 * A mail body is attacker-supplied text that later renders on a case page in
 * another app. This strips the parts that execute: script and style blocks,
 * event handler attributes, and `javascript:` targets.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Mail
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/mail-intake/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Mail;

/**
 * Removes executable constructs from an HTML mail body.
 *
 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-is-a-source-and-a-message-is-an-object-req-mail-001
 */
final class HtmlSanitizer {

	/**
	 * Elements whose content never survives, including the content itself.
	 *
	 * @var array<int,string>
	 */
	private const STRIPPED_ELEMENTS = ['script', 'style', 'iframe', 'object', 'embed', 'form'];

	/**
	 * Sanitize one HTML body.
	 *
	 * @param string $html The raw HTML body.
	 *
	 * @return string The sanitized body.
	 *
	 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-is-a-source-and-a-message-is-an-object-req-mail-001
	 */
	public static function sanitize(string $html): string {
		if (trim($html) === '') {
			return '';
		}

		$clean = $html;
		foreach (self::STRIPPED_ELEMENTS as $element) {
			$clean = (string)preg_replace(
				'#<' . $element . '\b[^>]*>.*?</' . $element . '\s*>#is',
				'',
				$clean
			);
			$clean = (string)preg_replace('#<' . $element . '\b[^>]*/?>#i', '', $clean);
		}

		// Event handler attributes, quoted and unquoted.
		$clean = (string)preg_replace('#\son[a-z]+\s*=\s*"[^"]*"#i', '', $clean);
		$clean = (string)preg_replace("#\son[a-z]+\s*=\s*'[^']*'#i", '', $clean);
		$clean = (string)preg_replace('#\son[a-z]+\s*=\s*[^\s>]+#i', '', $clean);

		// Script targets in URL attributes, judged as the browser reads them:
		// entity-decoded and without control characters (integriq#2106).
		$clean = (string)preg_replace_callback(
			'#(\s)(href|src|action|formaction|xlink:href)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i',
			static function (array $match): string {
				if (self::isScriptUrl(value: trim($match[3], '"\'')) === true) {
					return $match[1] . $match[2] . '="#"';
				}

				return $match[0];
			},
			$clean
		);

		return $clean;

	}//end sanitize()

	/**
	 * Whether an attribute value, as a browser decodes it, is a javascript:, vbscript: or data: URL.
	 *
	 * Numeric references are decoded with or without their semicolon, as
	 * browsers do (`javascrip&#116;:`, `javascrip&#x74`), named ones such as
	 * `&colon;` and `&Tab;` too, and every control character and space is
	 * dropped before the scheme is read.
	 *
	 * @param string $value The raw attribute value, without its quotes.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-is-a-source-and-a-message-is-an-object-req-mail-001
	 */
	public static function isScriptUrl(string $value): bool {
		$decoded = self::numericEntitiesDecoded(value: $value);
		$decoded = html_entity_decode($decoded, (ENT_QUOTES | ENT_HTML5), 'UTF-8');
		$decoded = strtolower((string)preg_replace('/[\x00-\x20\x7f]+/', '', $decoded));

		return (preg_match('/^(javascript|vbscript|data):/', $decoded) === 1);

	}//end isScriptUrl()

	/**
	 * Decode the numeric character references (decimal and hex) of a value.
	 *
	 * @param string $value The value
	 *
	 * @return string The value with each reference replaced by its character
	 */
	private static function numericEntitiesDecoded(string $value): string {
		return (string)preg_replace_callback(
			'/&#(x[0-9a-f]+|[0-9]+);?/i',
			static function (array $match): string {
				$code = (int)$match[1];
				if (strtolower($match[1][0]) === 'x') {
					$code = (int)hexdec(substr($match[1], 1));
				}

				return (string)mb_chr($code, 'UTF-8');
			},
			$value
		);
	}//end numericEntitiesDecoded()

}//end class
