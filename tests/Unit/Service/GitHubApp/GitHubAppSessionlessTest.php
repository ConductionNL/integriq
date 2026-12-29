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
use OCA\Integriq\Service\Dso\DsoAccountRights;
use OCA\Integriq\Service\Dso\DsoConnection;
use OCA\Integriq\Service\AppRegistration\AppRegistrationReader;
use OCA\Integriq\Service\Intake\BrokerSignatureCheck;
use OCA\Integriq\Service\Intake\WebhookConnection;
use OCA\Integriq\Service\Intake\WebhookProfile;
use OCA\Integriq\Service\WebhookSignatureService;
use OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Doubles\FakeSystemOperation;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Integrations\HmacCheck;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * REQ-GHA-008: a personal App credential is read, and GitHub's signature verified, with no session.
 */
final class GitHubAppSessionlessTest extends TestCase {
	/**
	 * A contract name no OpenRegister serves: how an OpenRegister without the broker contracts looks.
	 */
	private const NO_SUCH_CONTRACT = 'OCA\\OpenRegister\\Kernel\\Contracts\\Integrations\\NoSuchContract';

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
	 * Scenario "The poll job reads a personal App credential with no session".
	 *
	 * @return void
	 */
	public function testABackgroundReadWithNoSessionResolvesThroughOpenRegister(): void {
		$reader = new AppRegistrationReader(container: $this->container(user: null, access: $this->brokerContracts()));

		$credential = $reader->read(credentialId: 'cred-1');

		$this->assertSame(expected: 'pem-fixture', actual: $credential['privateKeyPem']);
		$this->assertSame(expected: [['contractResolve', 'cred-1', 'integriq', 'owner-1']], actual: $this->calls);
	}//end testABackgroundReadWithNoSessionResolvesThroughOpenRegister()

	/**
	 * With a session the broker's session path answers and OpenRegister's system path is not used.
	 *
	 * @return void
	 */
	public function testASessionKeepsTheSessionPath(): void {
		$user   = $this->createMock(originalClassName: IUser::class);
		$reader = new AppRegistrationReader(container: $this->container(user: $user, access: $this->brokerContracts()));

		$this->assertSame(expected: '1', actual: $reader->read(credentialId: 'cred-1')['appId']);
		$this->assertSame(expected: [['resolveInjectable', 'cred-1', 'integriq']], actual: $this->calls);
	}//end testASessionKeepsTheSessionPath()

	/**
	 * A refusal by OpenRegister names the problem, never the secret.
	 *
	 * @return void
	 */
	public function testARefusedBackgroundReadNamesNoSecret(): void {
		$reader = new AppRegistrationReader(container: $this->container(user: null, access: $this->brokerContracts()));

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
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains(string: 'no sessionless credential contract'));

		$container = $this->container(user: null, access: $this->brokerContracts());
		$reader    = new AppRegistrationReader(container: $container, logger: $logger, contract: self::NO_SUCH_CONTRACT);

