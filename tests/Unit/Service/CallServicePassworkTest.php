<?php

/**
 * CallService: a `passwork-session` source in the call path (passwork-source REQ-PWK-001, task 3.1).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Exception\PassworkSessionException;
use OCA\Integriq\Outbound\Call\BodyCapturePolicy;
use OCA\Integriq\Service\AuthenticationService;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Passwork\PassworkCredentialStore;
use OCA\Integriq\Service\Passwork\PassworkSession;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use ReflectionProperty;
use Twig\Loader\ArrayLoader;

/**
 * A passwork-session source sends the brokered token, refreshes once on expiry and fails closed.
 */
final class CallServicePassworkTest extends TestCase {

	private const CREDENTIAL = '3f1c2b7e-0d4a-4e59-9a61-5c8b7e2d1f00';

	private const LOCATION = 'https://passwork.example.test';

	/**
	 * Saved objects (call logs), in order.
	 *
	 * @var array<int,array{object:array<string,mixed>,schema:string|null}>
	 */
	private array $saved = [];

	/**
	 * The credential store's contents.
	 *
	 * @var array<string,array{accessToken:string,refreshToken:string}>
	 */
	private array $stored = [];

	/**
	 * Whether the store refuses writes.
	 *
	 * @var bool
	 */
	private bool $refuseWrites = false;

	/**
	 * Every request the HTTP client double received: [method, url, options].
	 *
	 * @var array<int,array{0:string,1:string,2:array<string,mixed>}>
	 */
	private array $requests = [];

	/**
	 * The HTTP client double.
	 *
	 * @var Client&MockObject
	 */
	private Client $client;

	/**
	 * Reset the state.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->saved = [];
		$this->stored = [self::CREDENTIAL => ['accessToken' => 'access-1', 'refreshToken' => 'refresh-1']];
		$this->refuseWrites = false;
		$this->requests = [];
	}//end setUp()

	/**
	 * A CallService whose client answers like Passwork: access-1 has expired, access-2 is live.
	 *
	 * @param bool $withSession Whether the Passwork session is injected.
	 *
	 * @return CallService
	 */
	private function service(bool $withSession = true): CallService {
		$objectService = $this->createMock(originalClassName: ObjectService::class);
		$objectService->method('saveObject')->willReturnCallback(
			function ($object = [], ObjectSaveOptions $options = new ObjectSaveOptions()) {
				$this->saved[] = ['object' => $object, 'schema' => $options->target->schema];
				$entity = new ObjectEntity();
				$entity->setUuid('saved-' . count($this->saved));
				$entity->setObject($object);
				return $entity;
			}
		);

		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);
		$appConfig->method('getValueInt')->willReturnArgument(2);
		$appConfig->method('getValueBool')->willReturnArgument(2);
		$appConfig->method('getValueString')->willReturnArgument(2);

		$clock = $this->createMock(originalClassName: ClockInterface::class);
		$clock->method('now')->willReturn(new DateTimeImmutable('2026-12-14T09:00:00+00:00'));

		$brokered = $this->createMock(originalClassName: BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$this->client = $this->createMock(originalClassName: Client::class);
		$this->client->method('request')->willReturnCallback(
			function (string $method, string $url, array $options = []): Response {
				$this->requests[] = [$method, $url, $options];
				if (str_ends_with($url, PassworkSession::REFRESH_PATH) === true) {
					return new Response(200, [], '{"accessToken":"access-2","refreshToken":"refresh-2"}');
				}

				if (($options['headers']['Authorization'] ?? null) !== 'Bearer access-2') {
					return new Response(401, [], '{"code":"accessTokenExpired"}');
				}

				return new Response(200, ['Content-Type' => 'application/json'], '{"vaults":[]}');
			}
		);
		$service = new CallService(
			objectService: $objectService,
			loader: new ArrayLoader([]),
			authenticationService: $this->createMock(originalClassName: AuthenticationService::class),
			appConfig: $appConfig,
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			brokeredCallService: $brokered,
			sensitiveFieldRegistry: new SensitiveFieldRegistry(),
			bodyCapturePolicy: new BodyCapturePolicy(
				appConfig: $appConfig,
				clock: $clock,
				userSession: $this->createMock(originalClassName: IUserSession::class)
			),
			passworkSession: $withSession === true ? new PassworkSession(store: $this->store(), client: $this->client) : null,
		);

		(new ReflectionProperty(CallService::class, 'client'))->setValue($service, $this->client);
		(new ReflectionProperty(CallService::class, 'egressGuard'))->setValue($service, null);

		return $service;
	}//end service()

