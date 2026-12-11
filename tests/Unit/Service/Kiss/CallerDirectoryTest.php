<?php

/**
 * Unit tests for CallerDirectory: with and without a search binding.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Kiss
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Kiss;

use OCA\Integriq\Service\Kiss\CallerDirectory;
use OCA\Integriq\Service\Kiss\CallerSearchInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Without a binding every lookup is empty; with one it is delegated.
 */
#[CoversClass(CallerDirectory::class)]
final class CallerDirectoryTest extends TestCase {

	public function testWithoutABindingNothingIsFound(): void {
		$directory = new CallerDirectory();

		self::assertFalse($directory->canSearch());
		self::assertSame([], $directory->candidatesFor('+31612345678', ['base' => 'x']));
		self::assertSame([], $directory->openCasesFor(['id' => 'p1'], ['base' => 'x']));
	}//end testWithoutABindingNothingIsFound()

	public function testWithABindingTheCasesAreDelegated(): void {
		$search = $this->createMock(CallerSearchInterface::class);
		$search->expects($this->once())->method('findOpenCasesForParty')
			->with(['base' => 'x'], ['id' => 'p1'])
			->willReturn(['ZAAK-2', 'ZAAK-1']);

		$directory = new CallerDirectory($search);

		self::assertTrue($directory->canSearch());
		self::assertSame(['ZAAK-2', 'ZAAK-1'], $directory->openCasesFor(['id' => 'p1'], ['base' => 'x']));
	}//end testWithABindingTheCasesAreDelegated()
}//end class
