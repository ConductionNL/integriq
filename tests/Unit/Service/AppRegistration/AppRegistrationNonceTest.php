<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\AppRegistration;

use OCA\Integriq\Service\AppRegistration\AppRegistrationNonce;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * AppRegistrationNonce ties the answer of a provider to the registration a user started.
 */
#[CoversClass(\OCA\Integriq\Service\AppRegistration\AppRegistrationNonce::class)]
final class AppRegistrationNonceTest extends TestCase {

	/**
	 * Per-user values the fake config holds, keyed by user and key.
	 *
	 * @var array<string,string>
	 */
	private array $store = [];

	/**
	 * The nonce under test.
	 *
	 * @var AppRegistrationNonce
	 */
	private AppRegistrationNonce $nonce;

	/**
	 * Build the nonce on a config that keeps its values in memory.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->store = [];

		/** @var IConfig&Stub $config */
		$config = $this->createStub(IConfig::class);
		$config->method('setUserValue')->willReturnCallback(
			function (string $user, string $app, string $key, string $value): void {
				$this->store[$user.'|'.$app.'|'.$key] = $value;
			}
		);
		$config->method('getUserValue')->willReturnCallback(
			fn (string $user, string $app, string $key, string $default = ''): string => ($this->store[$user.'|'.$app.'|'.$key] ?? $default)
		);
		$config->method('deleteUserValue')->willReturnCallback(
			function (string $user, string $app, string $key): void {
				unset($this->store[$user.'|'.$app.'|'.$key]);
			}
		);

		$this->nonce = new AppRegistrationNonce($config);
	}//end setUp()

	/**
	 * An issued nonce is 64 hex characters and is consumed once with the same state.
	 *
	 * @return void
	 */
	public function testAnIssuedNonceIsConsumedOnce(): void {
		$state = $this->nonce->issue('ada', 'src', 1000);

		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $state);

		$this->nonce->consume('ada', 'src', $state, 1500);
		$this->assertSame([], $this->store);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('No registration of this source was started by you');
		$this->nonce->consume('ada', 'src', $state, 1500);
	}//end testAnIssuedNonceIsConsumedOnce()

	/**
	 * Two issues give different nonces.
	 *
	 * @return void
	 */
	public function testNoncesDiffer(): void {
		$this->assertNotSame($this->nonce->issue('ada', 'a', 1), $this->nonce->issue('ada', 'b', 1));
	}//end testNoncesDiffer()

	/**
	 * An answer without a string state is refused before anything is read.
	 *
	 * @return void
	 */
	public function testAMissingStateIsRefused(): void {
		$this->nonce->issue('ada', 'src', 1000);

		foreach ([null, '', 12, ['x']] as $state) {
			try {
				$this->nonce->consume('ada', 'src', $state, 1001);
				$this->fail('A state of '.gettype($state).' must be refused.');
			} catch (RuntimeException $exception) {
				$this->assertStringContainsString('carries no state', $exception->getMessage());
			}
		}

		$this->assertCount(1, $this->store);
	}//end testAMissingStateIsRefused()

	/**
	 * A state for a source the user never started is refused.
	 *
	 * @return void
	 */
	public function testAnotherSourceIsRefused(): void {
		$state = $this->nonce->issue('ada', 'src', 1000);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('No registration of this source was started by you');
		$this->nonce->consume('ada', 'other', $state, 1001);
	}//end testAnotherSourceIsRefused()

	/**
	 * Another user cannot consume the registration of a user.
	 *
	 * @return void
	 */
	public function testAnotherUserIsRefused(): void {
		$state = $this->nonce->issue('ada', 'src', 1000);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('No registration of this source was started by you');
		$this->nonce->consume('bob', 'src', $state, 1001);
	}//end testAnotherUserIsRefused()

	/**
	 * A wrong state is refused and spends the stored nonce, so it cannot be guessed again.
	 *
	 * @return void
	 */
	public function testAWrongStateIsRefusedAndSpendsTheNonce(): void {
		$state = $this->nonce->issue('ada', 'src', 1000);

		try {
			$this->nonce->consume('ada', 'src', 'wrong', 1001);
			$this->fail('A wrong state must be refused.');
		} catch (RuntimeException $exception) {
			$this->assertStringContainsString('does not match the registration you started', $exception->getMessage());
		}

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('No registration of this source was started by you');
		$this->nonce->consume('ada', 'src', $state, 1001);
	}//end testAWrongStateIsRefusedAndSpendsTheNonce()

	/**
	 * A nonce is valid up to the hour and refused after it.
	 *
	 * @return void
	 */
	public function testTheNonceExpiresAfterAnHour(): void {
		$state = $this->nonce->issue('ada', 'src', 1000);
		$this->nonce->consume('ada', 'src', $state, (1000 + AppRegistrationNonce::TTL));

		$late = $this->nonce->issue('ada', 'src', 1000);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('started more than an hour ago');
		$this->nonce->consume('ada', 'src', $late, (1000 + AppRegistrationNonce::TTL + 1));
	}//end testTheNonceExpiresAfterAnHour()
}//end class
