<?php

/**
 * Unit tests for reading one LOM record.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Adapters\LearningMaterial
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/edurep-source/spec.md#requirement-a-learning-material-source-interface-with-one-normalised-record
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Adapters\LearningMaterial;

use DOMDocument;
use OCA\Integriq\Adapters\LearningMaterial\LomDocument;
use PHPUnit\Framework\TestCase;

/**
 * A LOM record answers the distinct, trimmed text values at an XPath.
 */
class LomDocumentTest extends TestCase {

	/**
	 * A record with a repeated keyword, blank keywords and one title.
	 *
	 * @return LomDocument
	 */
	private function record(): LomDocument {
		$xml = '<lom xmlns="' . LomDocument::NAMESPACE_URI . '">'
			. '<general><title><langstring>  Rekenen groep 5 </langstring></title>'
			. '<keyword><langstring>breuken</langstring></keyword>'
			. '<keyword><langstring> breuken </langstring></keyword>'
			. '<keyword><langstring>   </langstring></keyword>'
			. '<keyword><langstring>procenten</langstring></keyword></general></lom>';
		$document = new DOMDocument();
		$document->loadXML($xml);

		return new LomDocument(root: $document->documentElement);
	}//end record()

	/**
	 * Values are trimmed, blank ones dropped, repeats removed, order kept.
	 *
	 * @return void
	 */
	public function testValuesAreTrimmedDistinctAndInDocumentOrder(): void {
		$this->assertSame(
			expected: ['breuken', 'procenten'],
			actual: $this->record()->values(path: 'c:general/c:keyword/c:langstring')
		);
	}//end testValuesAreTrimmedDistinctAndInDocumentOrder()

	/**
	 * A path that matches nothing gives no values.
	 *
	 * @return void
	 */
	public function testAPathWithoutMatchesGivesNoValues(): void {
		$this->assertSame(expected: [], actual: $this->record()->values(path: 'c:general/c:description'));
	}//end testAPathWithoutMatchesGivesNoValues()

	/**
	 * First gives the first value, trimmed, or an empty string.
	 *
	 * @return void
	 */
	public function testFirstGivesTheFirstValueOrAnEmptyString(): void {
		$this->assertSame(expected: 'Rekenen groep 5', actual: $this->record()->first(path: 'c:general/c:title/c:langstring'));
		$this->assertSame(expected: 'breuken', actual: $this->record()->first(path: 'c:general/c:keyword/c:langstring'));
		$this->assertSame(expected: '', actual: $this->record()->first(path: 'c:general/c:description'));
	}//end testFirstGivesTheFirstValueOrAnEmptyString()
}//end class
