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

use OCA\Integriq\Twig\Format\AdfScalar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A node that is no element is drawn as its scalar text, and as nothing otherwise.
 *
 * @covers \OCA\Integriq\Twig\Format\AdfScalar
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
class AdfScalarTest extends TestCase {

	/**
	 * Values and the text they are drawn as.
	 *
	 * @return array<string,array{0:mixed,1:string}>
	 */
	public static function values(): array {
		return [
			'a string'       => ['hello', 'hello'],
			'an empty string' => ['', ''],
			'an integer'     => [42, '42'],
			'a float'        => [1.5, '1.5'],
			'true'           => [true, '1'],
			'false'          => [false, ''],
			'null'           => [null, ''],
			'an array'       => [['a' => 1], ''],
			'an object'      => [new \stdClass(), ''],
		];
	}//end values()

	/**
	 * Each value is drawn as its text.
	 *
	 * @param mixed  $value    The node.
	 * @param string $expected The text.
	 *
	 * @return void
	 */
	#[DataProvider('values')]
	public function testAValueIsDrawnAsItsScalarText(mixed $value, string $expected): void {
		self::assertSame(expected: $expected, actual: (new AdfScalar())->text(node: $value));
	}//end testAValueIsDrawnAsItsScalarText()
}//end class
