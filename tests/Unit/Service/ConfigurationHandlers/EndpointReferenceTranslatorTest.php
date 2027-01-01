<?php

/**
 * Tests for the translation of an endpoint's target reference on import.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\ConfigurationHandlers
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\ConfigurationHandlers;

use OCA\Integriq\Service\ConfigurationHandlers\EndpointReferenceTranslator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A source or register/schema reference is mapped through the import lookup; anything else is kept as given.
 *
 * @spec openspec/specs/configuration-export-import/spec.md
 */
#[CoversClass(EndpointReferenceTranslator::class)]
class EndpointReferenceTranslatorTest extends TestCase {

	private const LOOKUP = [
		'source'   => ['crm-api' => 11, 'warehouse-db' => 12],
		'register' => ['crm' => 21],
		'schema'   => ['contact' => 31],
	];

	/**
	 * Each target type with its reference, and what the import stores.
	 *
	 * @param mixed $type      The endpoint's target type.
	 * @param mixed $reference The exported reference.
	 * @param mixed $expected  The translated reference.
	 *
	 * @return void
	 */
	#[DataProvider('cases')]
	public function testTranslate(mixed $type, mixed $reference, mixed $expected): void {
		$translator = EndpointReferenceTranslator::withLookup(lookup: self::LOOKUP);

		$this->assertSame(expected: $expected, actual: $translator->translate(type: $type, reference: $reference));
	}//end testTranslate()

	/**
	 * The cases.
	 *
	 * @return array<string, array{0: mixed, 1: mixed, 2: mixed}>
	 */
	public static function cases(): array {
		return [
			'api source found'                        => ['api', 'crm-api', 11],
			'database source found'                   => ['database', 'warehouse-db', 12],
			'source not in the lookup is kept'        => ['api', 'unknown-api', 'unknown-api'],
			'register and schema both found'          => ['register/schema', 'crm/contact', '21/31'],
			'only the register found'                 => ['register/schema', 'crm/deal', '21/deal'],
			'only the schema found'                   => ['register/schema', 'hr/contact', 'hr/31'],
			'neither found is kept as the same pair'  => ['register/schema', 'hr/deal', 'hr/deal'],
			'register/schema without a slash is kept' => ['register/schema', 'crm', 'crm'],
			'another type is kept'                    => ['flow', 'crm-api', 'crm-api'],
			'no type is kept'                         => [null, 'crm-api', 'crm-api'],
		];
	}//end cases()

	/**
	 * A translator without a lookup keeps every reference.
	 *
	 * @return void
	 */
	public function testAnEmptyLookupKeepsEveryReference(): void {
		$translator = EndpointReferenceTranslator::withLookup(lookup: []);

		$this->assertSame(expected: 'crm-api', actual: $translator->translate(type: 'api', reference: 'crm-api'));
		$this->assertSame(expected: 'crm/contact', actual: $translator->translate(type: 'register/schema', reference: 'crm/contact'));
	}//end testAnEmptyLookupKeepsEveryReference()
}//end class
