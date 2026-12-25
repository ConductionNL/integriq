<?php

/**
 * Unit tests for BrokeredCallService (source-broker-credentials).
 *
 * Covers REQ-SBC-001 (credentialRef contract: shape validation, sibling-secret
 * rejection, name resolution 0/1/many), REQ-SBC-002 (request derivation,
 * PSR-7 adaptation, v1 scope guards), REQ-SBC-003 (acting-user threading with
 * reflection-based feature detection), and REQ-SBC-004 (soft-fail without a
 * broker, secret-free 403/502 mapping).
 *
 * The fake brokers below carry the EXACT request() signature verified against
 * openregister origin/development — FakeLegacyBroker without the acting-user
 * parameter, FakeActingUserBroker with it (the shape `credential-doriath-leaf`
 * ships).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Service\BrokeredCallConfigurationException;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\PerUserAccountNotConnectedException;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Credential\CredentialAccessDeniedException;
use OCA\OpenRegister\Service\Credential\CredentialUpstreamException;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Doubles\FakeSystemOperation;

/**
 * Testable subclass exposing the broker seams (class availability + resolution).
 */
class TestableBrokeredCallService extends BrokeredCallService {

	/**
	 * Whether the broker class should report as loadable.
	 *
	 * @var boolean
	 */
	public bool $brokerClassAvailable = true;

	/**
	 * The broker double returned by resolveBroker().
	 *
	 * @var object|null
	 */
	public ?object $brokerInstance = null;

	/**
	 * Overridden seam: broker class availability.
	 *
	 * @return boolean
	 */
	protected function isBrokerClassAvailable(): bool {
		return $this->brokerClassAvailable;
	}//end isBrokerClassAvailable()

	/**
	 * Overridden seam: broker resolution (never touches \OCP\Server in tests).
	 *
	 * @return object
	 */
	protected function resolveBroker(): object {
		if ($this->brokerInstance === null) {
			throw new BrokeredCallConfigurationException(
				message: 'credentialRef is configured but the OpenRegister credential broker could not be resolved.'
			);
		}

		return $this->brokerInstance;
	}//end resolveBroker()
}//end class

/**
 * Fake broker with the origin/development signature (NO acting-user parameter).
 */
class FakeLegacyBroker {

	/**
	 * Recorded request() invocations.
	 *
	 * @var array
	 */
	public array $calls = [];

	/**
	 * The array{status, headers, body} result to return.
	 *
	 * @var array
	 */
	public array $result = [
		'status' => 200,
		'headers' => ['X-Test' => ['1']],
		'body' => '{"ok":true}',
	];

	/**
	 * Optional exception thrown instead of returning.
	 *
	 * @var \Throwable|null
	 */
	public ?\Throwable $throwable = null;

	/**
	 * Mirror of CredentialBrokerService::request() on OR origin/development.
	 *
	 * @param string $credentialId The credential UUID.
	 * @param string $appId The calling app id.
	 * @param string $method The HTTP method.
	 * @param string $path The provider-relative path.
	 * @param array $headers Extra request headers.
	 * @param string|null $body Raw request body.
	 *
	 * @return array The upstream status/headers/body.
	 */
	public function request(
		string $credentialId,
		string $appId,
		string $method,
		string $path,
		array $headers = [],
		?string $body = null,
	): array {
		if ($this->throwable !== null) {
			throw $this->throwable;
		}

		$this->calls[] = [
			'credentialId' => $credentialId,
			'appId' => $appId,
			'method' => $method,
			'path' => $path,
			'headers' => $headers,
			'body' => $body,
		];

		return $this->result;
	}//end request()
}//end class

/**
 * Fake broker that holds a user's token and answers only through request(), the way the real one injects it.
 */
class FakeTokenHoldingBroker extends FakeLegacyBroker {

	/**
	 * The token the broker holds for the connected account.
	 *
	 * @var string
	 */
	public const TOKEN = 'eyJ0b2tlbi12YWx1ZS1mb3ItYWxpY2UifQ.never-leaves-the-broker';

	/**
	 * Every credential id a caller asked the raw secret for.
	 *
	 * @var array<int, string>
	 */
	public array $secretsAskedFor = [];

	/**
	 * The broker's resolveInjectable() shape: hands out the raw token.
	 *
	 * @param string      $credentialId         The credential UUID.
	 * @param string      $appId                The calling app id.
	 * @param string|null $actingUserId         The acting user.
	 * @param string|null $actingOrganisationId The acting organisation.
	 *
	 * @return string The token.
	 */
	public function resolveInjectable(string $credentialId, string $appId, ?string $actingUserId = null, ?string $actingOrganisationId = null): string {
		$this->secretsAskedFor[] = $credentialId;

		return self::TOKEN;
	}//end resolveInjectable()
}//end class

/**
 * Fake broker WITH the optional acting-user parameter (credential-doriath-leaf shape).
 */
class FakeActingUserBroker {

	/**
	 * Recorded request() invocations.
	 *
	 * @var array
	 */
	public array $calls = [];

	/**
	 * The array{status, headers, body} result to return.
	 *
	 * @var array
	 */
	public array $result = [
		'status' => 200,
		'headers' => [],
		'body' => '',
	];

	/**
	 * Optional exception thrown instead of returning.
	 *
	 * @var \Throwable|null
	 */
	public ?\Throwable $throwable = null;

	/**
	 * request() with the optional in-process acting-user parameter.
	 *
	 * @param string $credentialId The credential UUID.
	 * @param string $appId The calling app id.
	 * @param string $method The HTTP method.
	 * @param string $path The provider-relative path.
	 * @param array $headers Extra request headers.
	 * @param string|null $body Raw request body.
	 * @param string|null $actingUserId Acting user for in-process trusted callers.
	 *
	 * @return array The upstream status/headers/body.
	 */
	public function request(
		string $credentialId,
		string $appId,
		string $method,
		string $path,
		array $headers = [],
		?string $body = null,
		?string $actingUserId = null,
	): array {
		if ($this->throwable !== null) {
			throw $this->throwable;
		}

		$this->calls[] = [
			'credentialId' => $credentialId,
			'appId' => $appId,
			'method' => $method,
			'path' => $path,
			'headers' => $headers,
			'body' => $body,
			'actingUserId' => $actingUserId,
		];

		return $this->result;
	}//end request()
}//end class

/**
 * Fake broker exposing resolveInjectable() for the app-side injection path.
 */
class FakeInjectingBroker {

	/**
	 * Recorded resolveInjectable() invocations.
	 *
	 * @var array
	 */
	public array $resolveCalls = [];

	/**
	 * The secret to return from resolveInjectable() (null simulates a proxy credential).
	 *
	 * @var string|null
	 */
	public ?string $secret = 'VAULT-SECRET';

	/**
	 * When true, resolveInjectable() returns null (the credential is a proxy credential).
	 *
	 * @var boolean
	 */
	public bool $returnsNull = false;

	/**
	 * Optional exception thrown by resolveInjectable() instead of returning.
	 *
	 * @var \Throwable|null
	 */
	public ?\Throwable $throwable = null;

	/**
	 * request() with the optional in-process acting-user parameter (feature-detection).
	 *
	 * @param string $credentialId The credential UUID.
	 * @param string $appId The calling app id.
	 * @param string $method The HTTP method.
	 * @param string $path The provider-relative path.
	 * @param array $headers Extra request headers.
	 * @param string|null $body Raw request body.
	 * @param string|null $actingUserId Acting user for in-process trusted callers.
	 *
	 * @return array The upstream status/headers/body.
	 */
	public function request(
		string $credentialId,
		string $appId,
		string $method,
		string $path,
		array $headers = [],
		?string $body = null,
		?string $actingUserId = null,
	): array {
		return ['status' => 200, 'headers' => [], 'body' => ''];
	}//end request()

	/**
	 * Resolve an inject-only credential's raw secret (guards 1+2 in production).
	 *
	 * @param string $credentialId The credential UUID.
	 * @param string $appId The calling app id.
	 * @param string|null $actingUserId Acting user for sessionless in-process callers.
	 *
	 * @return string|null The raw secret, or null when the credential is a proxy credential.
	 */
	public function resolveInjectable(
		string $credentialId,
		string $appId,
		?string $actingUserId = null,
	): ?string {
		$this->resolveCalls[] = [
			'credentialId' => $credentialId,
			'appId' => $appId,
			'actingUserId' => $actingUserId,
		];

		if ($this->throwable !== null) {
			throw $this->throwable;
		}

		if ($this->returnsNull === true) {
			return null;
		}

		return $this->secret;
	}//end resolveInjectable()
}//end class

/**
 * Tests for the brokered (credentialRef) dispatch service.
 */
class BrokeredCallServiceTest extends TestCase {
	private const NIL_UUID = '00000000-0000-0000-0000-000000000000';

	/**
	 * @var TestableBrokeredCallService
	 */
	private TestableBrokeredCallService $service;

