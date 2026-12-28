<?php

/**
 * Unit tests: a read-only source sends only reads, whatever the caller, the flow or the configuration asks.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-a-read-only-source-sends-only-reads-req-rog-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Outbound\Call\BodyCapturePolicy;
use OCA\Integriq\Service\AuthenticationService;
use OCA\Integriq\Service\Call\CallRequest;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Twig\Loader\ArrayLoader;

/**
 * The read-only guard in CallService, through call(), callAsync() and relay().
 */
class CallServiceReadOnlySourceTest extends TestCase {

	/**
	 * Objects saved through the object service: [object, schema].
	 *
	 * @var array<int,array{object:array<string,mixed>,schema:string|null}>
	 */
	private array $saved = [];

	/**
	 * A session-login description, as the e-Boekhouden package ships it (synthetic).
	 */
	private const SESSION_LOGIN = [
		'auth'          => 'session-login',
		'configuration' => [
			'authentication' => [
				'login'  => ['method' => 'POST', 'endpoint' => '/v1/session', 'body' => ['source' => 'test'], 'tokenPath' => 'token'],
				'send'   => ['header' => 'Authorization'],
				'logout' => ['method' => 'DELETE', 'endpoint' => '/v1/session'],
			],
		],
	];

	/**
	 * The HTTP client double.
	 *
	 * @var Client&MockObject
	 */
	private Client $client;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * A CallService whose HTTP client is a double.
	 *
	 * @return CallService
	 */
	private function service(): CallService {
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
		$clock->method('now')->willReturn(new DateTimeImmutable('2026-12-22T12:00:00+00:00'));

		$brokered = $this->createMock(originalClassName: BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$this->logger = $this->createMock(originalClassName: LoggerInterface::class);

		$service = new CallService(
			objectService: $objectService,
			loader: new ArrayLoader([]),
			authenticationService: $this->createMock(originalClassName: AuthenticationService::class),
			appConfig: $appConfig,
			logger: $this->logger,
			brokeredCallService: $brokered,
			sensitiveFieldRegistry: new SensitiveFieldRegistry(),
			bodyCapturePolicy: new BodyCapturePolicy(
				appConfig: $appConfig,
				clock: $clock,
				userSession: $this->createMock(originalClassName: IUserSession::class)
			),
		);

		$this->client = $this->createMock(originalClassName: Client::class);
		(new ReflectionProperty(CallService::class, 'client'))->setValue($service, $this->client);
		(new ReflectionProperty(CallService::class, 'egressGuard'))->setValue($service, null);
		(new ReflectionProperty(CallService::class, 'egressGuardSettled'))->setValue($service, true);

		return $service;
	}//end service()

	/**
	 * A read-only source that declares its login and logout, as a package ships it.
	 *
	 * @param array<string,mixed> $extra Fields an admin added or changed after import.
	 *
	 * @return ObjectEntity
	 */
	private function source(array $extra = []): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('0c7a3b2e-9f41-4d6a-8e15-2b3c4d5e6f70');
		$source->setObject(
			array_replace(
				[
					'name'          => 'accounting',
					'isEnabled'     => true,
					'location'      => 'https://boeken.example.invalid',
					'readOnly'      => true,
					'readOnlyAllow' => [
						['method' => 'POST', 'endpoint' => '/v1/session'],
						['method' => 'DELETE', 'endpoint' => '/v1/session'],
					],
				],
				$extra
			)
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
				static fn (array $row): array => $row['object'],
				array_filter($this->saved, static fn (array $row): bool => $row['schema'] === 'call_log')
			)
		);
	}//end callLogs()

	/**
	 * Every write a flow node or caller can ask for.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function writes(): array {
		return [
			'POST'              => ['POST', '/v1/mutation'],
			'PUT'               => ['PUT', '/v1/relation/7'],
			'PATCH'             => ['PATCH', '/v1/relation/7'],
			'DELETE'            => ['DELETE', '/v1/mutation/12'],
			'lower-case post'   => ['post', '/v1/mutation'],
			'login method, other path' => ['POST', '/v1/mutation?x=/v1/session'],
			'login path walked' => ['POST', '/v1/session/../mutation'],
			'logout on data'    => ['DELETE', '/v1/relation/7'],
			'HEAD'              => ['HEAD', '/v1/ledger'],
		];
	}//end writes()

	/**
	 * A write never reaches the HTTP client and leaves a 403 call log naming it.
	 *
	 * @param string $method   The method.
	 * @param string $endpoint The endpoint.
	 *
	 * @return void
	 */
	#[DataProvider('writes')]
	public function testAWriteIsRefusedBeforeAnythingIsSent(string $method, string $endpoint): void {
		$service = $this->service();
		$this->client->expects($this->never())->method('request');
		$this->client->expects($this->never())->method('requestAsync');
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains(string: 'read-only'));

		$service->call(source: $this->source(), endpoint: $endpoint, method: $method);

		$this->assertSame(expected: 403, actual: $this->callLogs()[0]['statusCode']);
		$this->assertStringContainsString(needle: strtoupper($method), haystack: $this->callLogs()[0]['statusMessage']);
	}//end testAWriteIsRefusedBeforeAnythingIsSent()

	/**
	 * A flow edited after import: method overrides in the call configuration and on the
	 * source itself are judged on the method they resolve to.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:array<string,mixed>,2:string}>
	 */
	public static function editedAfterImport(): array {
		return [
			'source createMethod'               => [['configuration' => ['createMethod' => 'PUT']], [], 'POST'],
			'source listMethod turns a read into DELETE' => [['configuration' => ['listMethod' => 'DELETE']], [], 'GET'],
			'call updateMethod'                 => [[], ['updateMethod' => 'PATCH'], 'PUT'],
			'call destroyMethod'                => [[], ['destroyMethod' => 'DELETE'], 'DELETE'],
			'call config tries to lift the guard' => [
				[],
				['readOnly' => false, 'readOnlyAllow' => [['method' => 'POST', 'endpoint' => '/v1/mutation']]],
				'POST',
			],
			'source configuration tries to lift the guard' => [['configuration' => ['readOnly' => false]], [], 'POST'],
			'GET with a method-override header' => [[], ['headers' => ['X-HTTP-Method-Override' => 'DELETE']], 'GET'],
			'GET with an x-http-method header in lower case' => [[], ['headers' => ['x-http-method' => 'PUT']], 'GET'],
		];
	}//end editedAfterImport()

	/**
	 * Whatever the flow or the configuration says, no write leaves the process.
	 *
	 * @param array<string,mixed> $sourceExtra What an admin changed on the source.
	 * @param array<string,mixed> $config      The call configuration a flow node sends.
	 * @param string              $method      The method the flow node asks for.
	 *
	 * @return void
	 */
	#[DataProvider('editedAfterImport')]
	public function testAnEditedFlowCannotWrite(array $sourceExtra, array $config, string $method): void {
		$service = $this->service();
		$this->client->expects($this->never())->method('request');

		$service->call(source: $this->source(extra: $sourceExtra), endpoint: '/v1/mutation', method: $method, config: $config);

		$this->assertSame(expected: 403, actual: $this->callLogs()[0]['statusCode']);
	}//end testAnEditedFlowCannotWrite()

	/**
	 * Reads and the declared login and logout go out.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function allowed(): array {
		return [
			'a read'                  => ['GET', '/v1/mutation?limit=2000&id[gt]=10'],
			'the declared login'      => ['POST', '/v1/session'],
			'the declared logout'     => ['DELETE', '/v1/session'],
			'the login, lower case'   => ['post', '/v1/session'],
		];
	}//end allowed()

	/**
	 * An allowed call is sent with its own method.
	 *
	 * @param string $method   The method.
	 * @param string $endpoint The endpoint.
	 *
	 * @return void
	 */
	#[DataProvider('allowed')]
	public function testAReadAndTheDeclaredSessionCallsGoOut(string $method, string $endpoint): void {
		$service = $this->service();
		$sent = null;
		$this->client->expects($this->once())->method('request')->willReturnCallback(
			static function (string $method) use (&$sent): Response {
				$sent = $method;
				return new Response(200, [], '{}');
			}
		);

		$service->call(source: $this->source(), endpoint: $endpoint, method: $method);

		$this->assertSame(expected: 200, actual: $this->callLogs()[0]['statusCode']);
		$this->assertSame(expected: strtoupper($method), actual: strtoupper((string)$sent));
	}//end testAReadAndTheDeclaredSessionCallsGoOut()

	/**
	 * A session-login source logs in through its declared login, then sends the read with the token (REQ-SLG-001).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#scenario-the-first-call-logs-in-and-carries-the-session-token
	 */
	public function testASessionLoginSourceLogsInThroughTheEngine(): void {
		$service = $this->service();
		$sent = [];
		$answers = ['{"token":"t1"}', '[]'];
		$this->client->expects($this->exactly(count: 2))->method('request')->willReturnCallback(
			static function (string $method, string $url, array $options = []) use (&$sent, &$answers): Response {
				$sent[] = [$method, $url, ($options['headers']['Authorization'] ?? null)];
				return new Response(200, [], (string)array_shift($answers));
			}
		);

		$service->call(source: $this->source(extra: self::SESSION_LOGIN), endpoint: '/v1/ledger', method: 'GET');

		$this->assertSame(expected: ['POST', 'https://boeken.example.invalid/v1/session', null], actual: $sent[0]);
		$this->assertSame(expected: ['GET', 't1'], actual: [$sent[1][0], $sent[1][2]]);
		$this->assertSame(expected: 200, actual: $this->callLogs()[0]['statusCode']);
	}//end testASessionLoginSourceLogsInThroughTheEngine()

	/**
	 * A read-only session-login source without its login in readOnlyAllow sends nothing at all.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#scenario-a-read-only-source-that-does-not-declare-its-login-sends-nothing
	 */
	public function testAnUndeclaredSessionLoginSendsNothing(): void {
		$service = $this->service();
		$this->client->expects($this->never())->method('request');

		$service->call(source: $this->source(extra: self::SESSION_LOGIN + ['readOnlyAllow' => []]), endpoint: '/v1/ledger', method: 'GET');

		$this->assertSame(expected: 502, actual: $this->callLogs()[0]['statusCode']);
	}//end testAnUndeclaredSessionLoginSendsNothing()

	/**
	 * A source that is not read-only: readOnly absent, null or false.
	 *
	 * @return array<string,array{0:mixed}>
	 */
	public static function notReadOnly(): array {
		return [
			'false' => [false],
			'null'  => [null],
		];
	}//end notReadOnly()

	/**
	 * A write to a source that is not read-only goes out unchanged.
	 *
	 * @param mixed $readOnly The source's readOnly value.
	 *
	 * @return void
	 */
	#[DataProvider('notReadOnly')]
	public function testAnUnguardedSourceStillWrites(mixed $readOnly): void {
		$service = $this->service();
		$this->client->expects($this->once())->method('request')->willReturn(new Response(201, [], '{}'));

		$service->call(source: $this->source(extra: ['readOnly' => $readOnly]), endpoint: '/v1/mutation', method: 'POST');

		$this->assertSame(expected: 201, actual: $this->callLogs()[0]['statusCode']);
	}//end testAnUnguardedSourceStillWrites()

	/**
	 * A mistyped switch still guards the source (fails closed).
	 *
	 * @return void
	 */
	public function testAMistypedSwitchStillGuards(): void {
		$service = $this->service();
		$this->client->expects($this->never())->method('request');

		$service->call(source: $this->source(extra: ['readOnly' => 'yes']), endpoint: '/v1/mutation', method: 'POST');

		$this->assertSame(expected: 403, actual: $this->callLogs()[0]['statusCode']);
	}//end testAMistypedSwitchStillGuards()

	/**
	 * The asynchronous path is guarded too: it settles with the refusal and sends nothing.
	 *
	 * @return void
	 */
	public function testCallAsyncIsGuarded(): void {
		$service = $this->service();
		$this->client->expects($this->never())->method('requestAsync');
		$this->client->expects($this->never())->method('request');

		$log = $service->callAsync(source: $this->source(), endpoint: '/v1/mutation', method: 'PUT')->wait();

		$this->assertSame(expected: 403, actual: $log->getObject()['statusCode']);
	}//end testCallAsyncIsGuarded()

	/**
	 * The relay path is guarded too.
	 *
	 * @return void
	 */
	public function testRelayIsGuarded(): void {
		$service = $this->service();
		$this->client->expects($this->never())->method('request');

		$log = $service->relay(
			source: $this->source(),
			request: new CallRequest(
				endpoint: '/v1/mutation',
				method: 'PATCH',
				config: [],
				sink: fopen('php://memory', 'w+'),
				onHeaders: static function (): void {
				}
			)
		);

		$this->assertSame(expected: 403, actual: $log->getObject()['statusCode']);
	}//end testRelayIsGuarded()
}//end class
