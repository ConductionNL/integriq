<?php

/**
 * BrokerPassworkCredentialStore: reading and rewriting the Passwork token pair through the broker.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Passwork;

use OCA\Integriq\Exception\PassworkSessionException;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use OCA\Integriq\Service\Passwork\BrokerPassworkCredentialStore;
use OCA\OpenRegister\Service\Credential\InjectableSecretRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * The token pair lives in the broker, never in integriq.
 */
#[CoversClass(BrokerPassworkCredentialStore::class)]
final class BrokerPassworkCredentialStoreTest extends TestCase {

	/**
	 * A store whose container serves the given broker (or throws when null).
	 *
	 * @param object|null $broker The broker, or null when unavailable.
	 *
	 * @return BrokerPassworkCredentialStore The store.
	 */
	private function store(?object $broker): BrokerPassworkCredentialStore {
		$container = $this->createMock(ContainerInterface::class);
		$get = $container->method('get')->with(BrokeredCallService::BROKER_CLASS);
		if ($broker === null) {
			$get->willThrowException(new RuntimeException('no broker'));
		} else {
			$get->willReturn($broker);
		}

		return new BrokerPassworkCredentialStore(container: $container);
	}//end store()

	/**
	 * A broker whose resolveInjectable answers with the given value or throws it.
	 *
	 * @param mixed $answer The secret, or a Throwable to throw.
	 *
	 * @return object The broker.
	 */
	private function readingBroker(mixed $answer): object {
		return new class($answer) {
			/**
			 * The calls seen.
			 *
			 * @var list<array{0: string, 1: string}>
			 */
			public array $calls = [];

			/**
			 * Constructor.
			 *
			 * @param mixed $answer The answer.
			 */
			public function __construct(
				private readonly mixed $answer,
			) {
			}//end __construct()

			/**
			 * Resolve an inject-only credential.
			 *
			 * @param string $credentialId The credential.
			 * @param string $appId The asking app.
			 *
			 * @return mixed The secret.
			 */
			public function resolveInjectable(string $credentialId, string $appId): mixed {
				$this->calls[] = [$credentialId, $appId];
				if ($this->answer instanceof \Throwable) {
					throw $this->answer;
				}

				return $this->answer;
			}//end resolveInjectable()
		};
	}//end readingBroker()

	/**
	 * A stored pair is read through the broker as integriq.
	 *
	 * @return void
	 */
	public function testAStoredPairIsReadAsIntegriq(): void {
		$broker = $this->readingBroker('{"accessToken":"a-1","refreshToken":"r-1","extra":"x"}');

		$this->assertSame(['accessToken' => 'a-1', 'refreshToken' => 'r-1'], $this->store($broker)->read(credentialId: 'cred-1'));
		$this->assertSame([['cred-1', BrokeredCallServiceInterface::APP_ID]], $broker->calls);
	}//end testAStoredPairIsReadAsIntegriq()

	/**
	 * A missing broker is refused with a clear reason.
	 *
	 * @return void
	 */
	public function testAMissingBrokerIsRefused(): void {
		$this->expectException(PassworkSessionException::class);
		$this->expectExceptionMessage('The OpenRegister credential broker is not available.');

		$this->store(null)->read(credentialId: 'cred-1');
	}//end testAMissingBrokerIsRefused()

	/**
	 * A broker failure is reported by class, never by its message.
	 *
	 * @return void
	 */
	public function testABrokerFailureIsReportedByClassOnly(): void {
		try {
			$this->store($this->readingBroker(new RuntimeException('secret-detail')))->read(credentialId: 'cred-1');
			$this->fail('A broker failure must be refused.');
		} catch (PassworkSessionException $refusal) {
			$this->assertSame('The Passwork credential could not be read (RuntimeException).', $refusal->getMessage());
		}
	}//end testABrokerFailureIsReportedByClassOnly()

	/**
	 * A session refusal from the broker passes through unchanged.
	 *
	 * @return void
	 */
	public function testASessionRefusalPassesThrough(): void {
		$original = new PassworkSessionException(message: 'locked');
		try {
			$this->store($this->readingBroker($original))->read(credentialId: 'cred-1');
			$this->fail('The refusal must be rethrown.');
		} catch (PassworkSessionException $refusal) {
			$this->assertSame($original, $refusal);
		}
	}//end testASessionRefusalPassesThrough()

