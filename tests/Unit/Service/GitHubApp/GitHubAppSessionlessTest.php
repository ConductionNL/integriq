<?php

/**
 * Tests for the sessionless App credential read and webhook signature check through OpenRegister.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Credential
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

namespace OCA\Integriq\Tests\Unit\Service\GitHubApp;

use OCA\Integriq\Exception\DsoSignatureException;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\SessionlessCredentials;
use OCA\Integriq\Service\Dso\DsoAccountRights;
use OCA\Integriq\Service\Dso\DsoConnection;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialReader;
use OCA\Integriq\Service\Intake\WebhookConnection;
use OCA\Integriq\Service\Intake\WebhookProfile;
use OCA\Integriq\Service\WebhookSignatureService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * REQ-GHA-008: a personal App credential is read, and GitHub's signature verified, with no session.
 */
final class GitHubAppSessionlessTest extends TestCase {
	/**
	 * The App credential as the conversion stores it.
	 */
	private const APP_JSON = '{"appId":"1","installationId":"2","privateKeyPem":"pem-fixture","webhookSecret":"whsec-fixture"}';

	/**
	 * Every call the fakes saw, in order.
	 *
	 * @var list<array<int, mixed>>
	 */
	private array $calls = [];

	/**
	 * Whether the fake system operation is running.
	 *
	 * @var bool
	 */
	private bool $inSystem = false;

	/**
	 * Scenario "The poll job reads a personal App credential with no session".
	 *
	 * @return void
	 */
	public function testABackgroundReadWithNoSessionResolvesThroughOpenRegister(): void {
		$reader = new GitHubAppCredentialReader(container: $this->container(user: null, access: $this->legacyAccess()));

		$credential = $reader->read(credentialId: 'cred-1');

		$this->assertSame(expected: 'pem-fixture', actual: $credential['privateKeyPem']);
		$this->assertSame(expected: [['resolveForSystemOperation', 'cred-1', 'integriq', 'github-app', true]], actual: $this->calls);
	}//end testABackgroundReadWithNoSessionResolvesThroughOpenRegister()

	/**
	 * With a session the broker's session path answers and OpenRegister's system path is not used.
	 *
	 * @return void
	 */
	public function testASessionKeepsTheSessionPath(): void {
		$user   = $this->createMock(originalClassName: IUser::class);
		$reader = new GitHubAppCredentialReader(container: $this->container(user: $user, access: $this->legacyAccess()));

		$this->assertSame(expected: '1', actual: $reader->read(credentialId: 'cred-1')['appId']);
		$this->assertSame(expected: [['resolveInjectable', 'cred-1', 'integriq']], actual: $this->calls);
	}//end testASessionKeepsTheSessionPath()

	/**
	 * A refusal by OpenRegister names the problem, never the secret.
	 *
	 * @return void
	 */
	public function testARefusedBackgroundReadNamesNoSecret(): void {
		$reader = new GitHubAppCredentialReader(container: $this->container(user: null, access: $this->legacyAccess()));

		try {
			$reader->read(credentialId: 'unknown');
			$this->fail(message: 'A refused read must throw.');
		} catch (RuntimeException $exception) {
			$this->assertStringContainsString(needle: 'could not be read', haystack: $exception->getMessage());
			$this->assertStringNotContainsString(needle: 'pem-fixture', haystack: $exception->getMessage());
		}
	}//end testARefusedBackgroundReadNamesNoSecret()

	/**
	 * Scenario "Without the OpenRegister API nothing changes": the session path, with the reason logged.
	 *
	 * @return void
	 */
	public function testWithoutTheApiTheSessionPathIsUsedAndTheReasonLogged(): void {
		$sessionless = $this->createMock(originalClassName: SessionlessCredentials::class);
		$sessionless->method('unavailableReason')->willReturn(SessionlessCredentials::NO_API);
		$sessionless->expects($this->never())->method('resolve');
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains(string: 'openregister#16509'));

