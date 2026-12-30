<?php

/**
 * Unit tests for StufNamespaces.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Stuf
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Stuf;

use OCA\Integriq\Service\Stuf\StufNamespaces;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests that a namespace is found by a hint in its prefix or its address.
 */
#[CoversClass(StufNamespaces::class)]
class StufNamespacesTest extends TestCase {

	/**
	 * The namespaces of a message, by prefix.
	 *
	 * @var array<string, string>
	 */
	private const NAMESPACES = [
		'soap' => 'http://schemas.xmlsoap.org/soap/envelope/',
		'ZKN'  => 'http://www.egem.nl/StUF/sector/zkn/0310',
		'stuf' => 'http://www.egem.nl/StUF/StUF0301',
	];

	/**
	 * A hint found in a prefix gives that prefix's address.
	 *
	 * @return void
	 */
	public function testByHintFindsANamespaceByItsPrefix(): void {
		$this->assertSame(
			expected: 'http://schemas.xmlsoap.org/soap/envelope/',
			actual: StufNamespaces::byHint(namespaces: self::NAMESPACES, hint: 'soap')
		);

	}//end testByHintFindsANamespaceByItsPrefix()

	/**
	 * The prefix is compared in lower case.
	 *
	 * @return void
	 */
	public function testByHintComparesThePrefixInLowerCase(): void {
		$this->assertSame(
			expected: 'http://example.org/ns/one',
			actual: StufNamespaces::byHint(namespaces: ['ZKN' => 'http://example.org/ns/one'], hint: 'zkn')
		);

	}//end testByHintComparesThePrefixInLowerCase()

	/**
	 * A hint found only in an address gives that address.
	 *
	 * @return void
	 */
	public function testByHintFindsANamespaceByItsAddress(): void {
		$this->assertSame(
			expected: 'http://schemas.xmlsoap.org/soap/envelope/',
			actual: StufNamespaces::byHint(namespaces: ['env' => 'http://schemas.xmlsoap.org/soap/envelope/'], hint: 'soap')
		);

	}//end testByHintFindsANamespaceByItsAddress()

	/**
	 * The first namespace that matches wins.
	 *
	 * @return void
	 */
	public function testByHintGivesTheFirstMatch(): void {
		$this->assertSame(
			expected: 'http://www.egem.nl/StUF/sector/zkn/0310',
			actual: StufNamespaces::byHint(namespaces: self::NAMESPACES, hint: 'egem')
		);

	}//end testByHintGivesTheFirstMatch()

	/**
	 * A hint that matches nothing gives an empty string.
	 *
	 * @return void
	 */
	public function testByHintGivesAnEmptyStringWhenNothingMatches(): void {
		$this->assertSame(expected: '', actual: StufNamespaces::byHint(namespaces: self::NAMESPACES, hint: 'wsdl'));
		$this->assertSame(expected: '', actual: StufNamespaces::byHint(namespaces: [], hint: 'soap'));

	}//end testByHintGivesAnEmptyStringWhenNothingMatches()
}//end class
