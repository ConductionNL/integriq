<?php

/**
 * CatalogiProblem and the unconfigured gate: a refusal is a problem answer.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Catalogi
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/specs/zgw-catalogi-facade/spec.md#requirement-integriq-serves-catalogussen-and-informatieobjecttypen-read-only-req-zcs-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Catalogi;

use OCA\Integriq\Service\Catalogi\CatalogiGate;
use OCA\Integriq\Service\Catalogi\CatalogiProblem;
use OCA\Integriq\Service\Catalogi\CatalogiTokenService;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridgeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A problem answer carries its status twice: as the HTTP status and in the body.
 */
#[CoversClass(CatalogiProblem::class)]
#[CoversClass(CatalogiGate::class)]
class CatalogiProblemTest extends TestCase {

	/**
	 * The answer is the status plus an `about:blank` problem body.
	 *
	 * @return void
	 */
	public function testAProblemAnswersWithItsStatusAndBody(): void {
		self::assertSame(
			expected: [
				'status' => 405,
				'body' => ['type' => 'about:blank', 'code' => 'method-not-allowed', 'title' => 'This catalogue is read only.', 'status' => 405],
			],
			actual: (new CatalogiProblem(status: 405, code: 'method-not-allowed', title: 'This catalogue is read only.'))->answer()
		);
	}//end testAProblemAnswersWithItsStatusAndBody()

	/**
	 * Without a binding the gate refuses with 404 before any token is read.
	 *
	 * @return void
	 */
	public function testAnUnboundGateRefusesBeforeTheToken(): void {
		$credentials = $this->createMock(originalClassName: OpenRegisterCredentialBridgeInterface::class);
		$credentials->expects(self::never())->method(self::anything());
		$gate = new CatalogiGate(bindingReader: static fn () => null, tokens: new CatalogiTokenService(credentials: $credentials));

		$opened = $gate->open(authorization: 'Bearer anything');

		self::assertNull(actual: $opened['binding']);
		self::assertFalse(condition: $opened['concepts']);
		self::assertSame(expected: 404, actual: $opened['refusal']['status']);
		self::assertSame(expected: 'catalogue-not-configured', actual: $opened['refusal']['body']['code']);
	}//end testAnUnboundGateRefusesBeforeTheToken()
}//end class
