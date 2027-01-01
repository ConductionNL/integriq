<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Stuf;

use DOMDocument;
use OCA\Integriq\Service\Stuf\EnvelopeElement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * EnvelopeElement adds text and child elements to one element of a StUF envelope.
 */
#[CoversClass(\OCA\Integriq\Service\Stuf\EnvelopeElement::class)]
final class EnvelopeElementTest extends TestCase {

	/**
	 * Text elements are appended in order under the element.
	 *
	 * @return void
	 */
	public function testAddTextAppendsInOrder(): void {
		$document = new DOMDocument('1.0', 'UTF-8');
		$root     = $document->createElement('root');
		$document->appendChild($root);

		$element = new EnvelopeElement(document: $document, element: $root);
		$element->addText('a', 'one');
		$element->addText('b', 'two');

		$this->assertSame('<root><a>one</a><b>two</b></root>', $document->saveXML($root));
	}//end testAddTextAppendsInOrder()

	/**
	 * Text is escaped, so a value cannot add markup.
	 *
	 * @return void
	 */
	public function testAddTextEscapesMarkup(): void {
		$document = new DOMDocument('1.0', 'UTF-8');
		$root     = $document->createElement('root');
		$document->appendChild($root);

		(new EnvelopeElement(document: $document, element: $root))->addText('a', '<b>"x"</b> & y');

		$this->assertStringNotContainsString('<b>', (string)$document->saveXML($root));
		$this->assertSame('<b>"x"</b> & y', $root->getElementsByTagName('a')->item(0)->textContent);
	}//end testAddTextEscapesMarkup()

	/**
	 * A child element is added and returned, so the next write lands inside it.
	 *
	 * @return void
	 */
	public function testAddChildReturnsTheChildToWriteInto(): void {
		$document = new DOMDocument('1.0', 'UTF-8');
		$root     = $document->createElement('root');
		$document->appendChild($root);

		$element = new EnvelopeElement(document: $document, element: $root);
		$child   = $element->addChild('body');
		$child->addText('x', 'y');
		$element->addText('after', 'z');

		$this->assertNotSame($element, $child);
		$this->assertSame('<root><body><x>y</x></body><after>z</after></root>', $document->saveXML($root));
	}//end testAddChildReturnsTheChildToWriteInto()
}//end class