		$container = $this->container(user: null, access: $this->legacyAccess());
		$reader    = new GitHubAppCredentialReader(container: $container, sessionless: $sessionless, logger: $logger);

		$this->assertSame(expected: '2', actual: $reader->read(credentialId: 'cred-1')['installationId']);
		$this->assertSame(expected: [['resolveInjectable', 'cred-1', 'integriq']], actual: $this->calls);
	}//end testWithoutTheApiTheSessionPathIsUsedAndTheReasonLogged()

	/**
	 * OpenRegister's SystemOperationCredentials, with plain string arguments (openregister#16509).
	 *
	 * @return void
	 */
	public function testSystemOperationCredentialsIsServed(): void {
		$sessionless = new SessionlessCredentials(container: $this->container(user: null, access: $this->legacyAccess()), logger: new NullLogger());
		$body        = '{"action":"opened"}';

		$this->assertSame(expected: self::APP_JSON, actual: $sessionless->resolve(credentialId: 'cred-1', purpose: 'github-app'));
		$signed = self::delivery(body: $body, signature: self::sign(body: $body));
		$this->assertTrue(condition: $sessionless->verifyGitHub(credentialId: 'cred-1', delivery: $signed));
		$this->assertSame(
			expected: [
				['resolveForSystemOperation', 'cred-1', 'integriq', 'github-app', true],
				['verifyWebhookSignature', 'cred-1', 'integriq', 'github', true],
			],
			actual: $this->calls
		);
	}//end testSystemOperationCredentialsIsServed()

	/**
	 * Scenario "A delivery signed with the App's webhook secret is accepted": OpenRegister compares it
	 * inside a system operation; a wrong signature is refused, and the secret is never logged.
	 *
	 * @return void
	 */
	public function testOpenRegisterVerifiesTheGitHubSignature(): void {
		$logger      = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->never())->method($this->anything());
		$sessionless = new SessionlessCredentials(container: $this->container(user: null, access: $this->legacyAccess()), logger: $logger);
		$body        = '{"action":"opened"}';

		$wrong       = 'sha256='.hash_hmac('sha256', $body, 'wrong');
		$signed = self::delivery(body: $body, signature: self::sign(body: $body));
		$this->assertTrue(condition: $sessionless->verifyGitHub(credentialId: 'cred-1', delivery: $signed));
		$this->assertFalse(condition: $sessionless->verifyGitHub(credentialId: 'cred-1', delivery: self::delivery(body: $body, signature: $wrong)));
		$this->assertSame(expected: ['verifyWebhookSignature', 'cred-1', 'integriq', 'github', true], actual: $this->calls[0]);
	}//end testOpenRegisterVerifiesTheGitHubSignature()

	/**
	 * A session, or no system-operation scope, refuses the check with a logged reason and no secret.
	 *
	 * @return void
	 */
	public function testARefusedCheckIsFalseWithAReasonAndNoSecret(): void {
		$lines  = [];
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(
			static function (string $message) use (&$lines): void {
				$lines[] = $message;
			}
		);
		$body    = '{"a":1}';
		$user    = $this->createMock(originalClassName: IUser::class);
		$session = new SessionlessCredentials(container: $this->container(user: $user, access: $this->legacyAccess()), logger: $logger);
		$this->assertSame(expected: 'a user session is present', actual: $session->unavailableReason());
		$signed = self::delivery(body: $body, signature: self::sign(body: $body));
		$this->assertFalse(condition: $session->verifyGitHub(credentialId: 'cred-1', delivery: $signed));

		$broken = $this->createMock(originalClassName: ContainerInterface::class);
		$broken->method('get')->willThrowException(new RuntimeException('none'));
		$noScope = new SessionlessCredentials(container: $broken, logger: $logger);
		$this->assertFalse(condition: $noScope->verifyGitHub(credentialId: 'cred-1', delivery: self::delivery(body: $body, signature: 'x')));

		$this->assertCount(expectedCount: 2, haystack: $lines);
		$this->assertStringContainsString(needle: 'a user session is present', haystack: $lines[0]);
		$this->assertStringNotContainsString(needle: 'whsec-fixture', haystack: implode(' ', $lines));
		$this->assertSame(expected: [], actual: $this->calls);
	}//end testARefusedCheckIsFalseWithAReasonAndNoSecret()

	/**
	 * The webhook receiver hands a GitHub consumer that names a credential to OpenRegister: a good
	 * signature passes, a bad one is a signature refusal (401), and the stored-secret check is skipped.
	 *
	 * @return void
	 */
	public function testTheReceiverVerifiesABrokerHeldSecretThroughOpenRegister(): void {
		$trust       = ['scheme' => 'github', 'credentialRef' => 'cred-1', 'header' => 'X-Hub-Signature-256'];
		$signatures  = $this->createMock(originalClassName: WebhookSignatureService::class);
		$signatures->expects($this->never())->method('verify');
		$sessionless = new SessionlessCredentials(container: $this->container(user: null, access: $this->legacyAccess()), logger: new NullLogger());
		$body        = '{"action":"opened"}';

		$identity = $this->receiver(trust: $trust, signatures: $signatures, sessionless: $sessionless)
			->authenticate(profile: self::profile(), rawBody: $body, headerOf: static fn (string $name): string => self::sign(body: $body));
		$this->assertSame(expected: 'consumer-1', actual: $identity->consumerUuid);

		$this->expectException(exception: DsoSignatureException::class);
		$this->receiver(trust: $trust, signatures: $signatures, sessionless: $sessionless)
			->authenticate(profile: self::profile(), rawBody: $body, headerOf: static fn (string $name): string => 'sha256=bad');
	}//end testTheReceiverVerifiesABrokerHeldSecretThroughOpenRegister()

	/**
	 * On an OpenRegister without the sessionless API (2.2.0-beta.6 on), a consumer that relies on the broker-held
	 * secret refuses even a correctly signed delivery (401), and the stored-secret check is not reached.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegistersSessionlessApiABrokerHeldSecretRefuses(): void {
		$trust       = ['scheme' => 'github', 'credentialRef' => 'cred-1', 'header' => 'X-Hub-Signature-256'];
		$signatures  = $this->createMock(originalClassName: WebhookSignatureService::class);
		$signatures->expects($this->never())->method('verify');
		$sessionless = new SessionlessCredentials(
			container: $this->container(user: null, access: $this->legacyAccess()),
			logger: new NullLogger(),
			credentialsClass: 'OCA\\OpenRegister\\Service\\Credential\\NoSuchSystemOperationCredentials'
		);
		$body        = '{"action":"opened"}';

		$this->expectException(exception: DsoSignatureException::class);
		try {
			$this->receiver(trust: $trust, signatures: $signatures, sessionless: $sessionless)
				->authenticate(profile: self::profile(), rawBody: $body, headerOf: static fn (string $name): string => self::sign(body: $body));
		} finally {
			$this->assertSame(expected: [], actual: $this->calls);
		}
	}//end testWithoutOpenRegistersSessionlessApiABrokerHeldSecretRefuses()

	/**
	 * A consumer that still holds its own secret keeps the stored-secret check when OpenRegister cannot verify.
	 *
	 * @return void
	 */
	public function testAStoredSecretIsUsedWhenOpenRegisterCannotVerify(): void {
		$trust       = ['scheme' => 'github', 'credentialRef' => 'cred-1', 'secret' => 's', 'header' => 'X-Hub-Signature-256'];
		$sessionless = $this->createMock(originalClassName: SessionlessCredentials::class);
		$sessionless->method('unavailableReason')->willReturn(SessionlessCredentials::NO_API);
		$sessionless->expects($this->never())->method('verifyGitHub');
		$seen       = [];
		$signatures = $this->createMock(originalClassName: WebhookSignatureService::class);
		$signatures->method('verify')->willReturnCallback(
			static function (string $rawBody, string $headerValue, array $config) use (&$seen): bool {
				$seen = $config;

				return true;
			}
		);

		$this->receiver(trust: $trust, signatures: $signatures, sessionless: $sessionless)
			->authenticate(profile: self::profile(), rawBody: '{}', headerOf: static fn (string $name): string => 'sha256=x');
		$this->assertSame(expected: ['scheme' => 'github', 'secret' => 's', 'toleranceSeconds' => 300], actual: $seen);
	}//end testAStoredSecretIsUsedWhenOpenRegisterCannotVerify()

	/**
	 * The GitHub signature header for a body under the fixture secret.
	 *
	 * @param string $body The raw body.
	 *
	 * @return string
	 */
	private static function sign(string $body): string {
		return 'sha256='.hash_hmac('sha256', $body, 'whsec-fixture');
	}//end sign()

	/**
	 * A delivery as the receiver hands it over.
	 *
	 * @param string $body      The raw body.
	 * @param string $signature The X-Hub-Signature-256 value.
	 *
	 * @return array{payload: string, signature: string}
	 */
	private static function delivery(string $body, string $signature): array {
		return ['payload' => $body, 'signature' => $signature];
	}//end delivery()

	/**
	 * The GitHub issues webhook profile.
	 *
	 * @return WebhookProfile
	 */
	private static function profile(): WebhookProfile {
		return new WebhookProfile(authorizationType: 'github-issues-webhook', channel: 'github', label: 'GitHub issues', schema: 'case');
	}//end profile()

	/**
	 * A receiver whose one consumer has the given trust, an enabled account and every right.
	 *
	 * @param array<string, mixed>        $trust       The consumer's trust settings.
	 * @param WebhookSignatureService     $signatures  The stored-secret check.
	 * @param SessionlessCredentials|null $sessionless OpenRegister's check.
	 *
	 * @return WebhookConnection
	 */
	private function receiver(array $trust, WebhookSignatureService $signatures, ?SessionlessCredentials $sessionless): WebhookConnection {
		$consumer = new ObjectEntity();
		$consumer->setUuid('consumer-1');
		$consumer->setObject(['userId' => 'bot', 'authorizationConfiguration' => $trust]);
		$connections = $this->createMock(originalClassName: DsoConnection::class);
		$connections->method('findConsumers')->willReturn([$consumer]);
		$user = $this->createMock(originalClassName: IUser::class);
		$user->method('getUID')->willReturn('bot');
		$user->method('isEnabled')->willReturn(true);
		$users = $this->createMock(originalClassName: IUserManager::class);
		$users->method('get')->willReturn($user);
		$rights = $this->createMock(originalClassName: DsoAccountRights::class);
		$rights->method('missing')->willReturn([]);

		return new WebhookConnection(
			consumers: $connections,
			signatureService: $signatures,
			userManager: $users,
			rights: $rights,
			sessionless: $sessionless
		);
	}//end receiver()

	/**
	 * A container with a session (or none), OpenRegister's entry point, a system-operation scope and the session broker.
	 *
	 * @param IUser|null $user   The signed-in user, or null for none.
	 * @param object     $access OpenRegister's entry point.
	 *
	 * @return ContainerInterface
	 */
	private function container(?IUser $user, object $access): ContainerInterface {
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$map = [
			IUserSession::class                         => $session,
			SessionlessCredentials::CREDENTIALS_CLASS   => $access,
			SessionlessCredentials::CONTEXT_CLASS       => $this->context(),
			BrokeredCallService::BROKER_CLASS           => $this->sessionBroker(),
		];
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $id): mixed => $map[$id] ?? throw new RuntimeException('no '.$id));

		return $container;
	}//end container()

	/**
	 * A system-operation scope that marks the test as inside one while it runs.
	 *
	 * @return object
	 */
	private function context(): object {
		$inSystem = &$this->inSystem;

		return new class($inSystem) {
			/**
			 * @param bool $inSystem Whether the scope is running.
			 */
			public function __construct(private bool &$inSystem) {
			}

			/**
			 * @param callable $operation The operation.
			 *
			 * @return mixed
			 */
			public function run(callable $operation): mixed {
				$this->inSystem = true;
				try {
					return $operation();
				} finally {
					$this->inSystem = false;
				}
			}
		};
	}//end context()


	/**
	 * OpenRegister's SystemOperationCredentials, with plain string arguments.
	 *
	 * @return object
	 */
	private function legacyAccess(): object {
		$test = $this;

		return new class($test) {
			/**
			 * @param GitHubAppSessionlessTest $test The test, which records the calls.
			 */
			public function __construct(private readonly GitHubAppSessionlessTest $test) {
			}

			/**
			 * @param string $credentialId The credential.
			 * @param string $appId        The app.
			 * @param string $purpose      The audit purpose.
			 *
			 * @return string|null
			 */
			public function resolveForSystemOperation(string $credentialId, string $appId, string $purpose): ?string {
				$this->test->record(call: ['resolveForSystemOperation', $credentialId, $appId, $purpose, $this->test->inSystem()]);

				return $this->test->secretOf(credentialId: $credentialId);
			}

			/**
			 * @param string                $credentialId The credential.
			 * @param string                $appId        The app.
			 * @param string                $scheme       The scheme.
			 * @param string                $payload      The raw body.
			 * @param array<string, string> $headers      The headers.
			 *
			 * @return bool
			 */
			public function verifyWebhookSignature(string $credentialId, string $appId, string $scheme, string $payload, array $headers): bool {
				$this->test->record(call: ['verifyWebhookSignature', $credentialId, $appId, $scheme, $this->test->inSystem()]);

				return $this->test->signed(payload: $payload, signature: (string) ($headers['X-Hub-Signature-256'] ?? ''));
			}
		};
	}//end legacyAccess()

	/**
	 * The broker's session path.
	 *
	 * @return object
	 */
	private function sessionBroker(): object {
		$test = $this;

		return new class($test) {
			/**
			 * @param GitHubAppSessionlessTest $test The test, which records the calls.
			 */
			public function __construct(private readonly GitHubAppSessionlessTest $test) {
			}

			/**
			 * @param string $credentialId The credential.
			 * @param string $appId        The app.
			 *
			 * @return string|null
			 */
			public function resolveInjectable(string $credentialId, string $appId): ?string {
				$this->test->record(call: ['resolveInjectable', $credentialId, $appId]);

				return $this->test->secretOf(credentialId: $credentialId);
			}
		};
	}//end sessionBroker()

	/**
	 * Record one call to a fake.
	 *
	 * @param array<int, mixed> $call The call.
	 *
	 * @return void
	 */
	public function record(array $call): void {
		$this->calls[] = $call;
	}//end record()

	/**
	 * Whether the fake system operation is running.
	 *
	 * @return bool
	 */
	public function inSystem(): bool {
		return $this->inSystem;
	}//end inSystem()

	/**
	 * The stored App for cred-1; any other id is refused, as OpenRegister refuses an unknown credential.
	 *
	 * @param string $credentialId The credential.
	 *
	 * @return string
	 */
	public function secretOf(string $credentialId): string {
		if ($credentialId !== 'cred-1') {
			throw new RuntimeException('Request not permitted');
		}

		return self::APP_JSON;
	}//end secretOf()

	/**
	 * Whether a signature matches the payload under the App's webhook secret.
	 *
	 * @param string $payload   The raw body.
	 * @param string $signature The header value.
	 *
	 * @return bool
	 */
	public function signed(string $payload, string $signature): bool {
		return hash_equals(self::sign(body: $payload), $signature);
	}//end signed()
}//end class