	/**
	 * A host-locked proxy credential (not a string) is refused.
	 *
	 * @return void
	 */
	public function testAProxyCredentialIsRefused(): void {
		$this->expectException(PassworkSessionException::class);
		$this->expectExceptionMessage('host-locked proxy credential');

		$this->store($this->readingBroker(new \stdClass()))->read(credentialId: 'cred-1');
	}//end testAProxyCredentialIsRefused()

	/**
	 * Secrets that do not hold a usable pair.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function unusableSecrets(): array {
		return [
			'not json' => ['plain-token'],
			'json scalar' => ['"token"'],
			'no refresh token' => ['{"accessToken":"a"}'],
			'no access token' => ['{"refreshToken":"r"}'],
			'empty access token' => ['{"accessToken":"","refreshToken":"r"}'],
			'empty refresh token' => ['{"accessToken":"a","refreshToken":""}'],
			'numeric access token' => ['{"accessToken":1,"refreshToken":"r"}'],
			'numeric refresh token' => ['{"accessToken":"a","refreshToken":2}'],
		];
	}//end unusableSecrets()

	/**
	 * A secret without a usable pair is refused.
	 *
	 * @param string $secret The stored secret.
	 *
	 * @return void
	 */
	#[DataProvider('unusableSecrets')]
	public function testASecretWithoutAUsablePairIsRefused(string $secret): void {
		$this->expectException(PassworkSessionException::class);
		$this->expectExceptionMessage('must hold a JSON object with accessToken and refreshToken');

		BrokerPassworkCredentialStore::decode(secret: $secret);
	}//end testASecretWithoutAUsablePairIsRefused()

	/**
	 * A broker that cannot rewrite in place is refused before anything is written.
	 *
	 * @return void
	 */
	public function testABrokerThatCannotRewriteIsRefused(): void {
		$this->expectException(PassworkSessionException::class);
		$this->expectExceptionMessage('cannot rewrite a credential in place');

		$this->store(new \stdClass())->write(credentialId: 'cred-1', pair: ['accessToken' => 'a', 'refreshToken' => 'r']);
	}//end testABrokerThatCannotRewriteIsRefused()

	/**
	 * A rewrite sends only the pair, for integriq, to the named credential.
	 *
	 * @return void
	 */
	public function testARewriteSendsOnlyThePair(): void {
		$broker = new class() {
			/**
			 * The request seen.
			 *
			 * @var InjectableSecretRequest|null
			 */
			public ?InjectableSecretRequest $request = null;

			/**
			 * The value seen.
			 *
			 * @var string
			 */
			public string $value = '';

			/**
			 * Rewrite an inject-only credential.
			 *
			 * @param InjectableSecretRequest $request The request.
			 * @param string $value The new value.
			 *
			 * @return void
			 */
			public function rewriteInjectable(InjectableSecretRequest $request, string $value): void {
				$this->request = $request;
				$this->value = $value;
			}//end rewriteInjectable()
		};

		$this->store($broker)->write(credentialId: 'cred-2', pair: ['accessToken' => 'a-2', 'refreshToken' => 'r-2', 'other' => 'x']);

		$this->assertSame('cred-2', $broker->request?->credentialId);
		$this->assertSame(BrokeredCallServiceInterface::APP_ID, $broker->request?->appId);
		$this->assertSame('{"accessToken":"a-2","refreshToken":"r-2"}', $broker->value);
	}//end testARewriteSendsOnlyThePair()

	/**
	 * A failed rewrite is reported by class, never by its message.
	 *
	 * @return void
	 */
	public function testAFailedRewriteIsReportedByClassOnly(): void {
		$broker = new class() {
			/**
			 * Rewrite an inject-only credential.
			 *
			 * @param InjectableSecretRequest $request The request.
			 * @param string $value The new value.
			 *
			 * @return void
			 */
			public function rewriteInjectable(InjectableSecretRequest $request, string $value): void {
				throw new RuntimeException('secret-detail');
			}//end rewriteInjectable()
		};

		$this->expectException(PassworkSessionException::class);
		$this->expectExceptionMessage('The credential write failed (RuntimeException).');

		$this->store($broker)->write(credentialId: 'cred-3', pair: ['accessToken' => 'a', 'refreshToken' => 'r']);
	}//end testAFailedRewriteIsReportedByClassOnly()
}//end class