		$this->assertSame(expected: '2', actual: $reader->read(credentialId: 'cred-1')['installationId']);
		$this->assertSame(expected: [['resolveInjectable', 'cred-1', 'integriq']], actual: $this->calls);
	}//end testWithoutTheApiTheSessionPathIsUsedAndTheReasonLogged()

	/**
	 * OpenRegister's broker contracts serve both uses, as the credential's owner.
	 *
	 * @return void
	 */
	public function testTheBrokerContractsServeBothUses(): void {
		$container = $this->container(user: null, access: $this->brokerContracts());
		$body      = '{"action":"opened"}';

		$reader    = new AppRegistrationReader(container: $container);

		$this->assertSame(expected: 'pem-fixture', actual: $reader->read(credentialId: 'cred-1')['privateKeyPem']);
		$this->assertTrue(condition: $this->brokerCheck(container: $container, body: $body, signature: self::sign(body: $body)));
		$this->assertSame(
			expected: [
				['contractResolve', 'cred-1', 'integriq', 'owner-1'],
				['verifyHmac', 'cred-1', 'integriq', 'owner-1', 'jsonMember:webhookSecret'],
			],
			actual: $this->calls
		);
	}//end testTheBrokerContractsServeBothUses()

	/**
	 * Scenario "A delivery signed with the App's webhook secret is accepted": OpenRegister's broker compares it
	 * as the credential's owner; a wrong signature is refused, and the secret is never logged.
	 *
	 * @return void
	 */
	public function testOpenRegisterVerifiesTheGitHubSignature(): void {
		$logger    = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->never())->method($this->anything());
		$container = $this->container(user: null, access: $this->brokerContracts());
		$body      = '{"action":"opened"}';

		$wrong = 'sha256='.hash_hmac('sha256', $body, 'wrong');
		$this->assertTrue(condition: $this->brokerCheck(container: $container, body: $body, signature: self::sign(body: $body), logger: $logger));
		$this->assertFalse(condition: $this->brokerCheck(container: $container, body: $body, signature: $wrong, logger: $logger));
		$this->assertSame(expected: ['verifyHmac', 'cred-1', 'integriq', 'owner-1', 'jsonMember:webhookSecret'], actual: $this->calls[0]);
	}//end testOpenRegisterVerifiesTheGitHubSignature()

	/**
	 * A session, or no broker, refuses the check with a logged reason and no secret.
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
		$body = '{"a":1}';
		$user = $this->createMock(originalClassName: IUser::class);
		$session = $this->container(user: $user, access: $this->brokerContracts());
		$this->assertFalse(condition: $this->brokerCheck(container: $session, body: $body, signature: self::sign(body: $body), logger: $logger));

		$broken = $this->createMock(originalClassName: ContainerInterface::class);
		$broken->method('get')->willThrowException(new RuntimeException('none'));
		$this->assertFalse(condition: $this->brokerCheck(container: $broken, body: $body, signature: 'x', logger: $logger));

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
		$container   = $this->container(user: null, access: $this->brokerContracts());
		$body        = '{"action":"opened"}';

		$identity = $this->receiver(trust: $trust, signatures: $signatures, container: $container)
			->authenticate(profile: self::profile(), rawBody: $body, headerOf: static fn (string $name): string => self::sign(body: $body));
		$this->assertSame(expected: 'consumer-1', actual: $identity->consumerUuid);

		$this->expectException(exception: DsoSignatureException::class);
		$this->receiver(trust: $trust, signatures: $signatures, container: $container)
			->authenticate(profile: self::profile(), rawBody: $body, headerOf: static fn (string $name): string => 'sha256=bad');
	}//end testTheReceiverVerifiesABrokerHeldSecretThroughOpenRegister()

	/**
	 * On an OpenRegister without the broker contracts, a consumer that relies on the broker-held
	 * secret refuses even a correctly signed delivery (401), and the stored-secret check is not reached.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegistersSessionlessApiABrokerHeldSecretRefuses(): void {
		$trust       = ['scheme' => 'github', 'credentialRef' => 'cred-1', 'header' => 'X-Hub-Signature-256'];
		$signatures  = $this->createMock(originalClassName: WebhookSignatureService::class);
		$signatures->expects($this->never())->method('verify');
		$container   = $this->container(user: null, access: $this->brokerContracts());
		$body        = '{"action":"opened"}';

		$this->expectException(exception: DsoSignatureException::class);
		try {
			$this->receiver(trust: $trust, signatures: $signatures, container: $container, hmacContract: self::NO_SUCH_CONTRACT)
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
		$container   = $this->container(user: null, access: $this->brokerContracts());
		$seen       = [];
		$signatures = $this->createMock(originalClassName: WebhookSignatureService::class);
		$signatures->method('verify')->willReturnCallback(
			static function (string $rawBody, string $headerValue, array $config) use (&$seen): bool {
				$seen = $config;

				return true;
			}
		);

		$this->receiver(trust: $trust, signatures: $signatures, container: $container, hmacContract: self::NO_SUCH_CONTRACT)
			->authenticate(profile: self::profile(), rawBody: '{}', headerOf: static fn (string $name): string => 'sha256=x');
		$this->assertSame(expected: ['scheme' => 'github', 'secret' => 's', 'toleranceSeconds' => 300], actual: $seen);
		$this->assertSame(expected: [], actual: $this->calls);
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
	 * The GitHub issues webhook profile.
	 *
	 * @return WebhookProfile
	 */
	private static function profile(): WebhookProfile {
		return new WebhookProfile(authorizationType: 'github-issues-webhook', channel: 'github', label: 'GitHub issues', schema: 'case');
	}//end profile()

	/**
	 * Whether a receiver that leaves the decision to OpenRegister accepts a GitHub delivery for cred-1.
	 *
	 * @param ContainerInterface   $container The container the receiver asks.
	 * @param string               $body      The raw body.
	 * @param string               $signature The X-Hub-Signature-256 header.
	 * @param LoggerInterface|null $logger    The receiver's log.
	 *
	 * @return bool
	 */
	private function brokerCheck(ContainerInterface $container, string $body, string $signature, ?LoggerInterface $logger=null): bool {
		$trust      = ['scheme' => 'github', 'credentialRef' => 'cred-1', 'header' => 'X-Hub-Signature-256'];
		$signatures = $this->createMock(originalClassName: WebhookSignatureService::class);
		$signatures->expects($this->never())->method('verify');

		try {
			$this->receiver(trust: $trust, signatures: $signatures, container: $container, logger: $logger)
				->authenticate(profile: self::profile(), rawBody: $body, headerOf: static fn (string $name): string => $signature);
		} catch (DsoSignatureException) {
			return false;
		}

		return true;
	}//end brokerCheck()

	/**
	 * The container, also serving the given log (or none).
	 *
	 * @param ContainerInterface   $container The container.
	 * @param LoggerInterface|null $logger    The log to serve, or null to serve none.
	 *
	 * @return ContainerInterface
	 */
	private static function withLogger(ContainerInterface $container, ?LoggerInterface $logger): ContainerInterface {
		return new class($container, $logger) implements ContainerInterface {
			/**
			 * @param ContainerInterface   $inner  The container.
			 * @param LoggerInterface|null $logger The log.
			 */
			public function __construct(private readonly ContainerInterface $inner, private readonly ?LoggerInterface $logger) {
			}

			/**
			 * @param string $id The service id.
			 *
			 * @return mixed
			 */
			public function get(string $id): mixed {
				if ($id === LoggerInterface::class && $this->logger !== null) {
					return $this->logger;
				}

				return $this->inner->get($id);
			}

			/**
			 * @param string $id The service id.
			 *
			 * @return bool
			 */
			public function has(string $id): bool {
				return ($id === LoggerInterface::class && $this->logger !== null) || $this->inner->has($id);
			}
		};
	}//end withLogger()

	/**
	 * A receiver whose one consumer has the given trust, an enabled account and every right.
	 *
	 * @param array<string, mixed>        $trust       The consumer's trust settings.
	 * @param WebhookSignatureService     $signatures  The stored-secret check.
	 * @param ContainerInterface|null     $container    Serves OpenRegister's check; none leaves only the stored secret.
	 * @param LoggerInterface|null        $logger       The receiver's log.
	 * @param string                      $hmacContract The HMAC contract name the receiver asks for.
	 *
	 * @return WebhookConnection
	 */
	private function receiver(
		array $trust,
		WebhookSignatureService $signatures,
		?ContainerInterface $container,
		?LoggerInterface $logger=null,
		string $hmacContract=BrokerSignatureCheck::HMAC_CONTRACT
	): WebhookConnection {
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

		$brokerCheck = null;
		if ($container !== null) {
			$brokerCheck = new BrokerSignatureCheck(container: self::withLogger(container: $container, logger: $logger), hmacContract: $hmacContract);
		}

		return new WebhookConnection(
			consumers: $connections,
			signatureService: $signatures,
			userManager: $users,
			rights: $rights,
			brokerCheck: $brokerCheck
		);
	}//end receiver()

	/**
	 * A container with a session (or none), OpenRegister's broker contracts, the credential objects, their owners and the session broker.
	 *
	 * @param IUser|null $user   The signed-in user, or null for none.
	 * @param object     $access OpenRegister's broker contracts.
	 *
	 * @return ContainerInterface
	 */
	private function container(?IUser $user, object $access): ContainerInterface {
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$map = [
			IUserSession::class                         => $session,
			BrokerSignatureCheck::HMAC_CONTRACT         => $access,
			BrokeredCallService::INJECTION_CONTRACT     => $access,
			BrokeredCallService::BROKER_CLASS           => $this->sessionBroker(),
			ObjectService::class                        => $this->credentialObjects(),
			IUserManager::class                         => $this->owners(),
		];
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $id): mixed => $map[$id] ?? throw new RuntimeException('no '.$id));

		return $container;
	}//end container()

	/**
	 * OpenRegister's broker contracts: the HMAC check and the inject-only resolve.
	 *
	 * @return object
	 */
	private function brokerContracts(): object {
		$test = $this;

		return new class($test) {
			/**
			 * @param GitHubAppSessionlessTest $test The test, which records the calls.
			 */
			public function __construct(private readonly GitHubAppSessionlessTest $test) {
			}

			/**
			 * @param string      $credentialId The credential.
			 * @param string      $appId        The app.
			 * @param string|null $actingUserId The asserted owner.
			 *
			 * @return string|null
			 */
			public function resolveInjectable(string $credentialId, string $appId, ?string $actingUserId=null): ?string {
				$this->test->record(call: ['contractResolve', $credentialId, $appId, $actingUserId]);

				return $this->test->secretOf(credentialId: $credentialId);
			}

			/**
			 * @param HmacCheck $check The check.
			 *
			 * @return bool
			 */
			public function verifyHmac(HmacCheck $check): bool {
				$this->test->record(call: ['verifyHmac', $check->credentialId, $check->appId, $check->actingUserId, $check->signature->scheme->secretSelector]);

				return FakeSystemOperation::hmacMatches(signature: $check->signature, stored: $this->test->secretOf(credentialId: $check->credentialId));
			}
		};
	}//end brokerContracts()

	/**
	 * OpenRegister's object service, answering every credential object as owned by owner-1.
	 *
	 * @return ObjectService
	 */
	private function credentialObjects(): ObjectService {
		$credential = new ObjectEntity();
		$credential->setOwner('owner-1');
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('find')->willReturn($credential);

		return $objects;
	}//end credentialObjects()

	/**
	 * A user manager in which owner-1 is an enabled user.
	 *
	 * @return IUserManager
	 */
	private function owners(): IUserManager {
		$owner = $this->createMock(originalClassName: IUser::class);
		$owner->method('isEnabled')->willReturn(true);
		$users = $this->createMock(originalClassName: IUserManager::class);
		$users->method('get')->willReturn($owner);

		return $users;
	}//end owners()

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
