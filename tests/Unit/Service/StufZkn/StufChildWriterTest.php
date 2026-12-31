<?php

/**
 * Unit tests for StufChildWriter: text children are namespaced and escaped
 * exactly once, nil children carry the StUF noValue and xsi:nil markers,
 * and a child element is returned attached to the parent.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\StufZkn
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\StufZkn;

use DOMDocument;
use DOMElement;
use OCA\Integriq\Service\StufZkn\StufChildWriter;
use OCA\Integriq\Service\StufZkn\StufZknNamespaces;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Service\StufZkn\StufChildWriter::class)]
class StufChildWriterTest extends TestCase {

	private DOMElement $parent;

	private StufChildWriter $writer;

	protected function setUp(): void {
		$doc          = new DOMDocument('1.0', 'UTF-8');
		$this->parent = $doc->createElement('root');
		$doc->appendChild($this->parent);
		$this->writer = new StufChildWriter($this->parent);
	}

	public function testZknTextAppendsANamespacedChildWithItsValue(): void {
		$this->writer->zknText('identificatie', 'ZAAK-1');

		$child = $this->parent->firstChild;
		$this->assertSame('zkn:identificatie', $child->nodeName);
		$this->assertSame(StufZknNamespaces::ZKN, $child->namespaceURI);
		$this->assertSame('ZAAK-1', $child->textContent);
	}

	public function testStufTextUsesTheStufNamespace(): void {
		$this->writer->stufText('tijdstipBericht', '2026');

		$child = $this->parent->firstChild;
		$this->assertSame('StUF:tijdstipBericht', $child->nodeName);
		$this->assertSame(StufZknNamespaces::STUF, $child->namespaceURI);
		$this->assertSame('2026', $child->textContent);
	}

	public function testTextIsEscapedSoMarkupAndQuotesStayData(): void {
		$this->writer->zknText('omschrijving', 'a <b> & "c"');

		$this->assertSame('a <b> & "c"', $this->parent->firstChild->textContent);
		$this->assertSame(1, $this->parent->childNodes->length);
		$this->assertSame(0, $this->parent->firstChild->getElementsByTagName('*')->length);
	}

	public function testZknNilCarriesTheNoValueAndNilMarkers(): void {
		$this->writer->zknNil('einddatum');

		$child = $this->parent->firstChild;
		$this->assertSame('zkn:einddatum', $child->nodeName);
		$this->assertSame('geenWaarde', $child->getAttributeNS(StufZknNamespaces::STUF, 'noValue'));
		$this->assertSame('true', $child->getAttributeNS(StufZknNamespaces::XSI, 'nil'));
		$this->assertSame('', $child->textContent);
	}

	public function testZknChildReturnsTheAttachedEmptyElement(): void {
		$child = $this->writer->zknChild('heeft');

		$this->assertSame($this->parent, $child->parentNode);
		$this->assertSame('zkn:heeft', $child->nodeName);
		$this->assertSame(StufZknNamespaces::ZKN, $child->namespaceURI);
		$this->assertFalse($child->hasChildNodes());
	}

	public function testChildrenKeepTheirCallOrder(): void {
		$this->writer->zknText('a', '1');
		$this->writer->zknNil('b');
		$this->writer->zknChild('c');

		$names = [];
		foreach ($this->parent->childNodes as $node) {
			$names[] = $node->nodeName;
		}
		$this->assertSame(['zkn:a', 'zkn:b', 'zkn:c'], $names);
	}
}
