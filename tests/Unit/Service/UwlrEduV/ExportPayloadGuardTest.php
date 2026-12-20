<?php

/**
 * Unit tests for ExportPayloadGuard: a UWLR/Edu-V envelope is never built from missing data or sent with a template marker.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\UwlrEduV
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\UwlrEduV;

use OCA\Integriq\Exception\UwlrEduVTranslationException;
use OCA\Integriq\Service\Stuf\StufLiteralLeakGuard;
use OCA\Integriq\Service\UwlrEduV\ExportPayloadGuard;
use PHPUnit\Framework\TestCase;

/**
 * Both refusals and the passes.
 */
class ExportPayloadGuardTest extends TestCase {

	/**
	 * A guard whose leak guard answers $leaks.
	 *
	 * @param bool $leaks Whether the XML still holds a placeholder.
	 *
	 * @return ExportPayloadGuard The guard.
	 */
	private function guard(bool $leaks=false): ExportPayloadGuard {
		$leakGuard = $this->createMock(StufLiteralLeakGuard::class);
		$leakGuard->method('hasUnresolvedPlaceholder')->willReturn($leaks);
		return new ExportPayloadGuard(leakGuard: $leakGuard, envelopeLabel: 'leerlinggegevens');

	}//end guard()

	public function testAllRequiredFieldsPresentPasses(): void {
		$this->guard()->assertRequiredFields(['brin', 'leerling'], ['brin' => '00AA', 'leerling' => ['id' => 1]]);
		$this->addToAssertionCount(1);

	}//end testAllRequiredFieldsPresentPasses()

	public function testABlankRequiredFieldIsRefusedByName(): void {
		$this->expectException(UwlrEduVTranslationException::class);
		$this->expectExceptionMessage('Required field "leerling" is missing or empty for leerlinggegevens');
		$this->guard()->assertRequiredFields(['brin', 'leerling', 'groep'], ['brin' => '00AA', 'leerling' => '  ']);

	}//end testABlankRequiredFieldIsRefusedByName()

	public function testAnUnresolvedPlaceholderIsRefused(): void {
		$this->expectException(UwlrEduVTranslationException::class);
		$this->expectExceptionMessage('unresolved template marker');
		$this->guard(leaks: true)->assertNoUnresolvedPlaceholder('<a>{{ x }}</a>');

	}//end testAnUnresolvedPlaceholderIsRefused()

	public function testARenderedEnvelopePasses(): void {
		$this->guard()->assertNoUnresolvedPlaceholder('<a>1</a>');
		$this->addToAssertionCount(1);

	}//end testARenderedEnvelopePasses()
}//end class
