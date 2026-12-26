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

use InvalidArgumentException;
use OCA\Integriq\Twig\Format\FormatConverter;
use OCA\Integriq\Twig\Format\FormatConverterRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The format converter registry.
 */
class FormatConverterRegistryTest extends TestCase {

	/**
	 * The built-in pairs convert, and names compare case-insensitively.
	 *
	 * @return void
	 */
	public function testTheBuiltInPairs(): void {
		$registry = new FormatConverterRegistry();
		$doc      = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'vet', 'marks' => [['type' => 'strong']]]]]]];
		$pairs    = ['adf>markdown', 'adf>text', 'markdown>adf'];

		$this->assertSame(expected: $pairs, actual: $registry->pairs());
		$this->assertSame(expected: '**vet**', actual: $registry->convert(value: $doc, from: 'adf', to: 'markdown'));
		$this->assertSame(expected: 'vet', actual: $registry->convert(value: $doc, from: 'ADF', to: 'Text'));
	}//end testTheBuiltInPairs()

	/**
	 * An unknown pair fails with an error naming the pair.
	 *
	 * @return void
	 */
	public function testAnUnknownPairIsNamed(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('cannot convert "text" to "adf"');

		(new FormatConverterRegistry())->convert(value: 'x', from: 'text', to: 'adf');
	}//end testAnUnknownPairIsNamed()

	/**
	 * The same format on both sides returns the value untouched.
	 *
	 * @return void
	 */
	public function testTheSameFormatIsUntouched(): void {
		$this->assertSame(expected: ['a' => 1], actual: (new FormatConverterRegistry())->convert(value: ['a' => 1], from: 'json', to: 'JSON'));
	}//end testTheSameFormatIsUntouched()

	/**
	 * Another format joins by registering its converter.
	 *
	 * @return void
	 */
	public function testAnotherFormatJoins(): void {
		$upper = new class implements FormatConverter {
			public function sourceFormat(): string {
				return 'text';
			}

			public function targetFormat(): string {
				return 'shout';
			}

			public function convert(mixed $value): string {
				return strtoupper((string)$value);
			}
		};

		$registry = new FormatConverterRegistry(converters: []);
		$registry->register(converter: $upper);

		$this->assertSame(expected: ['text>shout'], actual: $registry->pairs());
		$this->assertSame(expected: 'HOI', actual: $registry->convert(value: 'hoi', from: 'text', to: 'shout'));
	}//end testAnotherFormatJoins()
}//end class
