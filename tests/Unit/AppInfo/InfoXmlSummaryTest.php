<?php

/**
 * The public summary in appinfo/info.xml is declared in English and in Dutch.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\AppInfo
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\AppInfo;

use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * The beta checklist wants a real Dutch summary next to the English one, not
 * the English text copied under a nl tag.
 */
class InfoXmlSummaryTest extends TestCase {

	/**
	 * The summaries of appinfo/info.xml, keyed by language.
	 *
	 * @return array<string, string[]>
	 */
	private function summaries(): array {
		$xml = simplexml_load_string((string) file_get_contents(__DIR__ . '/../../../appinfo/info.xml'));
		$this->assertInstanceOf(expected: SimpleXMLElement::class, actual: $xml);

		$byLang = [];
		foreach ($xml->summary as $summary) {
			$lang           = (string) $summary['lang'];
			$byLang[$lang][] = trim((string) $summary);
		}

		return $byLang;
	}//end summaries()

	/**
	 * @spec openspec/specs/beta-alignment/spec.md#requirement-infoxml-product-page-and-docs-shall-use-one-shared-feature-vocabulary-and-version-req-ba-002
	 *
	 * @return void
	 */
	public function testSummaryCarriesRealDutchNotACopyOfEnglish(): void {
		$byLang = $this->summaries();

		$this->assertCount(expectedCount: 1, haystack: $byLang['en'] ?? [], message: 'exactly one English summary');
		$this->assertCount(expectedCount: 1, haystack: $byLang['nl'] ?? [], message: 'exactly one Dutch summary');
		$this->assertNotSame(expected: '', actual: $byLang['en'][0]);
		$this->assertNotSame(expected: '', actual: $byLang['nl'][0]);
		$this->assertNotSame(expected: $byLang['en'][0], actual: $byLang['nl'][0], message: 'the Dutch summary is not the English text');
	}//end testSummaryCarriesRealDutchNotACopyOfEnglish()

	/**
	 * @spec openspec/specs/beta-alignment/spec.md#requirement-public-facing-surfaces-shall-only-claim-verified-shipped-capabilities-req-ba-001
	 *
	 * @return void
	 */
	public function testTheClaimedProtocolsHaveAnImplementation(): void {
		foreach (['CallService.php', 'SOAPService.php'] as $file) {
			$this->assertFileExists(filename: __DIR__ . '/../../../lib/Service/' . $file, message: $file);
		}
	}//end testTheClaimedProtocolsHaveAnImplementation()
}//end class