	/**
	 * An in-memory credential store over $this->stored.
	 *
	 * @return PassworkCredentialStore
	 */
	private function store(): PassworkCredentialStore {
		$test = $this;
		return new class ($test) implements PassworkCredentialStore {
			/**
			 * Constructor.
			 *
			 * @param CallServicePassworkTest $test The test holding the state.
			 */
			public function __construct(private readonly CallServicePassworkTest $test) {
			}//end __construct()

			/**
			 * Read a pair.
			 *
			 * @param string $credentialId The credential id.
			 *
			 * @return array{accessToken:string,refreshToken:string}
			 */
			public function read(string $credentialId): array {
				return $this->test->storedPair(credentialId: $credentialId);
			}//end read()

			/**
			 * Write a pair.
			 *
			 * @param string                                          $credentialId The credential id.
			 * @param array{accessToken:string,refreshToken:string} $pair         The pair.
			 *
			 * @return void
			 */
			public function write(string $credentialId, array $pair): void {
				$this->test->storePair(credentialId: $credentialId, pair: $pair);
			}//end write()
		};
	}//end store()

	/**
	 * The store's read.
	 *
	 * @param string $credentialId The credential id.
	 *
	 * @return array{accessToken:string,refreshToken:string}
	 */
	public function storedPair(string $credentialId): array {
		if (isset($this->stored[$credentialId]) === false) {
			throw new PassworkSessionException(message: 'The Passwork credential could not be read.');
		}

		return $this->stored[$credentialId];
	}//end storedPair()

	/**
	 * The store's write.
	 *
	 * @param string                                          $credentialId The credential id.
	 * @param array{accessToken:string,refreshToken:string} $pair         The pair.
	 *
	 * @return void
	 */
	public function storePair(string $credentialId, array $pair): void {
		if ($this->refuseWrites === true) {
			throw new PassworkSessionException(message: 'The credential write failed (RuntimeException).');
		}

		$this->stored[$credentialId] = $pair;
	}//end storePair()

	/**
	 * A passwork-session source.
	 *
	 * @param array<string,mixed> $authentication Its configuration.authentication.
	 *
	 * @return ObjectEntity
	 */
	private function source(array $authentication = ['credentialId' => self::CREDENTIAL]): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('9b0e4f7a-2c1d-4a3b-8e5f-6d7c8b9a0e1f');
		$source->setObject(
			[
				'name' => 'passwork',
				'isEnabled' => true,
				'location' => self::LOCATION,
				'auth' => 'passwork-session',
				'configuration' => [
					'headers' => ['X-Response-Format' => 'raw'],
					'authentication' => $authentication,
				],
			]
		);