	/**
	 * @var ObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $objectService;

	/**
	 * @var IAppManager|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $appManager;

	/**
	 * @var IUserSession|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $userSession;

	/**
	 * @var IUserManager|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $userManager;

	/**
	 * @var LoggerInterface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $logger;

	/**
	 * Set up a service with a session user, an enabled openregister, and an
	 * existing credential owned by that user.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objectService = $this->createMock(ObjectService::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->appManager->method('isEnabledForUser')->willReturn(true);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userSession->method('getUser')->willReturn($user);

		// Default: the pinned owner "alice" resolves to an existing, enabled user.
		$this->userManager->method('get')->willReturnCallback(
			function (string $uid) {
				if ($uid === 'alice') {
					return $this->makeUser(uid: 'alice', enabled: true);
				}

				return null;
			}
		);

		$this->objectService->method('find')->willReturnCallback(
			function () {
				return $this->makeCredential(uuid: self::NIL_UUID, owner: 'alice');
			}
		);

		$this->service = $this->buildService();
	}//end setUp()

	/**
	 * Build a testable service against the current mocks.
	 *
	 * @return TestableBrokeredCallService
	 */
	private function buildService(): TestableBrokeredCallService {
		$service = new TestableBrokeredCallService(
			$this->objectService,
			$this->appManager,
			$this->userSession,
			$this->userManager,
			$this->logger,
			$this->createMock(ContainerInterface::class),
		);
		$service->brokerInstance = new FakeLegacyBroker();

		return $service;
	}//end buildService()

	/**
	 * Build a mock IUser with the given uid and enabled state.
	 *
	 * @param string $uid The user id.
	 * @param boolean $enabled Whether the account is enabled.
	 *
	 * @return IUser|\PHPUnit\Framework\MockObject\MockObject
	 */
	private function makeUser(string $uid, bool $enabled) {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('isEnabled')->willReturn($enabled);

		return $user;
	}//end makeUser()

	/**
	 * Hydrate a credential metadata ObjectEntity.
	 *
	 * @param string $uuid The credential UUID.
	 * @param string $owner The owner uid.
	 *
	 * @return ObjectEntity
	 */
	private function makeCredential(string $uuid, string $owner): ObjectEntity {
		$credential = new ObjectEntity();
		$credential->setUuid($uuid);
		$credential->setOwner($owner);
		$credential->setObject(['name' => 'doffin-subscription', 'allowedApps' => ['integriq']]);

		return $credential;
	}//end makeCredential()

	/**
	 * Merged config carrying a clean credentialId ref.
	 *
	 * @param array $extra Extra config keys merged on top.
	 *
	 * @return array
	 */
	private function brokeredConfig(array $extra = []): array {
		return array_merge(
			['authentication' => ['credentialRef' => ['credentialId' => self::NIL_UUID]]],
			$extra
		);
	}//end brokeredConfig()

	// -------------------------------------------------------------------
	// Detection helpers (REQ-SBC-001 / REQ-SBC-002 selection).
	// -------------------------------------------------------------------

	/**
	 * hasCredentialRef() detects the merged call configuration shape.
	 *
	 * @return void
	 */
	public function testHasCredentialRefDetectsMergedConfig(): void {
		$this->assertTrue($this->service->hasCredentialRef($this->brokeredConfig()));
		$this->assertFalse($this->service->hasCredentialRef(['authentication' => ['apikey' => 'x']]));
		$this->assertFalse($this->service->hasCredentialRef(['headers' => []]));
	}//end testHasCredentialRefDetectsMergedConfig()

	// -------------------------------------------------------------------
	// prepare(): happy path + shape validation (REQ-SBC-001).
	// -------------------------------------------------------------------

	/**
	 * A clean credentialId ref with a session resolves without an acting user.
	 *
	 * @return void
	 */
	public function testPrepareHappyPathWithCredentialIdAndSession(): void {
		$result = $this->service->prepare(
			config: $this->brokeredConfig(),
			sourceData: ['type' => 'api'],
			asynchronous: false,
		);

		$this->assertSame(self::NIL_UUID, $result['credentialId']);
		$this->assertNull($result['actingUserId']);
	}//end testPrepareHappyPathWithCredentialIdAndSession()

	// -------------------------------------------------------------------
	// prepare(): per-user references (sources-per-user-oauth REQ-PUOA-001).
	// -------------------------------------------------------------------

	/**
	 * A config whose credentialRef names a provider per user.
	 *
	 * @param array $ref The credentialRef.
	 *
	 * @return array The config.
	 */
	private static function perUserConfig(array $ref = ['provider' => 'microsoft-entra', 'perUser' => true]): array {
		return ['authentication' => ['credentialRef' => $ref]];
	}//end perUserConfig()

	/**
	 * A broker credential row at a provider.
	 *
	 * @param string $uuid  The credential UUID.
	 * @param string $owner The owner uid.
	 * @param array  $data  Extra credential data.
	 *
	 * @return ObjectEntity The row.
	 */
	private static function connectedAccount(string $uuid, string $owner, array $data = []): ObjectEntity {
		$credential = new ObjectEntity();
		$credential->setUuid($uuid);
		$credential->setOwner($owner);
		$credential->setObject($data + ['provider' => 'microsoft-entra', 'scope' => 'personal']);

		return $credential;
	}//end connectedAccount()

	/**
	 * A service whose session user is the given uid, or no user for null.
	 *
	 * @param string|null $uid The session user.
	 *
	 * @return TestableBrokeredCallService The service.
	 */
	private function serviceAs(?string $uid): TestableBrokeredCallService {
		$this->userSession = $this->createMock(IUserSession::class);
		$user = null;
		if ($uid !== null) {
			$user = $this->makeUser(uid: $uid, enabled: true);
		}

		$this->userSession->method('getUser')->willReturn($user);

		return $this->buildService();
	}//end serviceAs()

	/**
	 * Two users calling the same per-user source each get their own credential, filtered by provider.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-sources-per-user-oauth/specs/http-call-engine/spec.md#scenario-two-colleagues-each-see-their-own-calendar
	 */
	public function testPerUserRefResolvesEachUsersOwnCredential(): void {
		$rows = [
			self::connectedAccount(uuid: 'cred-alice', owner: 'alice'),
			self::connectedAccount(uuid: 'cred-bob', owner: 'bob'),
		];
		$this->objectService->expects($this->exactly(2))->method('findAll')
			->with(['filters' => ['register' => 'credential-broker', 'schema' => 'brokeredcredential', 'provider' => 'microsoft-entra']])
			->willReturn(['results' => $rows]);

		$alice = $this->serviceAs(uid: 'alice')->prepare(config: self::perUserConfig(), sourceData: [], asynchronous: false);
		$bob = $this->serviceAs(uid: 'bob')->prepare(config: self::perUserConfig(), sourceData: [], asynchronous: false);

		$this->assertSame(['credentialId' => 'cred-alice', 'actingUserId' => null], $alice);
		$this->assertSame(['credentialId' => 'cred-bob', 'actingUserId' => null], $bob);
	}//end testPerUserRefResolvesEachUsersOwnCredential()

	/**
	 * A per-user call reaches the upstream with the user's token while integriq never holds it.
	 *
	 * The prepared call, the broker request, every log line and the answer carry
	 * the credential id at most, and the raw token is never asked for.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-sources-per-user-oauth/tasks.md#verification
	 */
	public function testNoTokenValueReachesAnObjectALogOrTheAnswer(): void {
		$this->objectService->method('findAll')->willReturn(['results' => [self::connectedAccount(uuid: 'cred-alice', owner: 'alice')]]);
		$logged = [];
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
			$logger->method($level)->willReturnCallback(
				function (...$arguments) use (&$logged): void {
					$logged[] = json_encode(value: $arguments);
				}
			);
		}

		$service = new TestableBrokeredCallService(
			$this->objectService,
			$this->appManager,
			$this->userSession,
			$this->userManager,
			$logger,
			$this->createMock(originalClassName: ContainerInterface::class),
		);
		$broker = new FakeTokenHoldingBroker();
		$broker->result = ['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"events":[]}'];
		$service->brokerInstance = $broker;

		$prepared = $service->prepare(config: self::perUserConfig(), sourceData: [], asynchronous: false);
		$response = $service->dispatch(
			credentialId: $prepared['credentialId'],
			actingUserId: $prepared['actingUserId'],
			method: 'GET',
			url: 'https://graph.example.org/v1.0/me/events',
			config: ['headers' => ['Accept' => 'application/json']],
		);

