<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Lti;

use Jose\Component\Signature\JWS;
use OCA\Integriq\Service\Lti\IdTokenVerificationRun;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * IdTokenVerificationRun carries one ID token's verification from step to step.
 */
#[CoversClass(\OCA\Integriq\Service\Lti\IdTokenVerificationRun::class)]
final class IdTokenVerificationRunTest extends TestCase {

	/**
	 * A new run keeps the token and registration type it was given and has read nothing yet.
	 *
	 * @return void
	 */
	public function testANewRunHoldsTheTokenAndHasReadNothingYet(): void {
		$jws = new JWS(payload: null);

		$run = new IdTokenVerificationRun(jws: $jws, registrationType: 'lti-platform');

		$this->assertSame($jws, $run->jws);
		$this->assertSame('lti-platform', $run->registrationType);
		$this->assertNull($run->kid);
		$this->assertNull($run->alg);
		$this->assertSame([], $run->payload);
		$this->assertNull($run->registration);
	}//end testANewRunHoldsTheTokenAndHasReadNothingYet()

	/**
	 * The steps hand their findings on through the run: what one writes the next reads.
	 *
	 * @return void
	 */
	public function testTheStepsHandTheirFindingsOnThroughTheRun(): void {
		$run          = new IdTokenVerificationRun(jws: new JWS(payload: null), registrationType: 'lti-platform');
		$registration = new ObjectEntity();

		$run->kid          = 'key-1';
		$run->alg          = 'RS256';
		$run->payload      = ['iss' => 'https://lms.example'];
		$run->registration = $registration;

		$this->assertSame('key-1', $run->kid);
		$this->assertSame('RS256', $run->alg);
		$this->assertSame(['iss' => 'https://lms.example'], $run->payload);
		$this->assertSame($registration, $run->registration);
	}//end testTheStepsHandTheirFindingsOnThroughTheRun()

	/**
	 * The token and registration type cannot be swapped once the run has started.
	 *
	 * @return void
	 */
	public function testTheTokenAndRegistrationTypeAreReadOnly(): void {
		$this->assertTrue((new ReflectionProperty(IdTokenVerificationRun::class, 'jws'))->isReadOnly());
		$this->assertTrue((new ReflectionProperty(IdTokenVerificationRun::class, 'registrationType'))->isReadOnly());
	}//end testTheTokenAndRegistrationTypeAreReadOnly()
}//end class