		return $source;
	}//end source()

	/**
	 * The call logs written, oldest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function callLogs(): array {
		return array_values(
			array_map(
				static fn (array $save): array => $save['object'],
				array_filter($this->saved, static fn (array $save): bool => $save['schema'] === 'call_log')
			)
		);
	}//end callLogs()

	/**
	 * The requests sent to one path.
	 *
	 * @param string $suffix The URL's end.
	 *
	 * @return array<int,array{0:string,1:string,2:array<string,mixed>}>
	 */
	private function requestsTo(string $suffix): array {
		return array_values(array_filter($this->requests, static fn (array $request): bool => str_ends_with($request[1], $suffix)));
	}//end requestsTo()

	/**
	 * An expired token is renewed, written back under the same id, and the call succeeds; the next call needs no refresh.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#scenario-an-expired-token-is-renewed-and-the-call-succeeds
	 */
	public function testAnExpiredTokenIsRenewedAndTheCallSucceeds(): void {
		$service = $this->service();

		$service->call(
			source: $this->source(),
			endpoint: '/api/v1/vaults',
			config: ['headers' => ['x-master-key-hash' => 'master-hash']]
		);

		$vaults = $this->requestsTo(suffix: '/api/v1/vaults');
		self::assertCount(2, $vaults);
		self::assertSame('Bearer access-1', $vaults[0][2]['headers']['Authorization']);
		self::assertSame('Bearer access-2', $vaults[1][2]['headers']['Authorization']);
		self::assertSame('raw', $vaults[1][2]['headers']['X-Response-Format']);

		$refreshes = $this->requestsTo(suffix: PassworkSession::REFRESH_PATH);
		self::assertCount(1, $refreshes);
		self::assertSame(self::LOCATION . PassworkSession::REFRESH_PATH, $refreshes[0][1]);
		self::assertSame('Bearer access-1', $refreshes[0][2]['headers']['Authorization']);
		self::assertSame('master-hash', $refreshes[0][2]['headers'][PassworkSession::MASTER_KEY_HEADER]);
		self::assertSame(['refreshToken' => 'refresh-1'], $refreshes[0][2]['json']);

		self::assertSame(['accessToken' => 'access-2', 'refreshToken' => 'refresh-2'], $this->stored[self::CREDENTIAL]);
		self::assertSame(200, $this->callLogs()[0]['statusCode']);
		self::assertStringNotContainsString('access-', (string)json_encode($this->callLogs()[0]));

		$this->requests = [];
		$service->call(source: $this->source(), endpoint: '/api/v1/vaults');
		self::assertCount(1, $this->requests);
		self::assertSame('Bearer access-2', $this->requests[0][2]['headers']['Authorization']);
	}//end testAnExpiredTokenIsRenewedAndTheCallSucceeds()

	/**
	 * A refused write answers an error naming the write, the call is not repeated, the pair stays.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#scenario-a-failed-write-keeps-the-old-pair-and-fails-closed
	 */
	public function testAFailedWriteKeepsTheOldPairAndFailsClosed(): void {
		$this->refuseWrites = true;

		$callLog = $this->service()->call(source: $this->source(), endpoint: '/api/v1/vaults');

		self::assertCount(1, $this->requestsTo(suffix: '/api/v1/vaults'));
		self::assertSame(['accessToken' => 'access-1', 'refreshToken' => 'refresh-1'], $this->stored[self::CREDENTIAL]);
		self::assertSame(502, $this->callLogs()[0]['statusCode']);
		$answer = json_decode((string)$callLog->getObject()['response']['body'], true);
		self::assertStringContainsString('credential write', $answer['error']);
	}//end testAFailedWriteKeepsTheOldPairAndFailsClosed()

	/**
	 * A passwork-session source that names no credential sends nothing and answers an error.
	 *
	 * @return void
	 */
	public function testASourceWithoutACredentialIdSendsNothing(): void {
		$callLog = $this->service()->call(source: $this->source(authentication: []), endpoint: '/api/v1/vaults');

		self::assertSame([], $this->requests);
		self::assertSame(502, $this->callLogs()[0]['statusCode']);
		$answer = json_decode((string)$callLog->getObject()['response']['body'], true);
		self::assertStringContainsString('credentialId', $answer['error']);
	}//end testASourceWithoutACredentialIdSendsNothing()

	/**
	 * A caller's own Authorization header never replaces the session's token.
	 *
	 * @return void
	 */
	public function testTheCallersAuthorizationHeaderIsReplaced(): void {
		$this->stored[self::CREDENTIAL]['accessToken'] = 'access-2';

		$this->service()->call(
			source: $this->source(),
			endpoint: '/api/v1/vaults',
			config: ['headers' => ['authorization' => 'Bearer forged']]
		);

		self::assertCount(1, $this->requests);
		$headers = $this->requests[0][2]['headers'];
		self::assertSame('Bearer access-2', $headers['Authorization']);
		self::assertArrayNotHasKey('authorization', $headers);
	}//end testTheCallersAuthorizationHeaderIsReplaced()

	/**
	 * An asynchronous dispatch of a passwork-session source settles synchronously into a promise.
	 *
	 * @return void
	 */
	public function testAnAsynchronousDispatchIsSettled(): void {
		$service = $this->service();
		$config = [];
		$dispatch = new ReflectionMethod(CallService::class, 'dispatchRequest');

		$promise = $dispatch->invokeArgs(
			$service,
			[
				$this->source(),
				['method' => 'GET', 'url' => self::LOCATION . '/api/v1/vaults', 'endpoint' => '/api/v1/vaults', 'brokeredCredential' => null],
				&$config,
				true,
			]
		);

		self::assertInstanceOf(PromiseInterface::class, $promise);
		self::assertSame(200, $promise->wait()->getStatusCode());
		self::assertCount(1, $this->requestsTo(suffix: PassworkSession::REFRESH_PATH));
	}//end testAnAsynchronousDispatchIsSettled()

	/**
	 * Without the session (a hand-built service) a passwork-session source is refused, not sent unauthenticated.
	 *
	 * @return void
	 */
	public function testWithoutTheSessionTheSourceIsRefused(): void {
		$callLog = $this->service(withSession: false)->call(source: $this->source(), endpoint: '/api/v1/vaults');

		self::assertSame([], $this->requests);
		$answer = json_decode((string)$callLog->getObject()['response']['body'], true);
		self::assertStringContainsString('not available', $answer['error']);
	}//end testWithoutTheSessionTheSourceIsRefused()

	/**
	 * Any other source is sent exactly as before, with no Authorization added.
	 *
	 * @return void
	 */
	public function testAnOrdinarySourceIsUntouched(): void {
		$source = new ObjectEntity();
		$source->setUuid('1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d');
		$source->setObject(['name' => 'plain', 'isEnabled' => true, 'location' => self::LOCATION]);

		$this->service()->call(source: $source, endpoint: '/api/v1/vaults');

		self::assertCount(1, $this->requests);
		self::assertArrayNotHasKey('Authorization', ($this->requests[0][2]['headers'] ?? []));
		self::assertSame(401, $this->callLogs()[0]['statusCode']);
	}//end testAnOrdinarySourceIsUntouched()
}//end class
