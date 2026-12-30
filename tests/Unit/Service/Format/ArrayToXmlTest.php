<?php

/**
 * An array is converted to indented XML, with the root named by the caller or by an @root key.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Format
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/xml-response/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Format;

use OCA\Integriq\Service\Format\ArrayToXml;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Root naming, nesting and lists in the XML the converter writes.
 */
#[CoversClass(ArrayToXml::class)]
final class ArrayToXmlTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	public function testTheRootDefaultsToRoot(): void {
		$xml = (new ArrayToXml())->convert(data: ['a' => 'b']);

		$this->assertSame(expected: "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<root>\n  <a>b</a>\n</root>\n", actual: $xml);
	}//end testTheRootDefaultsToRoot()

	public function testTheCallersRootTagIsUsed(): void {
		$xml = (new ArrayToXml())->convert(data: ['a' => 'b'], rootTag: 'doc');

		$this->assertStringContainsString(needle: "<doc>\n  <a>b</a>\n</doc>", haystack: $xml);
	}//end testTheCallersRootTagIsUsed()

	public function testAnAtRootKeyNamesTheRootAndIsNotWrittenAsAnElement(): void {
		$xml = (new ArrayToXml())->convert(data: ['@root' => 'person', 'name' => 'Ada']);

		$this->assertStringContainsString(needle: "<person>\n  <name>Ada</name>\n</person>", haystack: $xml);
		$this->assertStringNotContainsString(needle: '@root', haystack: $xml);
	}//end testAnAtRootKeyNamesTheRootAndIsNotWrittenAsAnElement()

	public function testTheCallersRootTagBeatsTheAtRootKey(): void {
		$xml = (new ArrayToXml())->convert(data: ['@root' => 'person', 'name' => 'Ada'], rootTag: 'human');

		$this->assertStringContainsString(needle: '<human>', haystack: $xml);
		$this->assertStringNotContainsString(needle: '<person>', haystack: $xml);
	}//end testTheCallersRootTagBeatsTheAtRootKey()

	public function testAListBecomesNumberedItems(): void {
		$xml = (new ArrayToXml())->convert(data: ['tags' => ['a', 'b']]);

		$this->assertStringContainsString(
			needle: "<tags>\n    <item0>a</item0>\n    <item1>b</item1>\n  </tags>",
			haystack: $xml
		);
	}//end testAListBecomesNumberedItems()

	public function testTheOutputIsWellFormedXmlThatReadsBack(): void {
		$xml = (new ArrayToXml())->convert(data: ['name' => 'Ada & Bob', 'address' => ['city' => 'Utrecht']]);

		$parsed = simplexml_load_string(data: $xml);

		$this->assertNotFalse(condition: $parsed);
		$this->assertSame(expected: 'Ada & Bob', actual: (string) $parsed->name);
		$this->assertSame(expected: 'Utrecht', actual: (string) $parsed->address->city);
	}//end testTheOutputIsWellFormedXmlThatReadsBack()
}//end class
