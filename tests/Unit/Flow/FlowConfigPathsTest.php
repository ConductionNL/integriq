<?php

/**
 * Unit tests for the dot-path values in a flow node's configuration.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\FlowConfigPaths;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Defaults for absent paths, refusal of unusable paths, and path lists.
 */
#[CoversClass(\OCA\Integriq\Flow\FlowConfigPaths::class)]
class FlowConfigPathsTest extends TestCase {

	private IL10N $l10n;

	protected function setUp(): void {
		parent::setUp();
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnCallback(
			static fn (string $text, $parameters = []): string => (is_array($parameters) === true && $parameters !== []) ? vsprintf($text, $parameters) : $text
		);
	}//end setUp()

	/**
	 * An absent or blank path falls back to the default; a set path is trimmed.
	 *
	 * @return void
	 */
	public function testPathOrDefault(): void {
		self::assertSame('a.b', FlowConfigPaths::pathOrDefault(value: null, default: 'a.b'));
		self::assertSame('a.b', FlowConfigPaths::pathOrDefault(value: '  ', default: 'a.b'));
		self::assertSame('x.y', FlowConfigPaths::pathOrDefault(value: ' x.y ', default: 'a.b'));
	}//end testPathOrDefault()

	/**
	 * Non-empty string paths are accepted.
	 *
	 * @return void
	 */
	public function testAssertOptionalPathsAcceptsStrings(): void {
		FlowConfigPaths::assertOptionalPaths(paths: ['notePosition' => 'meta.note'], l10n: $this->l10n);
		FlowConfigPaths::assertOptionalPaths(paths: [], l10n: $this->l10n);

		$this->addToAssertionCount(1);
	}//end testAssertOptionalPathsAcceptsStrings()

	/**
	 * A blank path is refused, naming the key.
	 *
	 * @return void
	 */
	public function testAssertOptionalPathsRefusesBlank(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('"notePosition"');

		FlowConfigPaths::assertOptionalPaths(paths: ['notePosition' => ' '], l10n: $this->l10n);
	}//end testAssertOptionalPathsRefusesBlank()

	/**
	 * A path that is not a string is refused.
	 *
	 * @return void
	 */
	public function testAssertOptionalPathsRefusesNonString(): void {
		$this->expectException(UnexpectedValueException::class);

		FlowConfigPaths::assertOptionalPaths(paths: ['contractPosition' => ['a']], l10n: $this->l10n);
	}//end testAssertOptionalPathsRefusesNonString()

	/**
	 * Only a non-empty list of non-empty strings is a path list.
	 *
	 * @return void
	 */
	public function testIsPathList(): void {
		self::assertTrue(FlowConfigPaths::isPathList(value: ['a', 'b.c']));
		self::assertFalse(FlowConfigPaths::isPathList(value: []));
		self::assertFalse(FlowConfigPaths::isPathList(value: 'a'));
		self::assertFalse(FlowConfigPaths::isPathList(value: ['x' => 'a']));
		self::assertFalse(FlowConfigPaths::isPathList(value: ['a', ' ']));
		self::assertFalse(FlowConfigPaths::isPathList(value: ['a', 1]));
	}//end testIsPathList()
}//end class