		$this->assertSame(expected: ['credentialId' => 'cred-alice', 'actingUserId' => null], actual: $prepared);
		$this->assertSame(expected: [], actual: $broker->secretsAskedFor);
		$this->assertSame(expected: 'cred-alice', actual: $broker->calls[0]['credentialId']);
		$seen = json_encode(value: [$prepared, $broker->calls, $logged, $response->getHeaders(), (string) $response->getBody(), self::perUserConfig()]);
		$this->assertStringNotContainsString(needle: FakeTokenHoldingBroker::TOKEN, haystack: (string) $seen);
		$this->assertStringNotContainsString(needle: 'Bearer', haystack: (string) $seen);
	}//end testNoTokenValueReachesAnObjectALogOrTheAnswer()

	/**
	 * A user without their own credential is told to connect, and nobody else's credential or an organisation one is used.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-user-without-a-connected-account-is-sent-to-connect-it-req-puoa-002
	 */
	public function testPerUserRefNeverFallsBackToAnotherCredential(): void {
		$this->objectService->method('findAll')->willReturn(
			[
				'results' => [
					self::connectedAccount(uuid: 'cred-bob', owner: 'bob'),
					self::connectedAccount(uuid: 'cred-org', owner: 'carol', data: ['scope' => 'organisation']),
					self::connectedAccount(uuid: 'cred-off', owner: 'carol', data: ['status' => 'disabled']),
				],
			]
		);

		try {
			$this->serviceAs(uid: 'carol')->prepare(config: self::perUserConfig(), sourceData: [], asynchronous: false);
			$this->fail('a user without their own account must not borrow one');
		} catch (PerUserAccountNotConnectedException $exception) {
			$this->assertSame('microsoft-entra', $exception->getProvider());
			$this->assertStringContainsString('not connected', $exception->getMessage());
		}
	}//end testPerUserRefNeverFallsBackToAnotherCredential()

	/**
	 * A sessionless call on a per-user source is refused with the reason, before any lookup.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-source-can-call-with-the-signed-in-users-own-account-req-puoa-001
	 */
	public function testPerUserRefRefusesASessionlessCall(): void {
		$this->objectService->expects($this->never())->method('findAll');
		$service = $this->serviceAs(uid: null);

		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage('without a signed-in user');

		$service->prepare(config: self::perUserConfig(), sourceData: [], asynchronous: false);
	}//end testPerUserRefRefusesASessionlessCall()

	/**
	 * Two connected accounts at one provider are refused rather than guessed between.
	 *
	 * @return void
	 */
	public function testPerUserRefRefusesTwoAccounts(): void {
		$this->objectService->method('findAll')->willReturn(
			[self::connectedAccount(uuid: 'one', owner: 'alice'), self::connectedAccount(uuid: 'two', owner: 'alice')]
		);

		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage('You have 2 connected accounts at "microsoft-entra"');

		$this->serviceAs(uid: 'alice')->prepare(config: self::perUserConfig(), sourceData: [], asynchronous: false);
	}//end testPerUserRefRefusesTwoAccounts()

	/**
	 * A per-user reference of any other shape is a config error.
	 *
	 * @return void
	 */
	public function testPerUserRefOfAnotherShapeIsRefused(): void {
		foreach ([
			['provider' => 'microsoft-entra', 'perUser' => 'yes'],
			['provider' => '', 'perUser' => true],
			['provider' => 'microsoft-entra', 'perUser' => true, 'credentialId' => self::NIL_UUID],
		] as $ref) {
			try {
				$this->service->prepare(config: self::perUserConfig(ref: $ref), sourceData: [], asynchronous: false);
				$this->fail('refused shape accepted: ' . json_encode($ref));
			} catch (BrokeredCallConfigurationException $exception) {
				$this->assertStringContainsString('"perUser": true', $exception->getMessage());
			}
		}
	}//end testPerUserRefOfAnotherShapeIsRefused()

	/**
	 * Sibling embedded secret fields are a hard config error naming only KEYS.
	 *
	 * @return void
	 */
	public function testPrepareRejectsSiblingSecretFields(): void {
		$config = [
			'authentication' => [
				'credentialRef' => ['credentialId' => self::NIL_UUID],
				'client_secret' => 'YOUR_API_KEY_HERE',
			],
		];

		try {
			$this->service->prepare(config: $config, sourceData: [], asynchronous: false);
			$this->fail('Expected BrokeredCallConfigurationException');
		} catch (BrokeredCallConfigurationException $exception) {
			$this->assertStringContainsString('forbidden alongside credentialRef', $exception->getMessage());
			$this->assertStringContainsString('client_secret', $exception->getMessage());
			// Secret hygiene: the VALUE must never appear in the error.
			$this->assertStringNotContainsString('YOUR_API_KEY_HERE', $exception->getMessage());
		}
	}//end testPrepareRejectsSiblingSecretFields()

	/**
	 * Setting both credentialId and credentialName is a hard config error.
	 *
	 * @return void
	 */
	public function testPrepareRejectsBothIdAndName(): void {
		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage('not both');

		$this->service->prepare(
			config: ['authentication' => ['credentialRef' => ['credentialId' => self::NIL_UUID, 'credentialName' => 'x']]],
			sourceData: [],
			asynchronous: false,
		);
	}//end testPrepareRejectsBothIdAndName()

	/**
	 * Empty / nil values are a hard config error.
	 *
	 * @return void
	 */
	public function testPrepareRejectsEmptyValue(): void {
		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage('non-empty string');

		$this->service->prepare(
			config: ['authentication' => ['credentialRef' => ['credentialId' => '  ']]],
			sourceData: [],
			asynchronous: false,
		);
	}//end testPrepareRejectsEmptyValue()

	/**
	 * A non-object credentialRef is a hard config error.
	 *
	 * @return void
	 */
	public function testPrepareRejectsNonObjectRef(): void {
		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage('must be an object');

		$this->service->prepare(
			config: ['authentication' => ['credentialRef' => self::NIL_UUID]],
			sourceData: [],
			asynchronous: false,
		);
	}//end testPrepareRejectsNonObjectRef()

	/**
	 * Unknown keys inside credentialRef are a hard config error.
	 *
	 * @return void
	 */
	public function testPrepareRejectsUnknownRefKeys(): void {
		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage('only accepts credentialId or credentialName');

		$this->service->prepare(
			config: ['authentication' => ['credentialRef' => ['credentialId' => self::NIL_UUID, 'secret' => 'x']]],
			sourceData: [],
			asynchronous: false,
		);
	}//end testPrepareRejectsUnknownRefKeys()

	// -------------------------------------------------------------------
	// prepare(): v1 scope guards (REQ-SBC-002 / D8).
	// -------------------------------------------------------------------

	/**
	 * credentialRef on a SOAP source is rejected in v1.
	 *
	 * @return void
	 */
	public function testPrepareRejectsSoapSource(): void {
		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage('SOAP');

		$this->service->prepare(
			config: $this->brokeredConfig(),
			sourceData: ['type' => 'soap'],
			asynchronous: false,
		);
	}//end testPrepareRejectsSoapSource()

	/**
	 * Asynchronous dispatch with credentialRef is rejected in v1.
	 *
	 * @return void
	 */
	public function testPrepareRejectsAsynchronousDispatch(): void {
		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage('asynchronous');

		$this->service->prepare(
			config: $this->brokeredConfig(),
			sourceData: [],
			asynchronous: true,
		);
	}//end testPrepareRejectsAsynchronousDispatch()

	/**
	 * TLS client-certificate config alongside credentialRef is rejected in v1.
	 *
	 * @return void
	 */
	public function testPrepareRejectsClientCertificateConfig(): void {
		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage('cert');

		$this->service->prepare(
			config: $this->brokeredConfig(['cert' => '/tmp/client.pem']),
			sourceData: [],
			asynchronous: false,
		);
	}//end testPrepareRejectsClientCertificateConfig()

	// -------------------------------------------------------------------
	// prepare(): soft-fail availability guards (REQ-SBC-004).
	// -------------------------------------------------------------------

	/**
	 * Broker class absent → 409 config error, no fallback.
	 *
	 * @return void
	 */
	public function testPrepareSoftFailsWhenBrokerClassAbsent(): void {
		$this->service->brokerClassAvailable = false;

		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage('credential broker is unavailable');

		$this->service->prepare(config: $this->brokeredConfig(), sourceData: [], asynchronous: false);
	}//end testPrepareSoftFailsWhenBrokerClassAbsent()

	/**
	 * openregister disabled → 409 config error, no fallback.
	 *
	 * @return void
	 */
	public function testPrepareSoftFailsWhenOpenRegisterDisabled(): void {
		$this->appManager = $this->createMock(IAppManager::class);
		$this->appManager->method('isEnabledForUser')->willReturn(false);
		$service = $this->buildService();

		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage('credential broker is unavailable');

		$service->prepare(config: $this->brokeredConfig(), sourceData: [], asynchronous: false);
	}//end testPrepareSoftFailsWhenOpenRegisterDisabled()

	/**
	 * Referenced credential gone → 409 config error naming the reference.
	 *
	 * @return void
	 */
	public function testPrepareSoftFailsWhenCredentialGone(): void {
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->method('find')->willReturn(null);
		$service = $this->buildService();

		try {
			$service->prepare(config: $this->brokeredConfig(), sourceData: [], asynchronous: false);
			$this->fail('Expected BrokeredCallConfigurationException');
		} catch (BrokeredCallConfigurationException $exception) {
			$this->assertStringContainsString('was not found', $exception->getMessage());
			$this->assertStringContainsString(self::NIL_UUID, $exception->getMessage());
		}
	}//end testPrepareSoftFailsWhenCredentialGone()

	// -------------------------------------------------------------------
	// prepare(): credentialName resolution 0 / 1 / many (REQ-SBC-001 / D5).
	// -------------------------------------------------------------------

	/**
	 * Configure findAll to return the given credential entities.
	 *
	 * @param array $rows The ObjectEntity rows.
	 *
	 * @return void
	 */
	private function stubFindAll(array $rows): void {
		$this->objectService->method('findAll')->willReturn(['results' => $rows, 'total' => count($rows)]);
	}//end stubFindAll()

	/**
	 * Exactly one owned match resolves the name to its credentialId.
	 *
	 * @return void
	 */
	public function testPrepareResolvesUniqueCredentialName(): void {
		$this->objectService = $this->createMock(ObjectService::class);
		$this->stubFindAll([$this->makeCredential(uuid: self::NIL_UUID, owner: 'alice')]);
		$this->objectService->method('find')->willReturn($this->makeCredential(uuid: self::NIL_UUID, owner: 'alice'));
		$service = $this->buildService();

		$result = $service->prepare(
			config: ['authentication' => ['credentialRef' => ['credentialName' => 'doffin-subscription']]],
			sourceData: [],
			asynchronous: false,
		);

		$this->assertSame(self::NIL_UUID, $result['credentialId']);
	}//end testPrepareResolvesUniqueCredentialName()

	/**
	 * Two owned matches → hard config error naming the reference and count (2).
	 *
	 * @return void
	 */
	public function testPrepareRejectsAmbiguousCredentialName(): void {
		$this->objectService = $this->createMock(ObjectService::class);
		$this->stubFindAll(
			[
				$this->makeCredential(uuid: 'uuid-a', owner: 'alice'),
				$this->makeCredential(uuid: 'uuid-b', owner: 'alice'),
			]
		);
		$service = $this->buildService();

		try {
			$service->prepare(
				config: ['authentication' => ['credentialRef' => ['credentialName' => 'doffin-subscription']]],
				sourceData: [],
				asynchronous: false,
			);
			$this->fail('Expected BrokeredCallConfigurationException');
		} catch (BrokeredCallConfigurationException $exception) {
			$this->assertStringContainsString('doffin-subscription', $exception->getMessage());
			$this->assertStringContainsString('2 credentials', $exception->getMessage());
		}
	}//end testPrepareRejectsAmbiguousCredentialName()

	/**
	 * Zero matches for the acting user → hard config error with count 0.
	 *
	 * Matches owned by OTHER users are excluded from the session-scoped match.
	 *
	 * @return void
	 */
	public function testPrepareRejectsUnresolvedCredentialName(): void {
		$this->objectService = $this->createMock(ObjectService::class);
		$this->stubFindAll([$this->makeCredential(uuid: 'uuid-bob', owner: 'bob')]);
		$service = $this->buildService();

		try {
			$service->prepare(
				config: ['authentication' => ['credentialRef' => ['credentialName' => 'doffin-subscription']]],
				sourceData: [],
				asynchronous: false,
			);
			$this->fail('Expected BrokeredCallConfigurationException');
		} catch (BrokeredCallConfigurationException $exception) {
			$this->assertStringContainsString('0 credentials', $exception->getMessage());
		}
	}//end testPrepareRejectsUnresolvedCredentialName()

	/**
	 * Name resolution is memoised per run: two prepares, one findAll query.
	 *
	 * @return void
	 */
	public function testPrepareMemoisesNameResolutionPerRun(): void {
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->expects($this->once())
			->method('findAll')
			->willReturn(['results' => [$this->makeCredential(uuid: self::NIL_UUID, owner: 'alice')]]);
		$this->objectService->method('find')->willReturn($this->makeCredential(uuid: self::NIL_UUID, owner: 'alice'));
		$service = $this->buildService();

		$config = ['authentication' => ['credentialRef' => ['credentialName' => 'doffin-subscription']]];
		$first = $service->prepare(config: $config, sourceData: [], asynchronous: false);
		$second = $service->prepare(config: $config, sourceData: [], asynchronous: false);

		$this->assertSame($first['credentialId'], $second['credentialId']);
	}//end testPrepareMemoisesNameResolutionPerRun()

	// -------------------------------------------------------------------
	// prepare(): acting user for sessionless calls (REQ-SBC-003).
	// -------------------------------------------------------------------

	/**
	 * Sessionless + legacy broker (no acting-user param) → soft-fail, no TypeError.
	 *
	 * @return void
	 */
	public function testPrepareSessionlessLegacyBrokerSoftFails(): void {
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn(null);
		$service = $this->buildService();
		$service->brokerInstance = new FakeLegacyBroker();

		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage('actingUserId');

		$service->prepare(config: $this->brokeredConfig(), sourceData: [], asynchronous: false);
	}//end testPrepareSessionlessLegacyBrokerSoftFails()

	/**
	 * Sessionless + acting-user-capable broker → actingUserId = credential owner.
	 *
	 * @return void
	 */
	public function testPrepareSessionlessActingUserBrokerReturnsOwner(): void {
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn(null);
		$service = $this->buildService();
		$service->brokerInstance = new FakeActingUserBroker();

		$result = $service->prepare(config: $this->brokeredConfig(), sourceData: [], asynchronous: false);

		// Owner-pinning policy: the acting user is deterministically the
		// credential OWNER (alice) read from the OR metadata object.
		$this->assertSame('alice', $result['actingUserId']);
	}//end testPrepareSessionlessActingUserBrokerReturnsOwner()

	/**
	 * Owner-pinning: an owner-less credential fails CLOSED with a config error.
	 *
	 * @return void
	 */
	public function testPrepareSessionlessOwnerEmptyFailsClosed(): void {
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->method('find')->willReturn($this->makeCredential(uuid: self::NIL_UUID, owner: ''));
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn(null);
		$service = $this->buildService();
		$service->brokerInstance = new FakeActingUserBroker();

		try {
			$service->prepare(config: $this->brokeredConfig(), sourceData: [], asynchronous: false);
			$this->fail('Expected BrokeredCallConfigurationException');
		} catch (BrokeredCallConfigurationException $exception) {
			$this->assertStringContainsString('no owner recorded', $exception->getMessage());
			$this->assertStringContainsString(self::NIL_UUID, $exception->getMessage());
		}
	}//end testPrepareSessionlessOwnerEmptyFailsClosed()

	/**
	 * Owner-pinning: a credential whose owner no longer exists fails CLOSED and
	 * logs the guard name + owner uid (never a secret).
	 *
	 * @return void
	 */
	public function testPrepareSessionlessOwnerGoneFailsClosed(): void {
		// The default userManager stub returns null for any uid but "alice";
		// a credential owned by "ghost" therefore resolves to a deleted user.
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->method('find')->willReturn($this->makeCredential(uuid: self::NIL_UUID, owner: 'ghost'));
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn(null);

		$loggedContext = null;
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->logger->expects($this->once())
			->method('warning')
			->willReturnCallback(
				function ($message, $context) use (&$loggedContext) {
					$loggedContext = $context;
				}
			);

		$service = $this->buildService();
		$service->brokerInstance = new FakeActingUserBroker();

		try {
			$service->prepare(config: $this->brokeredConfig(), sourceData: [], asynchronous: false);
			$this->fail('Expected BrokeredCallConfigurationException');
		} catch (BrokeredCallConfigurationException $exception) {
			$this->assertStringContainsString('no longer exists', $exception->getMessage());
			$this->assertStringContainsString('ghost', $exception->getMessage());
		}

		$this->assertNotNull($loggedContext);
		$this->assertSame('owner-gone', $loggedContext['guard']);
		$this->assertSame('ghost', $loggedContext['owner']);
	}//end testPrepareSessionlessOwnerGoneFailsClosed()

	/**
	 * Owner-pinning: a credential whose owner is disabled fails CLOSED with a
	 * distinct config error (distinct from owner-gone).
	 *
	 * @return void
	 */
	public function testPrepareSessionlessOwnerDisabledFailsClosed(): void {
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->method('find')->willReturn($this->makeCredential(uuid: self::NIL_UUID, owner: 'bob'));
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn(null);

		// Rebuild the userManager so "bob" resolves to a DISABLED account.
		$this->userManager = $this->createMock(IUserManager::class);
		$this->userManager->method('get')->willReturnCallback(
			function (string $uid) {
				if ($uid === 'bob') {
					return $this->makeUser(uid: 'bob', enabled: false);
				}

				return null;
			}
		);

		$service = $this->buildService();
		$service->brokerInstance = new FakeActingUserBroker();

		try {
			$service->prepare(config: $this->brokeredConfig(), sourceData: [], asynchronous: false);
			$this->fail('Expected BrokeredCallConfigurationException');
		} catch (BrokeredCallConfigurationException $exception) {
			$this->assertStringContainsString('is disabled', $exception->getMessage());
			$this->assertStringContainsString('bob', $exception->getMessage());
		}
	}//end testPrepareSessionlessOwnerDisabledFailsClosed()

	// -------------------------------------------------------------------
	// dispatch(): derivation, adaptation, error mapping (REQ-SBC-002/004).
	// -------------------------------------------------------------------

	/**
	 * Path+query derivation, header normalisation, json body, appId — all forwarded.
	 *
	 * @return void
	 */
	public function testDispatchDerivesPathQueryHeadersAndBody(): void {
		$broker = new FakeLegacyBroker();
		$this->service->brokerInstance = $broker;

		$response = $this->service->dispatch(
			credentialId: self::NIL_UUID,
			actingUserId: null,
			method: 'POST',
			url: 'https://api.example.org/v1/items?a=1',
			config: [
				'query' => ['b' => '2'],
				'headers' => [
					'Accept' => 'application/json',
					'X-Multi' => ['one', 'two'],
				],
				'json' => ['hello' => 'world'],
			],
		);

		$this->assertCount(1, $broker->calls);
		$call = $broker->calls[0];
		$this->assertSame(self::NIL_UUID, $call['credentialId']);
		$this->assertSame('integriq', $call['appId']);
		$this->assertSame('POST', $call['method']);
		// Path + query only — the provider host-lock is the sole host authority.
		$this->assertSame('/v1/items?a=1&b=2', $call['path']);
		$this->assertSame('application/json', $call['headers']['Accept']);
		$this->assertSame('one, two', $call['headers']['X-Multi']);
		$this->assertSame('application/json', $call['headers']['Content-Type']);
		$this->assertSame('{"hello":"world"}', $call['body']);
		$this->assertSame(200, $response->getStatusCode());
	}//end testDispatchDerivesPathQueryHeadersAndBody()

	/**
	 * A multipart call reaches the broker as a multipart body with its boundary,
	 * the file part keeping its filename, and a configured JSON Content-Type is
	 * replaced. The parts used to be dropped, so a Documenten API bestandsdeel
	 * went out with no body.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-connectors-case-system-document-delivery/specs/case-system-document-delivery/spec.md#requirement-a-filinq-delivery-becomes-a-document-in-the-case-system-req-csd-002
	 */
	public function testDispatchEncodesMultipartPartsWithTheirBoundary(): void {
		$broker = new FakeLegacyBroker();
		$this->service->brokerInstance = $broker;

		$this->service->dispatch(
			credentialId: self::NIL_UUID,
			actingUserId: null,
			method: 'PUT',
			url: 'https://open-zaak.example.nl/documenten/api/v1/bestandsdelen/b1',
			config: [
				'headers' => ['content-type' => 'application/json', 'Accept' => 'application/json'],
				'multipart' => [
					['name' => 'inhoud', 'contents' => 'PDF-BYTES', 'filename' => 'besluit.pdf'],
					['name' => 'lock', 'contents' => 'lock-1'],
				],
			],
		);

		$call = $broker->calls[0];
		$this->assertArrayNotHasKey(key: 'content-type', array: $call['headers']);
		$this->assertMatchesRegularExpression(pattern: '#^multipart/form-data; boundary=(\S+)$#', string: $call['headers']['Content-Type']);
		$boundary = substr($call['headers']['Content-Type'], strlen('multipart/form-data; boundary='));
		$this->assertStringContainsString(needle: '--' . $boundary, haystack: $call['body']);
		$this->assertStringContainsString(needle: 'name="inhoud"; filename="besluit.pdf"', haystack: $call['body']);
		$this->assertStringContainsString(needle: 'PDF-BYTES', haystack: $call['body']);
		$this->assertStringContainsString(needle: 'name="lock"', haystack: $call['body']);
		$this->assertSame(expected: 'application/json', actual: $call['headers']['Accept']);
	}//end testDispatchEncodesMultipartPartsWithTheirBoundary()

	/**
	 * The broker's array return adapts to a PSR-7 response (status/headers/body).
	 *
	 * @return void
	 */
	public function testDispatchAdaptsBrokerReturnToPsr7(): void {
		$broker = new FakeLegacyBroker();
		$broker->result = [
			'status' => 200,
			'headers' => [
				'X-RateLimit-Remaining' => ['9'],
				'Content-Type' => 'application/json',
			],
			'body' => '{"ok":true}',
		];
		$this->service->brokerInstance = $broker;

		$response = $this->service->dispatch(
			credentialId: self::NIL_UUID,
			actingUserId: null,
			method: 'GET',
			url: 'https://api.example.org/v1/items',
			config: [],
		);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertSame('9', $response->getHeaderLine('X-RateLimit-Remaining'));
		$this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
		$this->assertSame('{"ok":true}', (string)$response->getBody());
	}//end testDispatchAdaptsBrokerReturnToPsr7()

	/**
	 * Upstream non-2xx via the broker is a COMPLETED call, not an error mapping.
	 *
	 * @return void
	 */
	public function testDispatchUpstreamNon2xxIsCompletedCall(): void {
		$broker = new FakeLegacyBroker();
		$broker->result = [
			'status' => 404,
			'headers' => [],
			'body' => 'not found',
		];
		$this->service->brokerInstance = $broker;

		$response = $this->service->dispatch(
			credentialId: self::NIL_UUID,
			actingUserId: null,
			method: 'GET',
			url: 'https://api.example.org/missing',
			config: [],
		);

		$this->assertSame(404, $response->getStatusCode());
		$this->assertSame('not found', (string)$response->getBody());
	}//end testDispatchUpstreamNon2xxIsCompletedCall()

	/**
	 * CredentialAccessDeniedException → 403 with the allowedApps hint; no payload leak.
	 *
	 * @return void
	 */
	public function testDispatchMapsAccessDeniedTo403WithHint(): void {
		$broker = new FakeLegacyBroker();
		$broker->throwable = new CredentialAccessDeniedException('Request not permitted');
		$this->service->brokerInstance = $broker;

		$loggedContext = null;
		$this->logger->expects($this->once())
			->method('warning')
			->willReturnCallback(
				function ($message, $context) use (&$loggedContext) {
					$loggedContext = $context;
				}
			);

		$response = $this->service->dispatch(
			credentialId: self::NIL_UUID,
			actingUserId: null,
			method: 'POST',
			url: 'https://api.example.org/v1/items',
			config: [
				'headers' => ['X-Api-Key' => 'sekret-value-123'],
				'body' => 'super-secret-payload',
			],
		);

		$this->assertSame(403, $response->getStatusCode());
		$this->assertStringContainsString('Request not permitted', $response->getReasonPhrase());
		$this->assertStringContainsString('allowedApps', $response->getReasonPhrase());
		// Refusal logging is guard-family only: never the payload, never secrets.
		$this->assertStringNotContainsString('super-secret-payload', $response->getReasonPhrase());
		$this->assertStringNotContainsString('super-secret-payload', (string)$response->getBody());
		$this->assertStringNotContainsString('sekret-value-123', (string)$response->getBody());
		$this->assertNotNull($loggedContext);
		$this->assertStringNotContainsString('sekret-value-123', json_encode($loggedContext));
		$this->assertStringNotContainsString('super-secret-payload', json_encode($loggedContext));
	}//end testDispatchMapsAccessDeniedTo403WithHint()

	/**
	 * Sessionless refusal → 403 carries the distinct un-migrated-secret hint
	 * (the vault→Doriath migration only runs in a user session), still secret-free.
	 *
	 * @return void
	 */
	public function testDispatchSessionlessAccessDeniedIncludesMigrationHint(): void {
		// The sessionless path passes actingUserId to the broker, so it must be
		// the acting-user-capable broker shape; drive the refusal via its hook.
		$broker = new FakeActingUserBroker();
		$broker->throwable = new CredentialAccessDeniedException('Request not permitted');
		$this->service->brokerInstance = $broker;

		$loggedContext = null;
		$this->logger->expects($this->once())
			->method('warning')
			->willReturnCallback(
				function ($message, $context) use (&$loggedContext) {
					$loggedContext = $context;
				}
			);

		$response = $this->service->dispatch(
			credentialId: self::NIL_UUID,
			actingUserId: 'alice',
			method: 'GET',
			url: 'https://api.example.org/v1/items',
			config: ['headers' => ['X-Api-Key' => 'sekret-value-123']],
		);

		$this->assertSame(403, $response->getStatusCode());
		// Distinct, actionable migration hint present on the sessionless path.
		$this->assertStringContainsString('migrated to Doriath', $response->getReasonPhrase());
		$this->assertStringContainsString('background job', $response->getReasonPhrase());
		// Still guard-family only: no secret material.
		$this->assertStringNotContainsString('sekret-value-123', $response->getReasonPhrase());
		$this->assertStringNotContainsString('sekret-value-123', json_encode($loggedContext));
		$this->assertTrue($loggedContext['sessionless']);
	}//end testDispatchSessionlessAccessDeniedIncludesMigrationHint()

	/**
	 * Session (interactive) refusal → 403 keeps the allowedApps hint but OMITS
	 * the sessionless migration hint (that failure mode cannot occur in-session).
	 *
	 * @return void
	 */
	public function testDispatchSessionAccessDeniedOmitsMigrationHint(): void {
		$broker = new FakeLegacyBroker();
		$broker->throwable = new CredentialAccessDeniedException('Request not permitted');
		$this->service->brokerInstance = $broker;

		$response = $this->service->dispatch(
			credentialId: self::NIL_UUID,
			actingUserId: null,
			method: 'POST',
			url: 'https://api.example.org/v1/items',
			config: [],
		);

		$this->assertSame(403, $response->getStatusCode());
		$this->assertStringContainsString('allowedApps', $response->getReasonPhrase());
		$this->assertStringNotContainsString('migrated to Doriath', $response->getReasonPhrase());
	}//end testDispatchSessionAccessDeniedOmitsMigrationHint()

	/**
	 * CredentialUpstreamException → 502 CallLog mapping.
	 *
	 * @return void
	 */
	public function testDispatchMapsUpstreamExceptionTo502(): void {
		$broker = new FakeLegacyBroker();
		$broker->throwable = new CredentialUpstreamException('Upstream request failed');
		$this->service->brokerInstance = $broker;

		$response = $this->service->dispatch(
			credentialId: self::NIL_UUID,
			actingUserId: null,
			method: 'GET',
			url: 'https://api.example.org/v1/items',
			config: [],
		);

		$this->assertSame(502, $response->getStatusCode());
		$this->assertStringContainsString('Upstream request failed', $response->getReasonPhrase());
	}//end testDispatchMapsUpstreamExceptionTo502()

	/**
	 * A raw string body is forwarded verbatim (takes precedence over json).
	 *
	 * @return void
	 */
	public function testDispatchForwardsRawBodyVerbatim(): void {
		$broker = new FakeLegacyBroker();
		$this->service->brokerInstance = $broker;

		$this->service->dispatch(
			credentialId: self::NIL_UUID,
			actingUserId: null,
			method: 'PUT',
			url: 'https://api.example.org/v1/items/1',
			config: [
				'body' => '<xml>payload</xml>',
				'json' => ['ignored' => true],
			],
		);

		$this->assertSame('<xml>payload</xml>', $broker->calls[0]['body']);
	}//end testDispatchForwardsRawBodyVerbatim()

	/**
	 * When the broker supports it, the acting user is passed by name — and the
	 * legacy positional contract stays untouched for session calls.
	 *
	 * @return void
	 */
	public function testDispatchPassesActingUserIdWhenSupported(): void {
		$broker = new FakeActingUserBroker();
		$this->service->brokerInstance = $broker;

		$this->service->dispatch(
			credentialId: self::NIL_UUID,
			actingUserId: 'alice',
			method: 'GET',
			url: 'https://api.example.org/v1/items',
			config: [],
		);

		$this->assertSame('alice', $broker->calls[0]['actingUserId']);
	}//end testDispatchPassesActingUserIdWhenSupported()

	/**
	 * A bare host URL derives the root path '/'.
	 *
	 * @return void
	 */
	public function testDispatchDerivesRootPathForBareHostUrl(): void {
		$broker = new FakeLegacyBroker();
		$this->service->brokerInstance = $broker;

		$this->service->dispatch(
			credentialId: self::NIL_UUID,
			actingUserId: null,
			method: 'GET',
			url: 'https://api.example.org',
			config: [],
		);

		$this->assertSame('/', $broker->calls[0]['path']);
	}//end testDispatchDerivesRootPathForBareHostUrl()

	// -------------------------------------------------------------------
	// App-side injection: hasInjectableCredentials() + hydrateInjectableCredentials().
	// -------------------------------------------------------------------

	/**
	 * Build source data whose authentication carries a nested credential placeholder.
	 *
	 * @param array $authentication The authentication block.
	 *
	 * @return array
	 */
	private function injectableSource(array $authentication): array {
		return ['configuration' => ['authentication' => $authentication]];
	}//end injectableSource()

	/**
	 * hasInjectableCredentials() detects a NESTED placeholder but not the top-level proxy form.
	 *
	 * @return void
	 */
	public function testHasInjectableCredentialsDetectsNestedPlaceholderOnly(): void {
		// Nested placeholder (apikey position) → injectable.
		$this->assertTrue(
			$this->service->hasInjectableCredentials(
				$this->injectableSource(['apikey' => ['credentialRef' => ['credentialId' => self::NIL_UUID]]])
			)
		);

		// Top-level proxy credentialRef → NOT an injectable (handled by the proxy path).
		$this->assertFalse(
			$this->service->hasInjectableCredentials(
				$this->injectableSource(['credentialRef' => ['credentialId' => self::NIL_UUID]])
			)
		);

		// Plain embedded secret → nothing to inject.
		$this->assertFalse(
			$this->service->hasInjectableCredentials($this->injectableSource(['apikey' => 'literal']))
		);

		// No authentication block at all.
		$this->assertFalse($this->service->hasInjectableCredentials(['configuration' => []]));
	}//end testHasInjectableCredentialsDetectsNestedPlaceholderOnly()

	/**
	 * hydrateInjectableCredentials() replaces a placeholder with the vault secret in place.
	 *
	 * @return void
	 */
	public function testHydrateReplacesPlaceholderWithSecret(): void {
		$broker = new FakeInjectingBroker();
		$broker->secret = 'sk-live-XYZ';
		$this->service->brokerInstance = $broker;

		$source = $this->injectableSource(
			[
				'type' => 'apikey',
				'apikey' => ['credentialRef' => ['credentialId' => self::NIL_UUID]],
			]
		);

		$hydrated = $this->service->hydrateInjectableCredentials($source);

		$this->assertSame('sk-live-XYZ', $hydrated['configuration']['authentication']['apikey']);
		// Non-secret scaffolding is preserved verbatim.
		$this->assertSame('apikey', $hydrated['configuration']['authentication']['type']);
		// The broker was asked for exactly this credential, as integriq.
		$this->assertSame(self::NIL_UUID, $broker->resolveCalls[0]['credentialId']);
		$this->assertSame('integriq', $broker->resolveCalls[0]['appId']);
	}//end testHydrateReplacesPlaceholderWithSecret()

	/**
	 * A DEEPLY nested placeholder (e.g. OAuth client_secret) is resolved too.
	 *
	 * @return void
	 */
	public function testHydrateReplacesDeeplyNestedPlaceholder(): void {
		$broker = new FakeInjectingBroker();
		$broker->secret = 'client-secret-value';
		$this->service->brokerInstance = $broker;

		$source = $this->injectableSource(
			[
				'type' => 'oauth',
				'client_id' => 'public-client-id',
				'oauth' => [
					'tokenUrl' => 'https://idp.example.org/token',
					'client_secret' => ['credentialRef' => ['credentialName' => 'my-oauth']],
				],
			]
		);

		// credentialName resolution finds exactly one owned credential.
		$this->objectService->method('findAll')->willReturn(
			['results' => [$this->makeCredential(uuid: self::NIL_UUID, owner: 'alice')]]
		);

		$hydrated = $this->service->hydrateInjectableCredentials($source);

		$this->assertSame(
			'client-secret-value',
			$hydrated['configuration']['authentication']['oauth']['client_secret']
		);
		$this->assertSame('public-client-id', $hydrated['configuration']['authentication']['client_id']);
	}//end testHydrateReplacesDeeplyNestedPlaceholder()

	/**
	 * A proxy credential (resolveInjectable returns null) is a hard config error, not injected.
	 *
	 * @return void
	 */
	public function testHydrateRefusesProxyCredential(): void {
		$broker = new FakeInjectingBroker();
		$broker->returnsNull = true;
		$this->service->brokerInstance = $broker;

		$source = $this->injectableSource(
			['apikey' => ['credentialRef' => ['credentialId' => self::NIL_UUID]]]
		);

		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessageMatches('/proxy credential|inject-only|generic/i');
		$this->service->hydrateInjectableCredentials($source);
	}//end testHydrateRefusesProxyCredential()

	/**
	 * A broker refusal (guards 1/2) surfaces as a secret-free config error.
	 *
	 * @return void
	 */
	public function testHydrateMapsBrokerRefusalToConfigError(): void {
		$broker = new FakeInjectingBroker();
		$broker->throwable = new CredentialAccessDeniedException(message: 'Request not permitted');
		$this->service->brokerInstance = $broker;

		$source = $this->injectableSource(
			['apikey' => ['credentialRef' => ['credentialId' => self::NIL_UUID]]]
		);

		$this->expectException(BrokeredCallConfigurationException::class);
		$this->service->hydrateInjectableCredentials($source);
	}//end testHydrateMapsBrokerRefusalToConfigError()

	/**
	 * An older broker WITHOUT resolveInjectable() fails closed with an upgrade hint.
	 *
	 * @return void
	 */
	public function testHydrateFailsClosedOnBrokerWithoutResolveInjectable(): void {
		// FakeActingUserBroker has request() but NO resolveInjectable().
		$this->service->brokerInstance = new FakeActingUserBroker();

		$source = $this->injectableSource(
			['apikey' => ['credentialRef' => ['credentialId' => self::NIL_UUID]]]
		);

		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessageMatches('/resolveInjectable|does not support app-side injection/i');
		$this->service->hydrateInjectableCredentials($source);
	}//end testHydrateFailsClosedOnBrokerWithoutResolveInjectable()

	/**
	 * A source with no placeholders is returned untouched and never calls the broker.
	 *
	 * @return void
	 */
	public function testHydrateIsANoOpWithoutPlaceholders(): void {
		$broker = new FakeInjectingBroker();
		$this->service->brokerInstance = $broker;

		$source = $this->injectableSource(['type' => 'apikey', 'apikey' => 'literal-key']);
		$hydrated = $this->service->hydrateInjectableCredentials($source);

		$this->assertSame($source, $hydrated);
		$this->assertCount(0, $broker->resolveCalls);
	}//end testHydrateIsANoOpWithoutPlaceholders()

	// -------------------------------------------------------------------
	// integriq#2102: a TLS client identity next to a credentialRef.
	// -------------------------------------------------------------------

	/**
	 * Empty `cert` / `ssl_key` keys are no certificate: the proxy call proceeds.
	 *
	 * The seeded BRP source ships both as "" placeholders, and `isset("")` is
	 * true, so the scope guard refused a brokered call that carried no
	 * certificate at all.
	 *
	 * @return void
	 */
	public function testPrepareAcceptsEmptyCertificateKeys(): void {
		$result = $this->service->prepare(
			config: $this->brokeredConfig(['cert' => '', 'ssl_key' => '']),
			sourceData: ['type' => 'api'],
			asynchronous: false,
		);

		$this->assertSame(self::NIL_UUID, $result['credentialId']);
	}//end testPrepareAcceptsEmptyCertificateKeys()

	/**
	 * A certificate and key held in the broker are detected as injectable, even
	 * when no authentication placeholder is present.
	 *
	 * @return void
	 */
	public function testACertificatePlaceholderIsInjectable(): void {
		$source = [
			'configuration' => [
				'cert' => ['credentialRef' => ['credentialId' => self::NIL_UUID]],
				'ssl_key' => ['credentialRef' => ['credentialName' => 'brp-client-key']],
			],
		];

		$this->assertTrue($this->service->hasInjectableCredentials($source));
		$this->assertTrue($this->service->hasInjectableTlsIdentity($source['configuration']));
		$this->assertFalse($this->service->hasInjectableTlsIdentity(['cert' => '-----BEGIN CERTIFICATE-----', 'ssl_key' => '']));
	}//end testACertificatePlaceholderIsInjectable()

	/**
	 * The BRP shape: an OAuth client secret and the client certificate and key,
	 * all three in the broker, are resolved together.
	 *
	 * @return void
	 */
	public function testSecretAndCertificateAreBothHydrated(): void {
		$broker = new FakeInjectingBroker();
		$broker->secret = 'VAULT-MATERIAL';
		$this->service->brokerInstance = $broker;

		$source = [
			'configuration' => [
				'authentication' => [
					'grant_type' => 'client_credentials',
					'client_id' => 'integriq',
					'client_secret' => ['credentialRef' => ['credentialId' => self::NIL_UUID]],
				],
				'cert' => ['credentialRef' => ['credentialId' => self::NIL_UUID]],
				'ssl_key' => [['credentialRef' => ['credentialId' => self::NIL_UUID]], 'key-passphrase'],
			],
		];

		$hydrated = $this->service->hydrateInjectableCredentials($source);

		$this->assertSame('VAULT-MATERIAL', $hydrated['configuration']['authentication']['client_secret']);
		$this->assertSame('VAULT-MATERIAL', $hydrated['configuration']['cert']);
		$this->assertSame(['VAULT-MATERIAL', 'key-passphrase'], $hydrated['configuration']['ssl_key']);
		$this->assertCount(3, $broker->resolveCalls);
	}//end testSecretAndCertificateAreBothHydrated()

	/**
	 * The merged call configuration's certificate placeholder is resolved too,
	 * and a configuration without one is returned untouched without the broker.
	 *
	 * @return void
	 */
	public function testHydrateTlsIdentityOnTheCallConfiguration(): void {
		$broker = new FakeInjectingBroker();
		$broker->secret = 'PEM-CERT';
		$this->service->brokerInstance = $broker;

		$config = $this->service->hydrateInjectableTlsIdentity(
			['cert' => ['credentialRef' => ['credentialId' => self::NIL_UUID]], 'headers' => ['Accept' => 'application/json']]
		);
		$this->assertSame('PEM-CERT', $config['cert']);
		$this->assertSame(['Accept' => 'application/json'], $config['headers']);

		$plain = ['cert' => '/etc/ssl/client.pem'];
		$this->assertSame($plain, $this->service->hydrateInjectableTlsIdentity($plain));
		$this->assertCount(1, $broker->resolveCalls);
	}//end testHydrateTlsIdentityOnTheCallConfiguration()

	/**
	 * The scope guards refuse in their order (authentication shape, credentialRef, SOAP,
	 * asynchronous, certificate), each before anything is resolved, with its whole message.
	 *
	 * @return void
	 */
	public function testPrepareRefusesInGuardOrder(): void {
		$cases = [
			'authentication-not-object' => [['authentication' => 'token'], ['type' => 'soap'], true],
			'soap-before-async' => [$this->brokeredConfig(['cert' => '/tmp/c.pem']), ['type' => 'soap'], true],
			'async-before-cert' => [$this->brokeredConfig(['cert' => '/tmp/c.pem']), [], true],
			'cert' => [$this->brokeredConfig(['cert' => '/tmp/c.pem']), [], false],
		];
		$messages = [];
		foreach ($cases as $name => [$config, $sourceData, $asynchronous]) {
			try {
				$this->service->prepare(config: $config, sourceData: $sourceData, asynchronous: $asynchronous);
				$messages[$name] = 'prepared';
			} catch (BrokeredCallConfigurationException $exception) {
				$messages[$name] = $exception->getMessage();
			}
		}

		$this->assertSame(
			[
				'authentication-not-object' => 'credentialRef requires `authentication` to be an object in the source configuration.',
				'soap-before-async' => 'credentialRef is not supported on SOAP sources (v1 scope) — the SOAP transport bypasses the brokered HTTP path.',
				'async-before-cert' => 'credentialRef does not support asynchronous dispatch (v1 scope) — the brokered call is synchronous in-process.',
				'cert' => 'A TLS client certificate (cert / ssl_key) cannot be used with a top-level authentication.credentialRef: '
					. 'the broker makes that call and cannot present the certificate. Use app-injected credentials instead: '
					. 'put a {"credentialRef": {...}} placeholder at the secret\'s own position under authentication, and at cert and ssl_key.',
			],
			$messages
		);

	}//end testPrepareRefusesInGuardOrder()

	// -------------------------------------------------------------------
	// Remaining guards: nested TLS placeholders, resolveCredentialRef(),
	// lookup failures, the real broker seams, and request derivation edges.
	// -------------------------------------------------------------------

	/**
	 * A TLS identity placeholder nested inside an array (at any depth) is injectable.
	 *
	 * @return void
	 */
	public function testANestedTlsIdentityPlaceholderIsInjectable(): void {
		$placeholder = ['credentialRef' => ['credentialId' => self::NIL_UUID]];

		$this->assertTrue(condition: $this->service->hasInjectableTlsIdentity(['cert' => [$placeholder, 'passphrase']]));
		$this->assertTrue(condition: $this->service->hasInjectableTlsIdentity(['ssl_key' => [['wrapped' => $placeholder]]]));
		$this->assertFalse(condition: $this->service->hasInjectableTlsIdentity(['ssl_key' => [['wrapped' => 'literal']]]));
	}//end testANestedTlsIdentityPlaceholderIsInjectable()

	/**
	 * resolveCredentialRef() resolves a reference to its injected secret through the broker.
	 *
	 * @return void
	 */
	public function testResolveCredentialRefReturnsTheInjectedSecret(): void {
		$broker = new FakeInjectingBroker();
		$broker->secret = 'event-broker-password';
		$this->service->brokerInstance = $broker;

		$this->assertSame(expected: 'event-broker-password', actual: $this->service->resolveCredentialRef(['credentialId' => self::NIL_UUID]));
		$this->assertSame(
			expected: [['credentialId' => self::NIL_UUID, 'appId' => 'integriq', 'actingUserId' => null]],
			actual: $broker->resolveCalls
		);
	}//end testResolveCredentialRefReturnsTheInjectedSecret()

	/**
	 * resolveCredentialRef() refuses before resolving when the broker is unavailable.
	 *
	 * @return void
	 */
	public function testResolveCredentialRefRefusesWithoutABroker(): void {
		$broker = new FakeInjectingBroker();
		$this->service->brokerInstance = $broker;
		$this->service->brokerClassAvailable = false;

		try {
			$this->service->resolveCredentialRef(['credentialId' => self::NIL_UUID]);
			$this->fail(message: 'resolved without a broker');
		} catch (BrokeredCallConfigurationException $exception) {
			$this->assertStringContainsString(needle: 'credential broker is unavailable', haystack: $exception->getMessage());
		}

		$this->assertSame(expected: [], actual: $broker->resolveCalls);
	}//end testResolveCredentialRefRefusesWithoutABroker()

	/**
	 * A sessionless injection passes the pinned owner to resolveInjectable() as the acting user.
	 *
	 * @return void
	 */
	public function testSessionlessInjectionPassesTheOwnerAsActingUser(): void {
		$this->userSession = $this->createMock(originalClassName: IUserSession::class);
		$this->userSession->method('getUser')->willReturn(null);
		$service = $this->buildService();
		$broker = new FakeInjectingBroker();
		$service->brokerInstance = $broker;

		$this->assertSame(expected: 'VAULT-SECRET', actual: $service->resolveCredentialRef(['credentialId' => self::NIL_UUID]));
		$this->assertSame(expected: 'alice', actual: $broker->resolveCalls[0]['actingUserId']);
	}//end testSessionlessInjectionPassesTheOwnerAsActingUser()

	/**
	 * A sessionless injection resolves through OpenRegister's injection contract, as the owner, when OpenRegister offers it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
	 */
	public function testSessionlessInjectionResolvesThroughTheInjectionContract(): void {
		$system = new FakeSystemOperation(secrets: [self::NIL_UUID => 'SYSTEM-SECRET']);
		$service = $this->sessionlessService(system: $system);
		$broker = new FakeInjectingBroker();
		$service->brokerInstance = $broker;

		$this->assertSame(expected: 'SYSTEM-SECRET', actual: $service->resolveCredentialRef(['credentialId' => self::NIL_UUID]));
		$this->assertSame(expected: [['resolve', self::NIL_UUID, 'integriq', FakeSystemOperation::OWNER]], actual: $system->calls);
		$this->assertSame(expected: [], actual: $broker->resolveCalls);
	}//end testSessionlessInjectionResolvesThroughTheInjectionContract()

	/**
	 * A refused system-operation resolve falls back to the owner-pinned resolve.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
	 */
	public function testARefusedSystemOperationResolveFallsBackToTheOwner(): void {
		$system = new FakeSystemOperation(secrets: []);
		$service = $this->sessionlessService(system: $system);
		$broker = new FakeInjectingBroker();
		$service->brokerInstance = $broker;

		$this->assertSame(expected: 'VAULT-SECRET', actual: $service->resolveCredentialRef(['credentialId' => self::NIL_UUID]));
		$this->assertCount(expectedCount: 1, haystack: $system->calls);
		$this->assertSame(expected: 'alice', actual: $broker->resolveCalls[0]['actingUserId']);
	}//end testARefusedSystemOperationResolveFallsBackToTheOwner()

	/**
	 * With a session the system operation is never asked.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
	 */
	public function testASessionNeverUsesTheSystemOperation(): void {
		$system = new FakeSystemOperation(secrets: [self::NIL_UUID => 'SYSTEM-SECRET']);
		$service = new TestableBrokeredCallService(
			$this->objectService,
			$this->appManager,
			$this->userSession,
			$this->userManager,
			$this->logger,
			$this->createMock(ContainerInterface::class),
			$system->credentials(),
		);
		$broker = new FakeInjectingBroker();
		$service->brokerInstance = $broker;

		$this->assertSame(expected: 'VAULT-SECRET', actual: $service->resolveCredentialRef(['credentialId' => self::NIL_UUID]));
		$this->assertSame(expected: [], actual: $system->calls);
	}//end testASessionNeverUsesTheSystemOperation()

	/**
	 * A service without a session user, over the given system-operation double.
	 *
	 * @param FakeSystemOperation $system The double.
	 *
	 * @return TestableBrokeredCallService The service.
	 */
	private function sessionlessService(FakeSystemOperation $system): TestableBrokeredCallService {
		$this->userSession = $this->createMock(originalClassName: IUserSession::class);
		$this->userSession->method('getUser')->willReturn(null);

		return new TestableBrokeredCallService(
			$this->objectService,
			$this->appManager,
			$this->userSession,
			$this->userManager,
			$this->logger,
			$this->createMock(ContainerInterface::class),
			$system->credentials(),
		);
	}//end sessionlessService()

	/**
	 * A placeholder reference with an unknown key is refused, naming the key only.
	 *
	 * @return void
	 */
	public function testAPlaceholderWithAnUnknownKeyIsRefused(): void {
		$broker = new FakeInjectingBroker();
		$this->service->brokerInstance = $broker;

		$this->expectException(exception: BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage(message: 'A credentialRef placeholder only accepts credentialId or credentialName, and an optional field (found: secret).');

		$this->service->hydrateInjectableCredentials(
			$this->injectableSource(authentication: ['apikey' => ['credentialRef' => ['credentialId' => self::NIL_UUID, 'secret' => 'leak']]])
		);
	}//end testAPlaceholderWithAnUnknownKeyIsRefused()

	/**
	 * A credentialRef with neither credentialId nor credentialName is refused.
	 *
	 * @return void
	 */
	public function testPrepareRejectsARefWithoutIdOrName(): void {
		$this->expectException(exception: BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage(message: 'credentialRef must set credentialId or credentialName.');

		$this->service->prepare(
			config: ['authentication' => ['credentialRef' => []]],
			sourceData: [],
			asynchronous: false
		);
	}//end testPrepareRejectsARefWithoutIdOrName()

	/**
	 * A per-user lookup that fails is a config error naming the provider; a malformed answer means no account.
	 *
	 * @return void
	 */
	public function testPerUserLookupFailureAndMalformedAnswer(): void {
		$this->objectService->method('findAll')->willReturnOnConsecutiveCalls(
			$this->throwException(exception: new \RuntimeException('db down')),
			['results' => 'not-a-list']
		);

		try {
			$this->serviceAs(uid: 'alice')->prepare(config: self::perUserConfig(), sourceData: [], asynchronous: false);
			$this->fail(message: 'a failed lookup must refuse');
		} catch (BrokeredCallConfigurationException $exception) {
			$this->assertSame(
				expected: 'The connected accounts at "microsoft-entra" could not be read: db down',
				actual: $exception->getMessage()
			);
		}

		$this->expectException(exception: PerUserAccountNotConnectedException::class);
		$this->serviceAs(uid: 'alice')->prepare(config: self::perUserConfig(), sourceData: [], asynchronous: false);
	}//end testPerUserLookupFailureAndMalformedAnswer()

	/**
	 * A credentialName lookup that fails is a config error naming the reference.
	 *
	 * @return void
	 */
	public function testCredentialNameLookupFailureIsAConfigError(): void {
		$this->objectService->method('findAll')->willThrowException(new \RuntimeException('index offline'));

		$this->expectException(exception: BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage(message: 'credentialRef.credentialName "doffin" could not be resolved: index offline');

		$this->service->prepare(
			config: ['authentication' => ['credentialRef' => ['credentialName' => 'doffin']]],
			sourceData: [],
			asynchronous: false
		);
	}//end testCredentialNameLookupFailureIsAConfigError()

	/**
	 * A malformed credentialName lookup answer resolves to zero credentials.
	 *
	 * @return void
	 */
	public function testCredentialNameMalformedAnswerResolvesToZero(): void {
		$this->objectService->method('findAll')->willReturn(['results' => 'not-a-list']);

		$this->expectException(exception: BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage(message: 'credentialRef.credentialName "doffin" resolves to 0 credentials');

		$this->service->prepare(
			config: ['authentication' => ['credentialRef' => ['credentialName' => 'doffin']]],
			sourceData: [],
			asynchronous: false
		);
	}//end testCredentialNameMalformedAnswerResolvesToZero()

	/**
	 * A credential load that throws is reported as a missing credential.
	 *
	 * @return void
	 */
	public function testACredentialLoadThatThrowsIsNotFound(): void {
		$this->objectService = $this->createMock(originalClassName: ObjectService::class);
		$this->objectService->method('find')->willThrowException(new \RuntimeException('gone'));
		$service = $this->buildService();

		$this->expectException(exception: BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage(message: 'The credential referenced by credentialRef ("' . self::NIL_UUID . '") was not found');

		$service->prepare(config: $this->brokeredConfig(), sourceData: [], asynchronous: false);
	}//end testACredentialLoadThatThrowsIsNotFound()

	/**
	 * A sessionless call on a broker without request() is refused, not a fatal error.
	 *
	 * @return void
	 */
	public function testSessionlessBrokerWithoutRequestIsRefused(): void {
		$this->userSession = $this->createMock(originalClassName: IUserSession::class);
		$this->userSession->method('getUser')->willReturn(null);
		$service = $this->buildService();
		$service->brokerInstance = new \stdClass();

		$this->expectException(exception: BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage(message: 'does not support the acting-user parameter');

		$service->prepare(config: $this->brokeredConfig(), sourceData: [], asynchronous: false);
	}//end testSessionlessBrokerWithoutRequestIsRefused()

	/**
	 * The production seams: the broker class is detected, and the broker is resolved from the container once.
	 *
	 * @return void
	 */
	public function testTheRealSeamsResolveTheBrokerFromTheContainerOnce(): void {
		$broker = new FakeLegacyBroker();
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->expects($this->once())
			->method('get')
			->with(BrokeredCallService::BROKER_CLASS)
			->willReturn($broker);
		$service = new BrokeredCallService(
			objectService: $this->objectService,
			appManager: $this->appManager,
			userSession: $this->userSession,
			userManager: $this->userManager,
			logger: $this->logger,
			container: $container,
		);

		$this->assertSame(
			expected: ['credentialId' => self::NIL_UUID, 'actingUserId' => null],
			actual: $service->prepare(config: $this->brokeredConfig(), sourceData: [], asynchronous: false)
		);
		$service->dispatch(credentialId: self::NIL_UUID, actingUserId: null, method: 'GET', url: 'https://x.example/a', config: []);

		$this->assertSame(expected: '/a', actual: $broker->calls[0]['path']);
	}//end testTheRealSeamsResolveTheBrokerFromTheContainerOnce()

	/**
	 * A container that cannot resolve the broker is a config error carrying the reason.
	 *
	 * @return void
	 */
	public function testTheRealSeamRefusesWhenTheContainerCannotResolveTheBroker(): void {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willThrowException(new \RuntimeException('no such service'));
		$service = new BrokeredCallService(
			objectService: $this->objectService,
			appManager: $this->appManager,
			userSession: $this->userSession,
			userManager: $this->userManager,
			logger: $this->logger,
			container: $container,
		);

		$this->expectException(exception: BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage(
			message: 'credentialRef is configured but the OpenRegister credential broker could not be resolved: no such service'
		);

		$service->prepare(config: $this->brokeredConfig(), sourceData: [], asynchronous: false);
	}//end testTheRealSeamRefusesWhenTheContainerCannotResolveTheBroker()

	/**
	 * Derivation edges: an unparsable URL, a relative path, a string query, non-array headers,
	 * an unencodable JSON body, and a lowercase Content-Type that is kept.
	 *
	 * @return void
	 */
	public function testDispatchDerivationEdges(): void {
		$broker = new FakeLegacyBroker();
		$this->service->brokerInstance = $broker;

		$this->service->dispatch(credentialId: self::NIL_UUID, actingUserId: null, method: 'GET', url: 'http:///broken', config: ['query' => 'c=3']);
		$this->service->dispatch(credentialId: self::NIL_UUID, actingUserId: null, method: 'GET', url: 'v1/items', config: ['headers' => 'Accept: x']);
		$this->service->dispatch(credentialId: self::NIL_UUID, actingUserId: null, method: 'POST', url: '/p', config: ['json' => NAN]);
		$this->service->dispatch(
			credentialId: self::NIL_UUID,
			actingUserId: null,
			method: 'POST',
			url: '/p',
			config: ['headers' => ['content-type' => 'application/vnd.api+json'], 'json' => ['a' => 1]]
		);

		$this->assertSame(expected: '/?c=3', actual: $broker->calls[0]['path']);
		$this->assertSame(expected: '/v1/items', actual: $broker->calls[1]['path']);
		$this->assertSame(expected: [], actual: $broker->calls[1]['headers']);
		$this->assertNull(actual: $broker->calls[2]['body']);
		$this->assertSame(expected: [], actual: $broker->calls[2]['headers']);
		$this->assertSame(expected: ['content-type' => 'application/vnd.api+json'], actual: $broker->calls[3]['headers']);
		$this->assertSame(expected: '{"a":1}', actual: $broker->calls[3]['body']);
	}//end testDispatchDerivationEdges()

	/**
	 * A broker answer without a status or with malformed headers adapts to a 502 with no headers.
	 *
	 * @return void
	 */
	public function testDispatchAdaptsAMalformedBrokerAnswer(): void {
		$broker = new FakeLegacyBroker();
		$broker->result = ['headers' => 'X-Bad: 1', 'body' => 'partial'];
		$this->service->brokerInstance = $broker;

		$response = $this->service->dispatch(credentialId: self::NIL_UUID, actingUserId: null, method: 'GET', url: '/', config: []);

		$this->assertSame(expected: 502, actual: $response->getStatusCode());
		$this->assertSame(expected: [], actual: $response->getHeaders());
		$this->assertSame(expected: 'partial', actual: (string) $response->getBody());
	}//end testDispatchAdaptsAMalformedBrokerAnswer()
}//end class
