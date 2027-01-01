<?php

/**
 * Unit tests for CallService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Adapters\Slo\SloCurriculumClientHttp;
use OCA\Integriq\Outbound\Call\BodyCapturePolicy;
use OCA\Integriq\Service\AuthenticationService;
use OCA\Integriq\Service\BrokeredCallConfigurationException;
use OCA\Integriq\Service\PerUserAccountNotConnectedException;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\Integriq\Tests\Support\LegacyObjectArgs;
use OCA\Integriq\Tests\Helpers\RenderBoundarySimulatingObjectService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Twig\Loader\ArrayLoader;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests for the outbound call service (OR cutover — no deleted Db types).
 */
class CallServiceTest extends TestCase {

	/**
	 * @var CallService
	 */
	private CallService $service;

	/**
	 * @var ObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $objectService;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objectService = ObjectServiceMockBuilder::make($this);

		$authService = $this->createMock(AuthenticationService::class);
		$appConfig = $this->createMock(IAppConfig::class);
		$logger = $this->createMock(LoggerInterface::class);

		// IAppConfig::hasKey defaults to false so no retention config is applied.
		$appConfig->method('hasKey')->willReturn(false);

		// CallService constructor signature (6 args): ORObjectService,
		// ArrayLoader, AuthenticationService, IAppConfig, LoggerInterface,
		// BrokeredCallService (source-broker-credentials). The previous
		// version passed only 4 — the LoggerInterface arg was added by #1011
		// (security-policy warnings) but the test wasn't updated, causing 5
		// ArgumentCountErrors that only surfaced once #1023 unblocked setUp()
		// and the post-#1024 Service-suite peel (#1026) brought the remaining
		// 3 cited #1025 suites to green.
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$this->service = new CallService(
			$this->objectService,
			new ArrayLoader([]),
			$authService,
			$appConfig,
			$logger,
			$brokered,
			new SensitiveFieldRegistry(),
			new BodyCapturePolicy(appConfig: $appConfig),
		);
	}//end setUp()

	/**
	 * Captured saveObject() invocations from buildBrokeredCallService().
	 *
	 * @var array
	 */
	private array $saved = [];

	/**
	 * Build a CallService with a capturing ObjectService and the given broker double.
	 *
	 * @param BrokeredCallService|\PHPUnit\Framework\MockObject\MockObject $brokered The brokered-call double.
	 *
	 * @return CallService
	 */
	private function buildBrokeredCallService($brokered): CallService {
		$this->saved = [];

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('saveObject')->willReturnCallback(
			function ($object = [], ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true) {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$this->saved[] = [
					'object' => $object,
					'register' => $register,
					'schema' => $schema,
					'uuid' => $uuid,
					'rbac' => $_rbac,
				];
				$entity = new ObjectEntity();
				$entity->setUuid('saved-' . count($this->saved));
				$entity->setObject(is_array($object) === true ? $object : []);

				return $entity;
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		return new CallService(
			$objectService,
			new ArrayLoader([]),
			$this->createMock(AuthenticationService::class),
			$appConfig,
			$this->createMock(LoggerInterface::class),
			$brokered,
			new SensitiveFieldRegistry(),
			new BodyCapturePolicy(appConfig: $appConfig),
		);
	}//end buildBrokeredCallService()

	/**
	 * Hydrate an enabled brokered source entity.
	 *
	 * The location deliberately points at a non-resolvable host: if the
	 * engine ever fell back to the Guzzle client, the call would surface as a
	 * synthetic 503 ConnectException log — not the brokered response asserted
	 * by the tests below.
	 *
	 * @param array|null $configuration Source configuration override.
	 *
	 * @return ObjectEntity
	 */
	private function makeBrokeredSource(?array $configuration = null): ObjectEntity {
		if ($configuration === null) {
			$configuration = [
				'authentication' => [
					'credentialRef' => ['credentialId' => '00000000-0000-0000-0000-000000000000'],
				],
			];
		}

		$source = new ObjectEntity();
		$source->setUuid('source-uuid-1');
		$source->setObject(
			[
				'name' => 'brokered-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'configuration' => $configuration,
			]
		);

		return $source;
	}//end makeBrokeredSource()

	/**
	 * Return the captured call_log payloads.
	 *
	 * @return array
	 */
	private function savedCallLogs(): array {
		return array_values(
			array_filter(
				$this->saved,
				function ($row) {
					return ($row['schema'] === 'call_log');
				}
			)
		);
	}//end savedCallLogs()

	/**
	 * A brokered call bypasses Guzzle and persists a normal-envelope CallLog.
	 *
	 * REQ-SBC-002: dispatch goes through the broker double (statusCode 200
	 * against an unresolvable host proves the Guzzle client was not invoked)
	 * and the persisted CallLog carries the standard request/response envelope.
	 *
	 * @return void
	 */
	public function testBrokeredCallBypassesGuzzleAndPersistsNormalCallLog(): void {
		$dispatched = [];
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(true);
		$brokered->method('prepare')->willReturn(
			[
				'credentialId' => '00000000-0000-0000-0000-000000000000',
				'actingUserId' => null,
			]
		);
		$brokered->expects($this->once())
			->method('dispatch')
			->willReturnCallback(
				function (string $credentialId, ?string $actingUserId, string $method, string $url, array $config) use (&$dispatched) {
					$dispatched[] = [
						'credentialId' => $credentialId,
						'actingUserId' => $actingUserId,
						'method' => $method,
						'url' => $url,
						'config' => $config,
					];

					return new Response(200, ['Content-Type' => ['application/json']], '{"ok":true}');
				}
			);

		$service = $this->buildBrokeredCallService($brokered);
		$callLog = $service->call(source: $this->makeBrokeredSource(), endpoint: '/v1/items');

		$this->assertSame('00000000-0000-0000-0000-000000000000', $dispatched[0]['credentialId']);
		$this->assertSame('GET', $dispatched[0]['method']);
		$this->assertSame('https://api.example.invalid/v1/items', $dispatched[0]['url']);
		// The stripped config never carries authentication material.
		$this->assertArrayNotHasKey('authentication', $dispatched[0]['config']);

		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$log = $logs[0]['object'];
		$this->assertSame(200, $log['statusCode']);
		$this->assertSame('source-uuid-1', $log['source']);
		$this->assertArrayHasKey('request', $log);
		$this->assertArrayHasKey('response', $log);
		$this->assertSame('GET', $log['request']['method']);
		$this->assertArrayHasKey('responseTime', $log['response']);
		$this->assertInstanceOf(ObjectEntity::class, $callLog);
	}//end testBrokeredCallBypassesGuzzleAndPersistsNormalCallLog()

	/**
	 * persistLog:false (the interactive "Test connection" path) returns the live
	 * response WITHOUT writing a CallLog.
	 *
	 * The expensive OpenRegister object save is skipped entirely, yet the returned
	 * entity still carries the full request/response envelope so the UI can render it.
	 *
	 * @return void
	 */
	public function testTransientCallSkipsCallLogPersistence(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(true);
		$brokered->method('prepare')->willReturn(
			[
				'credentialId' => '00000000-0000-0000-0000-000000000000',
				'actingUserId' => null,
			]
		);
		$brokered->method('dispatch')->willReturn(
			new Response(200, ['Content-Type' => ['application/json']], '{"ok":true}')
		);

		$service = $this->buildBrokeredCallService($brokered);
		$callLog = $service->call(
			source: $this->makeBrokeredSource(),
			endpoint: '/v1/items',
			persistLog: false
		);

		// No CallLog was written — the whole point of the transient path.
		$this->assertCount(0, $this->savedCallLogs(), 'persistLog:false must not save a call_log');

		// …but the response envelope is still returned for the UI to display.
		$this->assertInstanceOf(ObjectEntity::class, $callLog);
		$result = $callLog->getObject();
		$this->assertArrayHasKey('response', $result);
		$this->assertSame(200, $result['response']['statusCode']);
		$this->assertSame('source-uuid-1', $result['source']);
		$this->assertSame('GET', $result['request']['method']);
	}//end testTransientCallSkipsCallLogPersistence()

	/**
	 * A brokered config error persists a synthetic 409 CallLog; dispatch never runs.
	 *
	 * REQ-SBC-001: sibling embedded secrets are a hard config error — no
	 * outbound request is dispatched, brokered or Guzzle.
	 *
	 * @return void
	 */
	public function testBrokeredConfigErrorPersists409EarlyLog(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(true);
		$brokered->method('prepare')->willThrowException(
			new BrokeredCallConfigurationException(
				message: 'Embedded authentication fields are forbidden alongside credentialRef (found: client_secret).'
			)
		);
		$brokered->expects($this->never())->method('dispatch');

		$service = $this->buildBrokeredCallService($brokered);
		$service->call(source: $this->makeBrokeredSource(), endpoint: '/v1/items');

		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$this->assertSame(409, $logs[0]['object']['statusCode']);
		$this->assertStringContainsString('forbidden alongside credentialRef', $logs[0]['object']['statusMessage']);
		// call_log is admin-only in the register (REQ-OCD-012): the engine writes
		// the early error record past RBAC, or a non-admin's call loses its log.
		$this->assertFalse($logs[0]['rbac'], 'The early error call_log must be written with _rbac: false');
	}//end testBrokeredConfigErrorPersists409EarlyLog()

	/**
	 * A caller without a connected account at a per-user source is not a
	 * configuration fault: no 409 log is written and the refusal reaches the
	 * endpoint, which answers the connect prompt (sources-per-user-oauth REQ-PUOA-002).
	 *
	 * @return void
	 */
	public function testAMissingPerUserAccountIsNotLoggedAsAConfigError(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(true);
		$brokered->method('prepare')->willThrowException(new PerUserAccountNotConnectedException(provider: 'microsoft'));
		$brokered->expects($this->never())->method('dispatch');

		$service = $this->buildBrokeredCallService($brokered);
		try {
			$service->call(source: $this->makeBrokeredSource(), endpoint: '/v1/items');
			$this->fail('the missing account must reach the caller');
		} catch (PerUserAccountNotConnectedException $exception) {
			$this->assertSame('microsoft', $exception->getProvider());
		}

		$this->assertSame([], $this->savedCallLogs());
	}//end testAMissingPerUserAccountIsNotLoggedAsAConfigError()

	/**
	 * Broker unavailable soft-fails as a 409 config log with NO fallback dispatch.
	 *
	 * REQ-SBC-004: only the synthetic 409 log is persisted — no call_log with
	 * an upstream status exists, proving no embedded-secret fallback ran.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-broker-absent-soft-fails-with-a-config-error-no-fallback
	 */
	public function testBrokeredSoftFailWithoutBrokerNeverFallsBack(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(true);
		$brokered->method('prepare')->willThrowException(
			new BrokeredCallConfigurationException(
				message: 'credentialRef is configured but the OpenRegister credential broker is unavailable.'
			)
		);
		$brokered->expects($this->never())->method('dispatch');

		$service = $this->buildBrokeredCallService($brokered);
		$service->call(source: $this->makeBrokeredSource(), endpoint: '/v1/items');

		$this->assertCount(1, $this->saved);
		$this->assertSame('call_log', $this->saved[0]['schema']);
		$this->assertSame(409, $this->saved[0]['object']['statusCode']);
		$this->assertStringContainsString('credential broker is unavailable', $this->saved[0]['object']['statusMessage']);
	}//end testBrokeredSoftFailWithoutBrokerNeverFallsBack()

	/**
	 * Brokered CallLogs run through the same redaction pipeline as Guzzle logs.
	 *
	 * REQ-SBC-004 (task 12 fixture): a secret-looking request header is
	 * redacted in the persisted request config, and a response body echoing
	 * the value is scrubbed — identical to the Guzzle-path redaction tests.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-the-brokered-dispatch-path-redacts-identically-to-the-legacy-guzzle-path
	 */
	public function testBrokeredCallLogRedactsSecretsLikeGuzzlePath(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(true);
		$brokered->method('prepare')->willReturn(
			[
				'credentialId' => '00000000-0000-0000-0000-000000000000',
				'actingUserId' => null,
			]
		);
		$brokered->method('dispatch')->willReturn(
			new Response(500, [], 'upstream error echoing sekret-value-123 back')
		);

		$configuration = [
			'headers' => ['X-Api-Key' => 'sekret-value-123'],
			'authentication' => [
				'credentialRef' => ['credentialId' => '00000000-0000-0000-0000-000000000000'],
			],
		];

		$service = $this->buildBrokeredCallService($brokered);
		$service->call(source: $this->makeBrokeredSource(configuration: $configuration), endpoint: '/v1/items');

		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$log = $logs[0]['object'];
		$this->assertSame(500, $log['statusCode']);
		// Request header value redacted.
		$this->assertSame('***REDACTED***', $log['request']['headers']['X-Api-Key']);
		// Outside an investigation window the response body is not stored at all
		// (outbound-call-log REQ-OCD-001); the replay request is redacted too.
		$this->assertArrayNotHasKey('body', $log['response']);
		$this->assertSame('***REDACTED***', $log['replayRequest']['headers']['X-Api-Key']);
		$this->assertStringNotContainsString('sekret-value-123', json_encode($log));
	}//end testBrokeredCallLogRedactsSecretsLikeGuzzlePath()

	/**
	 * TC-9 / secret-hygiene Task 2 — the non-brokered Guzzle-dispatch path
	 * redacts an authenticated call's CallLog identically to the brokered
	 * path, AND the real outbound Guzzle request still carried the genuine,
	 * unredacted Authorization header (redaction applies only to the
	 * persisted copy, never to the live request).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 * @spec openspec/specs/source-management/spec.md#scenario-bearer-auth-header-is-applied
	 * @spec openspec/specs/execution-trace/spec.md#scenario-forced-replay-resolves-live-credentials-never-the-redacted-snapshot
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-a-calllog-written-after-an-authenticated-call-contains-no-plaintext-authorization-header
	 */
	public function testGuzzlePathCallLogRedactsAuthorizationHeaderWithoutAffectingRealRequest(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$service = $this->buildBrokeredCallService($brokered);

		// Swap in a mock Guzzle client so the "outbound call" is captured
		// in-process instead of hitting the network — the mock is invoked
		// with the SAME (unredacted) $config the engine would otherwise send
		// to a real upstream.
		$capturedConfig = null;
		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->expects($this->once())
			->method('request')
			->willReturnCallback(
				function (string $method, string $url, array $config) use (&$capturedConfig) {
					$capturedConfig = $config;

					return new Response(200, [], '{"ok":true}');
				}
			);

		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$configuration = [
			'headers' => ['Authorization' => 'Bearer live-secret-token-123'],
		];

		$service->call(source: $this->makeBrokeredSource(configuration: $configuration), endpoint: '/v1/items');

		// The real outbound request carried the genuine, unredacted header.
		$this->assertSame('Bearer live-secret-token-123', $capturedConfig['headers']['Authorization']);

		// The persisted CallLog is redacted and carries no plaintext secret anywhere.
		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$log = $logs[0]['object'];
		$this->assertSame('***REDACTED***', $log['request']['headers']['Authorization']);
		$this->assertStringNotContainsString('live-secret-token-123', json_encode($log));
	}//end testGuzzlePathCallLogRedactsAuthorizationHeaderWithoutAffectingRealRequest()

	/**
	 * The trace's call step carries the call log's redacted request and
	 * response exactly: one redaction, two records of it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-the-call-steps-snapshot-matches-the-call_logs-redacted-requestresponse-byte-for-byte
	 * @spec openspec/specs/execution-trace/spec.md#scenario-the-call-step-s-snapshot-matches-the-call-log-s-redacted-request-response-byte-for-byte
	 * @spec openspec/specs/execution-trace/spec.md#scenario-an-endpoint-call-mints-one-traceid-shared-by-every-downstream-step
	 */
	public function testTheTracedCallStepMatchesTheRedactedCallLog(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$service = $this->buildBrokeredCallService($brokered);

		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->method('request')->willReturn(new Response(200, ['Set-Cookie' => 'session=abc'], '{"access_token":"issued-1","ok":true}'));
		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setValue($service, $mockClient);

		$trace = new \OCA\Integriq\Service\Helper\ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'ep-1', triggeredBy: 'http');
		$service->call(
			source: $this->makeBrokeredSource(configuration: ['headers' => ['Authorization' => 'Bearer live-client-secret']]),
			endpoint: '/oauth/token',
			method: 'POST',
			config: ['logBody' => true],
			trace: $trace
		);

		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$steps = array_values(array_filter($trace->getSteps(), static fn (array $step): bool => $step['type'] === 'call'));
		$this->assertCount(1, $steps);

		$this->assertSame(json_encode($logs[0]['object']['request']), json_encode($steps[0]['input']), 'The step input is the logged request');
		$this->assertSame(json_encode($logs[0]['object']['response']), json_encode($steps[0]['output']), 'The step output is the logged response');
		$this->assertSame('***REDACTED***', $steps[0]['input']['headers']['Authorization'], 'The step carries the redacted credential');
		$this->assertStringNotContainsString('live-client-secret', json_encode($steps[0]));
	}//end testTheTracedCallStepMatchesTheRedactedCallLog()

	/**
	 * Call a source with extra top-level fields through a captured Guzzle
	 * client and return the options the client received.
	 *
	 * @param array<string,mixed> $fields Top-level source fields (auth, username, ...).
	 * @param array<string,mixed> $configuration The source configuration.
	 *
	 * @return array<string,mixed> The Guzzle request options.
	 */
	private function callWithSourceFields(array $fields, array $configuration = []): array {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturnCallback(
			static fn (array $config): bool => is_array($config['authentication'] ?? null) === true
				&& array_key_exists('credentialRef', $config['authentication']) === true
		);
		$service = $this->buildBrokeredCallService($brokered);

		$captured = [];
		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->method('request')->willReturnCallback(
			function (string $method, string $url, array $config) use (&$captured) {
				$captured = $config;

				return new Response(200, [], '{"ok":true}');
			}
		);
		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$source = $this->makeBrokeredSource(configuration: $configuration);
		// A real source carries a uuid, which the call log's source relation requires.
		$source->setUuid('7d3f0c1e-5b2a-4c8d-9e6f-0a1b2c3d4e5f');
		$source->setObject(array_merge($source->getObject(), $fields));
		$service->call(source: $source, endpoint: '/v1/items');

		return $captured;
	}//end callWithSourceFields()

	/**
	 * The deprecated login fields are not read: a source whose only login is in
	 * `auth`/`apikey`/`authorizationHeader`/`username`/`password`/`headers`
	 * sends none of it. The repair step moved those values into `configuration`.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
	 */
	public function testTheDeprecatedLoginFieldsAreNotRead(): void {
		$apiKey = $this->callWithSourceFields(
			['auth' => 'apikey', 'apikey' => 'sleutel-123', 'authorizationHeader' => 'Partner-Token', 'headers' => ['X-Old' => 'oud']]
		);
		$this->assertArrayNotHasKey('Partner-Token', ($apiKey['headers'] ?? []));
		$this->assertArrayNotHasKey('Authorization', ($apiKey['headers'] ?? []));
		$this->assertArrayNotHasKey('X-Old', ($apiKey['headers'] ?? []));

		$basic = $this->callWithSourceFields(['auth' => 'basic', 'username' => 'koppeling', 'password' => 'geheim-wachtwoord']);
		$this->assertArrayNotHasKey('auth', $basic);
	}//end testTheDeprecatedLoginFieldsAreNotRead()

	/**
	 * What `configuration` says is sent: headers (dot keys or nested) and a
	 * Basic login, and the call log does not keep the password.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
	 */
	public function testTheConfigurationLoginIsSent(): void {
		$options = $this->callWithSourceFields(
			[],
			['headers.API-KEY' => 'sleutel-123', 'headers' => ['API-Interface-ID' => 'koppeling-7'], 'auth' => ['koppeling', 'geheim-wachtwoord']]
		);

		$this->assertSame('sleutel-123', $options['headers']['API-KEY'] ?? null);
		$this->assertSame('koppeling-7', $options['headers']['API-Interface-ID'] ?? null);
		$this->assertSame(['koppeling', 'geheim-wachtwoord'], $options['auth'] ?? null);
		$log = $this->savedCallLogs()[0]['object'];
		$this->assertStringNotContainsString('geheim-wachtwoord', json_encode($log));
		$this->assertSame([], \OCA\Integriq\Tests\Helpers\RegisterSchemaValidator::errors('call_log', $log), 'the call log record is one the register accepts');
	}//end testTheConfigurationLoginIsSent()

	/**
	 * A call to a source is logged as an outbound call, so the source logs
	 * page, scoped to outbound calls, lists it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-observability-log-filters/specs/app-shell-and-logs-ui/spec.md#requirement-source-and-endpoint-logs-show-only-their-own-direction-req-logf-003
	 */
	public function testACallToASourceIsLoggedAsOutbound(): void {
		$this->callWithSourceFields([]);

		$log = $this->savedCallLogs()[0]['object'];
		$this->assertSame('outbound', $log['direction'] ?? null);
		$this->assertSame([], \OCA\Integriq\Tests\Helpers\RegisterSchemaValidator::errors('call_log', $log), 'the call log record is one the register accepts');
	}//end testACallToASourceIsLoggedAsOutbound()

	/**
	 * A dispatched call leaves a call_log record naming its source, the upstream status code and the duration.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-dispatched-call-is-logged
	 */
	public function testADispatchedCallIsLoggedWithSourceStatusAndDuration(): void {
		$this->callWithSourceFields([]);

		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$log = $logs[0]['object'];
		$this->assertSame('7d3f0c1e-5b2a-4c8d-9e6f-0a1b2c3d4e5f', $log['source']);
		$this->assertSame(200, $log['statusCode']);
		$this->assertArrayHasKey('responseTime', $log['response']);
		$this->assertIsNumeric($log['response']['responseTime']);
		$this->assertGreaterThanOrEqual(0, $log['response']['responseTime']);
	}//end testADispatchedCallIsLoggedWithSourceStatusAndDuration()

	/**
	 * A call refused before it left is still an outbound call.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-observability-log-filters/specs/app-shell-and-logs-ui/spec.md#requirement-source-and-endpoint-logs-show-only-their-own-direction-req-logf-003
	 */
	public function testARefusedCallIsLoggedAsOutbound(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(true);
		$brokered->method('prepare')->willThrowException(
			new BrokeredCallConfigurationException(message: 'credentialRef is configured but the OpenRegister credential broker is unavailable.')
		);

		$service = $this->buildBrokeredCallService($brokered);
		$service->call(source: $this->makeBrokeredSource(), endpoint: '/v1/items');

		$this->assertSame('outbound', $this->savedCallLogs()[0]['object']['direction'] ?? null);
	}//end testARefusedCallIsLoggedAsOutbound()

	/**
	 * TC-10 — a secret submitted as a form parameter and echoed back verbatim
	 * in an upstream error response body is scrubbed before the CallLog is
	 * persisted, on the non-brokered Guzzle path.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-a-secret-echoed-in-the-response-body-is-scrubbed-before-persistence
	 */
	public function testGuzzlePathScrubsSecretEchoedInResponseBody(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$service = $this->buildBrokeredCallService($brokered);

		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->method('request')->willReturn(
			new Response(500, [], 'upstream error echoing super-secret-value back')
		);

		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$configuration = [
			'form_params' => ['client_secret' => 'super-secret-value'],
		];

		$service->call(
			source: $this->makeBrokeredSource(configuration: $configuration),
			endpoint: '/v1/items',
			config: ['logBody' => SloCurriculumClientHttp::class],
		);

		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$log = $logs[0]['object'];
		$this->assertSame('***REDACTED***', $log['request']['form_params']['client_secret']);
		$this->assertStringNotContainsString('super-secret-value', $log['response']['body']);
		$this->assertStringContainsString('***REDACTED***', $log['response']['body']);
	}//end testGuzzlePathScrubsSecretEchoedInResponseBody()

	/**
	 * A session header under its own name and the tokens an upstream issues in
	 * a JSON body (an OAuth token answer) are masked in the stored CallLog,
	 * while the entity the caller gets back keeps the real response.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	public function testGuzzlePathMasksSessionHeaderAndIssuedTokensInStoredCallLog(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$service = $this->buildBrokeredCallService($brokered);

		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->method('request')->willReturn(
			new Response(
				200,
				['X-Session' => 'live-session-42', 'Content-Type' => 'application/json'],
				'{"access_token":"issued-access-1","refresh_token":"issued-refresh-1","nested":{"id_token":"issued-id-1"},"expires_in":3600}'
			)
		);

		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$callLog = $service->call(
			source: $this->makeBrokeredSource(configuration: []),
			endpoint: '/oauth/token',
			config: ['logBody' => SloCurriculumClientHttp::class],
		);

		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$log = $logs[0]['object'];
		$this->assertSame(['***REDACTED***'], $log['response']['headers']['X-Session']);
		$this->assertSame(['application/json'], $log['response']['headers']['Content-Type']);
		$body = json_decode($log['response']['body'], true);
		$this->assertSame('***REDACTED***', $body['access_token']);
		$this->assertSame('***REDACTED***', $body['refresh_token']);
		$this->assertSame('***REDACTED***', $body['nested']['id_token']);
		$this->assertSame(3600, $body['expires_in']);
		$this->assertStringNotContainsString('issued-', json_encode($log));
		$this->assertStringNotContainsString('live-session-42', json_encode($log));

		// The caller still reads the real answer.
		$this->assertStringContainsString('issued-access-1', $callLog->getObject()['response']['body']);
	}//end testGuzzlePathMasksSessionHeaderAndIssuedTokensInStoredCallLog()

	/**
	 * REQ-006 scenario "a secret-bearing query-string parameter is redacted
	 * from the persisted URL": `api_key` in the request URL is masked in
	 * `call_log.request.url` while the non-secret `page` parameter is
	 * retained unmodified.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-a-secret-bearing-query-string-parameter-is-redacted-from-the-persisted-url
	 */
	public function testGuzzlePathRedactsSecretQueryParameterFromPersistedUrl(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$service = $this->buildBrokeredCallService($brokered);

		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->method('request')->willReturn(new Response(200, [], '[]'));

		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$source = new ObjectEntity();
		$source->setUuid('source-uuid-url');
		$source->setObject(
			[
				'name' => 'url-secret-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'configuration' => [],
			]
		);

		$service->call(source: $source, endpoint: '/things?api_key=live_abc123&page=2');

		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$log = $logs[0]['object'];
		$this->assertStringNotContainsString('live_abc123', $log['request']['url']);
		// http_build_query() percent-encodes the asterisks of the placeholder.
		$this->assertStringContainsString('api_key=***REDACTED***', urldecode($log['request']['url']));
		$this->assertStringContainsString('page=2', $log['request']['url']);
		$this->assertStringNotContainsString('live_abc123', json_encode($log));
	}//end testGuzzlePathRedactsSecretQueryParameterFromPersistedUrl()

	/**
	 * Build a CallService whose ObjectService is the render-boundary double.
	 *
	 * The double reproduces OpenRegister's writeOnly render boundary: a
	 * `_render: true` read strips the source's credential fields; `_render: false`
	 * returns them intact. A mock Guzzle client captures the outbound `$config`
	 * in-process so a test can assert what the engine would send upstream.
	 *
	 * @param RenderBoundarySimulatingObjectService $double The render-boundary object service.
	 * @param array|null &$capturedConfig By-ref sink for the outbound Guzzle config.
	 * @param Response|null $response Response the mock client returns (default 200).
	 *
	 * @return CallService
	 */
	private function buildRenderBoundaryService(
		RenderBoundarySimulatingObjectService $double,
		?array &$capturedConfig,
		?Response $response = null,
	): CallService {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		$service = new CallService(
			$double,
			new ArrayLoader([]),
			$this->createMock(AuthenticationService::class),
			$appConfig,
			$this->createMock(LoggerInterface::class),
			$brokered,
			new SensitiveFieldRegistry(),
			new BodyCapturePolicy(appConfig: $appConfig),
		);

		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->method('request')->willReturnCallback(
			function (string $method, string $url, array $config) use (&$capturedConfig, $response) {
				$capturedConfig = $config;
				return ($response ?? new Response(200, [], '{"ok":true}'));
			}
		);

		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		return $service;
	}//end buildRenderBoundaryService()

	/**
	 * ocon#215 — call() re-resolves the source RAW with `_render: false`.
	 *
	 * The engine is handed a RENDERED source (its writeOnly credential already
	 * stripped, exactly as any of the ~18 callers would after a normal read).
	 * call() MUST re-read the source itself, and the load-bearing argument of
	 * that read is `_render: false` — NOT `_rbac: false`, which the earlier
	 * ocon#212 fix mistakenly relied on before ocon#226 corrected it. This
	 * asserts the CONTRACT (the arguments of the read), not the double's return.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-15-source-broker-credentials/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 */
	public function testCallReResolvesSourceWithRenderFalse(): void {
		$double = new RenderBoundarySimulatingObjectService();
		$double->stored['src-uuid-215'] = [
			'name' => 'secret-source',
			'isEnabled' => true,
			'location' => 'https://api.example.invalid',
			'apikey' => 'live-secret-key',
		];

		$capturedConfig = null;
		$service = $this->buildRenderBoundaryService($double, $capturedConfig);

		// Pass a RENDERED source — apikey already stripped by the render boundary.
		$rendered = new ObjectEntity();
		$rendered->setUuid('src-uuid-215');
		$rendered->setObject(
			[
				'name' => 'secret-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
			]
		);

		$service->call(source: $rendered, endpoint: '/v1/items');

		// Exactly one raw re-resolve of the source, and it used `_render: false`.
		$sourceReads = array_values(
			array_filter(
				$double->reads,
				function (array $read): bool {
					return $read['uuid'] === 'src-uuid-215';
				}
			)
		);
		$this->assertNotEmpty($sourceReads, 'call() must re-resolve the source from storage.');
		$this->assertFalse(
			$sourceReads[0]['_render'],
			'The re-resolve MUST use _render:false — the load-bearing arg (ocon#215/#226).'
		);
	}//end testCallReResolvesSourceWithRenderFalse()

	/**
	 * ocon#215 — a rendered (secret-stripped) source still dispatches WITH its
	 * credential after the engine-side re-resolve. THIS IS THE MUTATION GUARD.
	 *
	 * The raw stored source carries a top-level writeOnly `apikey` and an
	 * auth header template `Bearer {{ source.apikey }}`. The caller passes the
	 * RENDERED source (no apikey). If call() dispatched with the source as
	 * given, the header would render to a credential-free `Bearer ` and the
	 * outbound call would go out UNAUTHENTICATED (the #215 defect). Because
	 * call() re-resolves raw, the outbound request carries the real secret.
	 *
	 * Revert the `resolveSourceForDispatch()` re-resolve (use the passed source
	 * as-is) and this assertion fails — the mutation guard the class lacked.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-15-source-broker-credentials/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 */
	public function testRenderedSourceStillDispatchesWithCredential(): void {
		$double = new RenderBoundarySimulatingObjectService();
		$double->stored['src-uuid-cred'] = [
			'name' => 'auth-source',
			'isEnabled' => true,
			'location' => 'https://api.example.invalid',
			'apikey' => 'live-secret-key',
			'configuration' => [
				'headers' => ['Authorization' => 'Bearer {{ source.apikey }}'],
			],
		];

		$capturedConfig = null;
		$service = $this->buildRenderBoundaryService($double, $capturedConfig);

		// The render boundary already stripped apikey from what the caller holds.
		$rendered = new ObjectEntity();
		$rendered->setUuid('src-uuid-cred');
		$rendered->setObject(
			[
				'name' => 'auth-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'configuration' => [
					'headers' => ['Authorization' => 'Bearer {{ source.apikey }}'],
				],
			]
		);

		$service->call(source: $rendered, endpoint: '/v1/items');

		$this->assertNotNull($capturedConfig, 'The outbound Guzzle request must have been dispatched.');
		$this->assertSame(
			'Bearer live-secret-key',
			$capturedConfig['headers']['Authorization'],
			'Re-resolved credential MUST reach the outbound request — else the call goes out unauthenticated (#215).'
		);
	}//end testRenderedSourceStillDispatchesWithCredential()

	/**
	 * A credential containing `&` must reach the outbound request byte-for-byte.
	 *
	 * The Twig environment rendering `configuration` values was constructed with
	 * no options, which inherits Twig's default HTML autoescape — `&` silently
	 * became `&amp;` on every call whose resolved secret contained one. Found
	 * live against openwoo.zaaksysteem.net: a real xxllnc API key with one `&`
	 * was corrupted on every request, producing a 401 that looked exactly like a
	 * server-side auth-mechanism mismatch (a Digest challenge) rather than a
	 * client-side rendering bug — the credential broker itself was correct at
	 * every layer (write, encrypt, decrypt, resolveInjectable()); only the
	 * template render corrupted it.
	 *
	 * `<`/`>`/`"`/`'` are the same class of defect (any HTML-special character
	 * Twig's default autoescape rewrites) but `&` is the one a real generated API
	 * key actually contained, so it is the one asserted here.
	 *
	 * @return void
	 */
	public function testCredentialWithAmpersandReachesRequestUnescaped(): void {
		$double = new RenderBoundarySimulatingObjectService();
		$double->stored['src-uuid-amp'] = [
			'name' => 'amp-source',
			'isEnabled' => true,
			'location' => 'https://api.example.invalid',
			'apikey' => 'AB&CD"EF<GH>IJ',
			'configuration' => [
				'headers' => ['X-Api-Key' => '{{ source.apikey }}'],
			],
		];

		$capturedConfig = null;
		$service = $this->buildRenderBoundaryService($double, $capturedConfig);

		$rendered = new ObjectEntity();
		$rendered->setUuid('src-uuid-amp');
		$rendered->setObject(
			[
				'name' => 'amp-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'configuration' => [
					'headers' => ['X-Api-Key' => '{{ source.apikey }}'],
				],
			]
		);

		$service->call(source: $rendered, endpoint: '/v1/items');

		$this->assertNotNull($capturedConfig, 'The outbound Guzzle request must have been dispatched.');
		$this->assertSame(
			'AB&CD"EF<GH>IJ',
			$capturedConfig['headers']['X-Api-Key'],
			'A credential containing HTML-special characters must reach the outbound request unescaped — HTML entities in an HTTP header are a different (wrong) credential, not a formatting choice.'
		);
	}//end testCredentialWithAmpersandReachesRequestUnescaped()

	/**
	 * ocon#215 — an unpersisted / in-memory source (no uuid) falls back to the
	 * passed entity and NEVER throws or dispatches an empty source.
	 *
	 * A source built in-process (a test, a PingAction probe, a freshly
	 * constructed entity) has no uuid to re-read. call() must dispatch using
	 * the passed entity's own data, and must not attempt a raw find.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-15-source-broker-credentials/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 */
	public function testUnpersistedSourceFallsBackWithoutReResolve(): void {
		$double = new RenderBoundarySimulatingObjectService();

		$capturedConfig = null;
		$service = $this->buildRenderBoundaryService($double, $capturedConfig);

		// No uuid — an in-memory source with its credential header present.
		$inMemory = new ObjectEntity();
		$inMemory->setObject(
			[
				'name' => 'in-memory-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'configuration' => [
					'headers' => ['Authorization' => 'Bearer in-memory-token'],
				],
			]
		);

		// Must not throw.
		$service->call(source: $inMemory, endpoint: '/v1/items');

		$this->assertSame([], $double->reads, 'A source with no uuid must NOT trigger a raw find.');
		$this->assertNotNull($capturedConfig, 'The in-memory source must still be dispatched.');
		$this->assertSame('Bearer in-memory-token', $capturedConfig['headers']['Authorization']);
	}//end testUnpersistedSourceFallsBackWithoutReResolve()

	/**
	 * ocon#215 — `overruleAuth` is respected: a caller deliberately supplying
	 * auth on the passed entity is NOT clobbered by a raw re-read.
	 *
	 * The stored raw source carries a DIFFERENT credential from the one the
	 * caller injected on the passed entity. With `overruleAuth: true` the
	 * engine must dispatch with the CALLER's value and never re-resolve.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-15-source-broker-credentials/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 */
	public function testOverruleAuthSkipsReResolveAndKeepsCallerAuth(): void {
		$double = new RenderBoundarySimulatingObjectService();
		$double->stored['src-uuid-overrule'] = [
			'name' => 'stored-source',
			'isEnabled' => true,
			'location' => 'https://api.example.invalid',
			'configuration' => [
				'headers' => ['Authorization' => 'Bearer STORED-should-not-be-used'],
			],
		];

		$capturedConfig = null;
		$service = $this->buildRenderBoundaryService($double, $capturedConfig);

		// Caller injected its own auth on the entity it hands to call().
		$injected = new ObjectEntity();
		$injected->setUuid('src-uuid-overrule');
		$injected->setObject(
			[
				'name' => 'stored-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'configuration' => [
					'headers' => ['Authorization' => 'Bearer CALLER-injected'],
				],
			]
		);

		$service->call(source: $injected, endpoint: '/v1/items', overruleAuth: true);

		$this->assertSame([], $double->reads, 'overruleAuth:true must skip the raw re-resolve.');
		$this->assertSame(
			'Bearer CALLER-injected',
			$capturedConfig['headers']['Authorization'],
			'overruleAuth must keep the caller-supplied auth — never clobber it with the stored value.'
		);
	}//end testOverruleAuthSkipsReResolveAndKeepsCallerAuth()

	/**
	 * A paginated brokered sync issues ONE brokered request per page and the
	 * engine's rate-limit tracking keeps working off the returned headers.
	 *
	 * REQ-SBC-002: `SynchronizationService::fetchSinglePageData()` performs
	 * one `CallService::call()` per page (with `config['pagination']`); this
	 * exercises exactly that engine seam for three pages.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-each-synchronization-page-is-one-brokered-request
	 */
	public function testBrokeredPaginationOneRequestPerPageWithRateLimitTracking(): void {
		$dispatched = [];
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(true);
		$brokered->method('prepare')->willReturn(
			[
				'credentialId' => '00000000-0000-0000-0000-000000000000',
				'actingUserId' => null,
			]
		);
		$brokered->expects($this->exactly(3))
			->method('dispatch')
			->willReturnCallback(
				function (string $credentialId, ?string $actingUserId, string $method, string $url, array $config) use (&$dispatched) {
					$dispatched[] = $config;
					$page = count($dispatched);

					return new Response(
						200,
						[
							'X-RateLimit-Limit' => ['100'],
							'X-RateLimit-Remaining' => [(string)(100 - $page)],
							'X-RateLimit-Reset' => [(string)(time() + 3600)],
						],
						'[]'
					);
				}
			);

		$service = $this->buildBrokeredCallService($brokered);
		$source = $this->makeBrokeredSource();

		foreach ([1, 2, 3] as $page) {
			$service->call(
				source: $source,
				endpoint: '/v1/items',
				config: [
					'pagination' => [
						'paginationQuery' => 'page',
						'page' => $page,
					],
				],
			);
		}

		// One brokered request per page, with the page mapped into the query.
		$this->assertCount(3, $dispatched);
		$this->assertSame(1, $dispatched[0]['query']['page']);
		$this->assertSame(2, $dispatched[1]['query']['page']);
		$this->assertSame(3, $dispatched[2]['query']['page']);

		// Rate-limit headers fed the source tracking (one source save per call).
		$sourceSaves = array_values(
			array_filter(
				$this->saved,
				function ($row) {
					return ($row['schema'] === 'source');
				}
			)
		);
		$this->assertCount(3, $sourceSaves);
		$this->assertSame(97, $sourceSaves[2]['object']['rateLimitRemaining']);
		$this->assertSame(100, $sourceSaves[2]['object']['rateLimitLimit']);

		// The persisted CallLogs expose the merged X-RateLimit-* headers.
		$logs = $this->savedCallLogs();
		$this->assertCount(3, $logs);
		$this->assertArrayHasKey('X-RateLimit-Remaining', $logs[2]['object']['response']['headers']);
	}//end testBrokeredPaginationOneRequestPerPageWithRateLimitTracking()

	/**
	 * Test that the constructor instantiates CallService without errors.
	 *
	 * @return void
	 */
	public function testConstructorWiresDependencies(): void {
		$this->assertInstanceOf(CallService::class, $this->service);
	}//end testConstructorWiresDependencies()

	/**
	 * Test that applyConfigDot expands dot-notation keys into nested arrays.
	 *
	 * @return void
	 */
	public function testApplyConfigDotExpandsDotKeys(): void {
		// Arrange
		$config = [
			'foo.bar' => 'baz',
			'plain' => 'value',
		];

		// Act
		$result = $this->service->applyConfigDot($config);

		// Assert
		$this->assertArrayHasKey('foo', $result);
		$this->assertSame('baz', $result['foo']['bar']);
		$this->assertSame('value', $result['plain']);
		$this->assertArrayNotHasKey('foo.bar', $result);
	}//end testApplyConfigDotExpandsDotKeys()

	/**
	 * Test that applyConfigDot returns flat config unchanged when no dot keys present.
	 *
	 * @return void
	 */
	public function testApplyConfigDotLeavesNonDotKeysUntouched(): void {
		// Arrange
		$config = ['key' => 'value', 'another' => 123];

		// Act
		$result = $this->service->applyConfigDot($config);

		// Assert
		$this->assertSame($config, $result);
	}//end testApplyConfigDotLeavesNonDotKeysUntouched()

	/**
	 * Test that removeFiles does not throw when config has no certificate keys.
	 *
	 * @return void
	 */
	public function testRemoveFilesHandlesEmptyConfig(): void {
		// Arrange / Act / Assert — should not throw
		$this->service->removeFiles([]);
		$this->assertTrue(true);
	}//end testRemoveFilesHandlesEmptyConfig()

	/**
	 * Test that getCertificate passes through config with no cert keys unchanged.
	 *
	 * @return void
	 */
	public function testGetCertificatePassesThroughWhenNoCertKey(): void {
		// Arrange
		$config = ['url' => 'https://example.com'];

		// Act
		$this->service->getCertificate($config);

		// Assert
		$this->assertSame(['url' => 'https://example.com'], $config);
	}//end testGetCertificatePassesThroughWhenNoCertKey()

	/**
	 * oc#94 regression — a Source's own `configuration.listMethod` MUST
	 * promote a default-GET list/fetch call to POST, and the static
	 * `configuration.body` template MUST be sent as the request body.
	 *
	 * Diagnostic run against HEAD before the fix (decideMethod() ran BEFORE
	 * mergeSourceConfiguration()) proved the dispatched method stayed 'GET'
	 * even with `configuration.listMethod = 'POST'` set — the Source-level
	 * override was invisible to decideMethod(). This is the exact shape TED's
	 * v3 search endpoint needs (`sync_ted_eu`/`ted_eu.json`): POST-only,
	 * static JSON body, no explicit `method:` argument from the caller (mirrors
	 * `SynchronizationService::callSourceObject()`, which never passes one).
	 *
	 * The source is unreachable-by-design (`.invalid` TLD, RFC 2606 — never
	 * resolves, no live external call) so dispatch synthesises a 503
	 * `ConnectException` response; only the PERSISTED request envelope
	 * (method + body) is asserted, not a real upstream reply.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-a-source-level-method-override-promotes-a-default-get-call-to-post
	 */
	public function testSourceLevelListMethodPromotesDefaultGetCallToPostWithBody(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$service = $this->buildBrokeredCallService($brokered);

		$bodyTemplate = '{"query":"classification-cpv = 48000000*","page":1,"limit":50}';
		$source = new ObjectEntity();
		$source->setUuid('source-uuid-ted');
		$source->setObject(
			[
				'name' => 'ted',
				'isEnabled' => true,
				// An open investigation window, so the request body is stored (REQ-OCD-008).
				// An hour ahead: a window beyond the instance maximum (72 h) counts as closed.
				'bodyCaptureUntil' => (new \DateTimeImmutable('+1 hour'))->format(\DATE_ATOM),
				'location' => 'https://api.example.invalid',
				'configuration' => [
					'listMethod' => 'POST',
					'body' => $bodyTemplate,
					'headers' => ['Content-Type' => 'application/json'],
				],
			]
		);

		// No explicit method/config override — mirrors how
		// SynchronizationService::callSourceObject() actually invokes call().
		$service->call(source: $source, endpoint: '/v3/notices');

		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$this->assertSame('POST', $logs[0]['object']['request']['method']);
		$this->assertSame($bodyTemplate, $logs[0]['object']['request']['body']);
		// The method-override key MUST NOT leak into the persisted request envelope.
		$this->assertArrayNotHasKey('listMethod', $logs[0]['object']['request']);
	}//end testSourceLevelListMethodPromotesDefaultGetCallToPostWithBody()

	/**
	 * oc#94 regression — a source WITHOUT a `listMethod` override keeps
	 * dispatching GET, byte-for-byte as before the ordering fix (backward
	 * compatibility for every existing non-POST source).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-a-source-without-a-method-override-keeps-dispatching-its-default-method
	 */
	public function testSourceWithoutListMethodOverrideStillDispatchesGet(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$service = $this->buildBrokeredCallService($brokered);

		$source = new ObjectEntity();
		$source->setUuid('source-uuid-plain');
		$source->setObject(
			[
				'name' => 'plain-rest-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'configuration' => [],
			]
		);

		$service->call(source: $source, endpoint: '/v1/items');

		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$this->assertSame('GET', $logs[0]['object']['request']['method']);
	}//end testSourceWithoutListMethodOverrideStillDispatchesGet()

	/**
	 * oc#94 — body-based pagination substitutes the page value into the
	 * source's static JSON body template at the configured dot-path, leaving
	 * every other field in the template untouched, across three consecutive
	 * pages (mirrors how `SynchronizationService::getNextPage()` re-issues one
	 * brokered/Guzzle call per page with an incrementing `pagination.page`).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-body-based-pagination-substitutes-the-page-value-across-successive-pages
	 */
	public function testBodyBasedPaginationSubstitutesPageAcrossThreePages(): void {
		$dispatched = [];
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(true);
		$brokered->method('prepare')->willReturn(
			[
				'credentialId' => '00000000-0000-0000-0000-000000000000',
				'actingUserId' => null,
			]
		);
		$brokered->expects($this->exactly(3))
			->method('dispatch')
			->willReturnCallback(
				function (string $credentialId, ?string $actingUserId, string $method, string $url, array $config) use (&$dispatched) {
					$dispatched[] = $config;

					return new Response(200, ['Content-Type' => ['application/json']], '{"notices":[]}');
				}
			);

		$service = $this->buildBrokeredCallService($brokered);

		$bodyTemplate = '{"query":"classification-cpv = 48000000*","page":1,"limit":50}';
		$configuration = [
			'listMethod' => 'POST',
			'body' => $bodyTemplate,
			'authentication' => [
				'credentialRef' => ['credentialId' => '00000000-0000-0000-0000-000000000000'],
			],
		];
		$source = $this->makeBrokeredSource(configuration: $configuration);

		foreach ([1, 2, 3] as $page) {
			$service->call(
				source: $source,
				endpoint: '/v3/notices',
				config: [
					'pagination' => [
						'paginationQuery' => 'page',
						'paginationIn' => 'body',
						'page' => $page,
					],
				],
			);
		}

		$this->assertCount(3, $dispatched);
		foreach ([1, 2, 3] as $index => $expectedPage) {
			$decodedBody = json_decode($dispatched[$index]['body'], true);
			$this->assertSame($expectedPage, $decodedBody['page'], "page {$expectedPage} substitution");
			// Every other field in the static template is untouched.
			$this->assertSame('classification-cpv = 48000000*', $decodedBody['query']);
			$this->assertSame(50, $decodedBody['limit']);
		}
	}//end testBodyBasedPaginationSubstitutesPageAcrossThreePages()

	/**
	 * oc#94 edge case — `paginationIn: "body"` with no static
	 * `configuration.body` template still produces a sane body (`{"page":
	 * N}`) instead of silently dropping the pagination directive.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-body-based-pagination-without-a-static-body-template-still-sets-the-page-key
	 */
	public function testBodyBasedPaginationWithoutStaticBodyTemplateStillSetsPageKey(): void {
		$dispatched = [];
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(true);
		$brokered->method('prepare')->willReturn(
			[
				'credentialId' => '00000000-0000-0000-0000-000000000000',
				'actingUserId' => null,
			]
		);
		$brokered->method('dispatch')->willReturnCallback(
			function (string $credentialId, ?string $actingUserId, string $method, string $url, array $config) use (&$dispatched) {
				$dispatched[] = $config;

				return new Response(200, [], '{"notices":[]}');
			}
		);

		$service = $this->buildBrokeredCallService($brokered);
		$source = $this->makeBrokeredSource();

		$service->call(
			source: $source,
			endpoint: '/v3/notices',
			config: [
				'pagination' => [
					'paginationQuery' => 'page',
					'paginationIn' => 'body',
					'page' => 2,
				],
			],
		);

		$this->assertSame(['page' => 2], json_decode($dispatched[0]['body'], true));
	}//end testBodyBasedPaginationWithoutStaticBodyTemplateStillSetsPageKey()

	/**
	 * oc#94 regression — query-string pagination (the pre-existing default,
	 * `paginationIn` omitted) is unaffected by the body-pagination branch.
	 * Complements `testBrokeredPaginationOneRequestPerPageWithRateLimitTracking`
	 * (which already covers this path) with an explicit assertion that no
	 * `body` key is introduced.
	 *
	 * @return void
	 */
	public function testQueryPaginationUnaffectedWhenPaginationInOmitted(): void {
		$dispatched = [];
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(true);
		$brokered->method('prepare')->willReturn(
			[
				'credentialId' => '00000000-0000-0000-0000-000000000000',
				'actingUserId' => null,
			]
		);
		$brokered->method('dispatch')->willReturnCallback(
			function (string $credentialId, ?string $actingUserId, string $method, string $url, array $config) use (&$dispatched) {
				$dispatched[] = $config;

				return new Response(200, [], '[]');
			}
		);

		$service = $this->buildBrokeredCallService($brokered);
		$source = $this->makeBrokeredSource();

		$service->call(
			source: $source,
			endpoint: '/v1/items',
			config: [
				'pagination' => [
					'paginationQuery' => 'page',
					'page' => 4,
				],
			],
		);

		$this->assertSame(4, $dispatched[0]['query']['page']);
		$this->assertArrayNotHasKey('body', $dispatched[0]);
	}//end testQueryPaginationUnaffectedWhenPaginationInOmitted()

	/**
	 * REQ-STUF-011 scenario "Client certificate used for mTLS request": a
	 * string PEM certificate configured on a StUF (or any mTLS) Source is
	 * written to a temp file by `getCertificate()`, the config is rewritten
	 * to point at that file (so Guzzle's `cert` option receives a path, not
	 * PEM content), and the file is real / readable on disk.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md#requirement-pkioverheid-mtls-authentication-req-stuf-011
	 */
	public function testGetCertificateWritesCertToTempFile(): void {
		// Arrange
		$pem = "-----BEGIN CERTIFICATE-----\nMIIBAjCB...fixture...\n-----END CERTIFICATE-----";
		$config = ['cert' => $pem];

		// Act
		$this->service->getCertificate($config);

		// Assert: config now holds a filesystem path, not the raw PEM.
		$this->assertIsString($config['cert']);
		$this->assertNotSame($pem, $config['cert']);
		$this->assertFileExists($config['cert']);
		$this->assertSame($pem, file_get_contents($config['cert']));

		// Cleanup via the service's own removal path (also exercises it).
		$this->service->removeFiles($config);
		$this->assertFileDoesNotExist($config['cert']);
	}//end testGetCertificateWritesCertToTempFile()

	/**
	 * REQ-STUF-011 scenario "Client certificate used for mTLS request",
	 * SSL-key variant: `ssl_key` is written to disk exactly like `cert`.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md#requirement-pkioverheid-mtls-authentication-req-stuf-011
	 */
	public function testGetCertificateWritesSslKeyToTempFile(): void {
		// Arrange
		$key = "-----BEGIN PRIVATE KEY-----\nMIIEvQ...fixture...\n-----END PRIVATE KEY-----";
		$config = ['ssl_key' => $key];

		// Act
		$this->service->getCertificate($config);

		// Assert
		$this->assertFileExists($config['ssl_key']);
		$this->assertSame($key, file_get_contents($config['ssl_key']));

		$this->service->removeFiles($config);
		$this->assertFileDoesNotExist($config['ssl_key']);
	}//end testGetCertificateWritesSslKeyToTempFile()

	/**
	 * REQ-STUF-011 scenario "Escaped newlines in PEM converted correctly":
	 * a PEM stored with literal `\n` escape sequences (as it would arrive
	 * from a JSON-encoded Source configuration) is converted to real
	 * newline bytes on write, asserted byte-for-byte.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md#requirement-pkioverheid-mtls-authentication-req-stuf-011
	 * @spec openspec/specs/stuf-adapter/spec.md#scenario-escaped-newlines-in-pem-converted-correctly
	 */
	public function testGetCertificateConvertsEscapedNewlines(): void {
		// Arrange: literal backslash-n sequences, as stored in a JSON field.
		$escaped = '-----BEGIN CERTIFICATE-----\nMIIBAjCB...fixture...\n-----END CERTIFICATE-----';
		$expected = "-----BEGIN CERTIFICATE-----\nMIIBAjCB...fixture...\n-----END CERTIFICATE-----";
		$config = ['cert' => $escaped];

		// Act
		$this->service->getCertificate($config);

		// Assert byte-for-byte: no stray literal backslash-n left in the file.
		$written = file_get_contents($config['cert']);
		$this->assertSame($expected, $written);
		$this->assertStringNotContainsString('\\n', $written);

		$this->service->removeFiles($config);
	}//end testGetCertificateConvertsEscapedNewlines()

	/**
	 * REQ-STUF-011: `cert` supplied as a `[pem, password]` array (Guzzle's
	 * client-cert-with-passphrase shape) writes only the PEM element
	 * (index 0) to disk and preserves the password element untouched.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md#requirement-pkioverheid-mtls-authentication-req-stuf-011
	 */
	public function testGetCertificateWritesArrayFormCertPreservingPassword(): void {
		// Arrange
		$pem = "-----BEGIN CERTIFICATE-----\nfixture\n-----END CERTIFICATE-----";
		$config = ['cert' => [$pem, 'super-secret-passphrase']];

		// Act
		$this->service->getCertificate($config);

		// Assert
		$this->assertFileExists($config['cert'][0]);
		$this->assertSame($pem, file_get_contents($config['cert'][0]));
		$this->assertSame('super-secret-passphrase', $config['cert'][1]);

		$this->service->removeFiles($config);
		$this->assertFileDoesNotExist($config['cert'][0]);
	}//end testGetCertificateWritesArrayFormCertPreservingPassword()

	/**
	 * REQ-STUF-011: `removeFiles()` cleans up cert + ssl_key + verify
	 * together in a single call, mirroring the real teardown path in
	 * `CallService::call()` after both the success and exception branches.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md#requirement-pkioverheid-mtls-authentication-req-stuf-011
	 */
	public function testRemoveFilesCleansUpCertSslKeyAndVerifyTogether(): void {
		// Arrange
		$config = [
			'cert' => "-----BEGIN CERTIFICATE-----\nfixture\n-----END CERTIFICATE-----",
			'ssl_key' => "-----BEGIN PRIVATE KEY-----\nfixture\n-----END PRIVATE KEY-----",
			'verify' => "-----BEGIN CERTIFICATE-----\nca-fixture\n-----END CERTIFICATE-----",
		];
		$this->service->getCertificate($config);
		$certPath = $config['cert'];
		$keyPath = $config['ssl_key'];
		$verifyPath = $config['verify'];

		$this->assertFileExists($certPath);
		$this->assertFileExists($keyPath);
		$this->assertFileExists($verifyPath);

		// Act
		$this->service->removeFiles($config);

		// Assert: every temp file is gone (exception-path cleanup is
		// identical — `removeFiles()` is called the same way from both the
		// success and `finally`/catch branches in `call()`).
		$this->assertFileDoesNotExist($certPath);
		$this->assertFileDoesNotExist($keyPath);
		$this->assertFileDoesNotExist($verifyPath);
	}//end testRemoveFilesCleansUpCertSslKeyAndVerifyTogether()

	/**
	 * TC-12 / secret-hygiene Task 8 — cert/ssl_key/verify temp files are
	 * created with 0600 permissions (regression pin for commit `b0a5ef8a` /
	 * #1012).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-certificate-materialisation-and-cleanup-req-002
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-an-inline-cert-blob-is-materialised-to-an-unpredictable-0600-permissioned-file
	 */
	public function testGetCertificateWritesFilesWithMode0600(): void {
		// Arrange
		$config = [
			'cert' => "-----BEGIN CERTIFICATE-----\nfixture\n-----END CERTIFICATE-----",
			'ssl_key' => "-----BEGIN PRIVATE KEY-----\nfixture\n-----END PRIVATE KEY-----",
			'verify' => "-----BEGIN CERTIFICATE-----\nca-fixture\n-----END CERTIFICATE-----",
		];

		// Act
		$this->service->getCertificate($config);

		// Assert: owner read/write only — no group or world access.
		$this->assertSame(0600, (fileperms($config['cert']) & 0777));
		$this->assertSame(0600, (fileperms($config['ssl_key']) & 0777));
		$this->assertSame(0600, (fileperms($config['verify']) & 0777));

		$this->service->removeFiles($config);
	}//end testGetCertificateWritesFilesWithMode0600()

	/**
	 * TC-13 / secret-hygiene Task 8 — `removeFiles()` cleans up the remaining
	 * files without emitting a PHP warning or throwing when one of the three
	 * paths was already deleted by an earlier cleanup pass (regression pin
	 * for commit `b0a5ef8a` / #1012's existence-check fix).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-certificate-materialisation-and-cleanup-req-002
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-removefiles-deletes-every-materialised-path-without-warnings-on-partial-cleanup
	 */
	public function testRemoveFilesNoWarningOnPartialCleanup(): void {
		// Arrange
		$config = [
			'cert' => "-----BEGIN CERTIFICATE-----\nfixture\n-----END CERTIFICATE-----",
			'ssl_key' => "-----BEGIN PRIVATE KEY-----\nfixture\n-----END PRIVATE KEY-----",
			'verify' => "-----BEGIN CERTIFICATE-----\nca-fixture\n-----END CERTIFICATE-----",
		];
		$this->service->getCertificate($config);

		// Simulate a prior cleanup pass already having removed the cert file.
		unlink($config['cert']);
		$this->assertFileDoesNotExist($config['cert']);
		$this->assertFileExists($config['ssl_key']);
		$this->assertFileExists($config['verify']);

		// Act: capture any PHP warning/notice raised during removeFiles().
		$capturedErrors = [];
		set_error_handler(
			function (int $errno, string $errstr) use (&$capturedErrors) {
				$capturedErrors[] = $errstr;

				return true;
			}
		);

		try {
			$this->service->removeFiles($config);
		} finally {
			restore_error_handler();
		}

		// Assert: no warning captured, and the two remaining files are gone.
		$this->assertSame([], $capturedErrors);
		$this->assertFileDoesNotExist($config['ssl_key']);
		$this->assertFileDoesNotExist($config['verify']);
	}//end testRemoveFilesNoWarningOnPartialCleanup()

	/**
	 * Build a plain (non-brokered) source ObjectEntity, optionally seeded
	 * with retryPolicy / circuit-breaker fields.
	 *
	 * @param array $extra Extra fields merged onto the base source object.
	 *
	 * @return ObjectEntity
	 */
	private function makePlainSource(array $extra = []): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('source-uuid-retry');
		$source->setObject(
			array_merge(
				[
					'name' => 'retry-source',
					'isEnabled' => true,
					'location' => 'https://api.example.invalid',
					'configuration' => [],
				],
				$extra
			)
		);

		return $source;
	}//end makePlainSource()

	/**
	 * Swap in a mock Guzzle client returning the given responses in
	 * sequence (one per consecutive `request()` call) and return the array
	 * of captured configs used for each dispatched request.
	 *
	 * @param CallService $service The service under test.
	 * @param \GuzzleHttp\Psr7\Response[]|\Throwable[] $responses Responses/exceptions to return in order.
	 *
	 * @return \stdClass Object handle whose `->calls` property is updated (by reference
	 *                   semantics, since PHP objects are handles) as requests land — an
	 *                   array copy taken at setup time would freeze at 0 before any call runs.
	 */
	private function mockGuzzleSequence(CallService $service, array $responses): \stdClass {
		$callCounter = new \stdClass();
		$callCounter->calls = 0;

		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->expects($this->exactly(count($responses)))
			->method('request')
			->willReturnCallback(
				function (string $method, string $url, array $config) use ($callCounter, $responses) {
					$index = $callCounter->calls;
					$callCounter->calls++;
					$outcome = $responses[$index];
					if ($outcome instanceof \Throwable) {
						throw $outcome;
					}

					return $outcome;
				}
			);

		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		return $callCounter;
	}//end mockGuzzleSequence()

	/**
	 * TC-1 / REQ-007 — a Source with no `retryPolicy` dispatches exactly one
	 * request even against a persistently-failing (503) upstream, and the
	 * persisted CallLog reflects that single attempt.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-configurable-retry-policy-for-outbound-dispatch-req-007
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-default-policy-preserves-single-attempt-behavior
	 */
	public function testDefaultRetryPolicyDispatchesExactlyOnceAgainstFailingUpstream(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$service = $this->buildBrokeredCallService($brokered);

		$counter = $this->mockGuzzleSequence($service, [new Response(503, [], 'unavailable')]);

		$source = $this->makePlainSource();
		$service->call(source: $source, endpoint: '/v1/items');

		$this->assertSame(1, $counter->calls);
		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$this->assertSame(503, $logs[0]['object']['statusCode']);
	}//end testDefaultRetryPolicyDispatchesExactlyOnceAgainstFailingUpstream()

	/**
	 * TC-2 / REQ-007 — a Source with `retryPolicy.maxAttempts = 3` and a
	 * retryable status code retries up to maxAttempts; only the FINAL
	 * attempt's CallLog is persisted.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-configurable-retry-policy-for-outbound-dispatch-req-007
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-exponential-backoff-retries-a-503-up-to-maxattempts
	 */
	public function testRetryPolicyRetriesUpToMaxAttemptsAndPersistsOnlyFinalCallLog(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$service = $this->buildBrokeredCallService($brokered);

		$counter = $this->mockGuzzleSequence(
			$service,
			[
				new Response(503, [], 'unavailable'),
				new Response(503, [], 'unavailable'),
				new Response(200, [], '{"ok":true}'),
			]
		);

		$source = $this->makePlainSource(
			[
				'retryPolicy' => [
					'maxAttempts' => 3,
					'backoffStrategy' => 'fixed',
					'baseDelayMs' => 1,
					'retryableStatusCodes' => [503],
				],
			]
		);

		$callLog = $service->call(source: $source, endpoint: '/v1/items');

		$this->assertSame(3, $counter->calls);
		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$this->assertSame(200, $logs[0]['object']['statusCode']);
		$this->assertSame(200, $callLog->getObject()['statusCode']);
	}//end testRetryPolicyRetriesUpToMaxAttemptsAndPersistsOnlyFinalCallLog()

	/**
	 * TC-3 / REQ-007 — a non-retryable status code (404, not in the
	 * configured `retryableStatusCodes`) short-circuits after exactly one
	 * attempt even though `maxAttempts` allows more.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-configurable-retry-policy-for-outbound-dispatch-req-007
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-a-non-retryable-status-code-returns-immediately
	 */
	public function testNonRetryableStatusCodeDispatchesOnlyOnce(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$service = $this->buildBrokeredCallService($brokered);

		$counter = $this->mockGuzzleSequence($service, [new Response(404, [], 'not found')]);

		$source = $this->makePlainSource(
			[
				'retryPolicy' => [
					'maxAttempts' => 3,
					'retryableStatusCodes' => [429, 503],
				],
			]
		);

		$service->call(source: $source, endpoint: '/v1/items');

		$this->assertSame(1, $counter->calls);
		$logs = $this->savedCallLogs();
		$this->assertSame(404, $logs[0]['object']['statusCode']);
	}//end testNonRetryableStatusCodeDispatchesOnlyOnce()

	/**
	 * TC-4 / REQ-007 — `$config['retryPolicy']` (the per-call override
	 * SynchronizationService populates from `Synchronization.retryPolicyOverride`)
	 * overrides the Source's own policy per-key for that call only.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-configurable-retry-policy-for-outbound-dispatch-req-007
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-synchronization-level-override-widens-the-retryable-set
	 */
	public function testCallerSuppliedRetryPolicyOverridesSourcePolicy(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$service = $this->buildBrokeredCallService($brokered);

		$counter = $this->mockGuzzleSequence(
			$service,
			[
				new Response(500, [], 'error'),
				new Response(200, [], '{"ok":true}'),
			]
		);

		// Source itself only allows a single attempt.
		$source = $this->makePlainSource(['retryPolicy' => ['maxAttempts' => 1]]);

		$service->call(
			source: $source,
			endpoint: '/v1/items',
			config: [
				'retryPolicy' => [
					'maxAttempts' => 2,
					'retryableStatusCodes' => [500],
					'baseDelayMs' => 1,
				],
			],
		);

		$this->assertSame(2, $counter->calls);
		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$this->assertSame(200, $logs[0]['object']['statusCode']);

		// The retryPolicy directive never leaks into the persisted request envelope.
		$this->assertArrayNotHasKey('retryPolicy', $logs[0]['object']['request']);
	}//end testCallerSuppliedRetryPolicyOverridesSourcePolicy()

	/**
	 * TC-5 / REQ-008 — five consecutive retryable failures open the circuit
	 * breaker, using the DEFAULT threshold (no explicit breaker config on
	 * the Source).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-per-source-circuit-breaker-generalized-into-callservice-req-008
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-five-consecutive-failures-open-the-breaker
	 */
	public function testFiveConsecutiveFailuresOpenTheBreakerWithDefaultThreshold(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$service = $this->buildBrokeredCallService($brokered);

		$this->mockGuzzleSequence(
			$service,
			[
				new Response(503, [], ''),
				new Response(503, [], ''),
				new Response(503, [], ''),
				new Response(503, [], ''),
				new Response(503, [], ''),
			]
		);

		$source = $this->makePlainSource();

		// Each iteration mirrors a real caller re-fetching the Source (whose
		// circuitBreakerFailureCount was just persisted) before the next call
		// — a single CallService::call() only mutates its own local copy of
		// sourceData; the SOURCE ENTITY handed in across five SEPARATE calls
		// must be re-hydrated from the last save to see the running count.
		for ($i = 0; $i < 5; $i++) {
			$service->call(source: $source, endpoint: '/v1/items');

			$sourceSaves = array_values(array_filter($this->saved, static fn ($row) => $row['schema'] === 'source'));
			if (empty($sourceSaves) === false) {
				$source->setObject(end($sourceSaves)['object']);
			}
		}

		$sourceSaves = array_values(array_filter($this->saved, static fn ($row) => $row['schema'] === 'source'));
		$this->assertNotEmpty($sourceSaves);
		$last = end($sourceSaves)['object'];
		$this->assertSame('open', $last['circuitBreakerState']);
		$this->assertNotNull($last['circuitBreakerOpenedAt']);
		$this->assertSame(5, $last['circuitBreakerFailureCount']);
	}//end testFiveConsecutiveFailuresOpenTheBreakerWithDefaultThreshold()

	/**
	 * TC-6 / REQ-008 — an open breaker within its cooldown window
	 * short-circuits with a synthetic 503 CallLog; no HTTP request is
	 * dispatched.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-per-source-circuit-breaker-generalized-into-callservice-req-008
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-an-open-breaker-short-circuits-without-dispatching
	 */
	public function testOpenBreakerWithinCooldownShortCircuitsWithoutDispatching(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$service = $this->buildBrokeredCallService($brokered);

		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->expects($this->never())->method('request');
		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$source = $this->makePlainSource(
			[
				'circuitBreakerState' => 'open',
				'circuitBreakerOpenedAt' => (time() - 10),
			]
		);

		$callLog = $service->call(source: $source, endpoint: '/v1/items');

		$this->assertSame(503, $callLog->getObject()['statusCode']);
		$this->assertSame('Circuit breaker is open for this source', $callLog->getObject()['statusMessage']);
	}//end testOpenBreakerWithinCooldownShortCircuitsWithoutDispatching()

	/**
	 * TC-7a / REQ-008 — a successful half-open probe (breaker open, cooldown
	 * elapsed) closes the breaker and resets the failure count.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-per-source-circuit-breaker-generalized-into-callservice-req-008
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-a-successful-half-open-probe-closes-the-breaker
	 */
	public function testSuccessfulHalfOpenProbeClosesTheBreaker(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$service = $this->buildBrokeredCallService($brokered);

		$this->mockGuzzleSequence($service, [new Response(200, [], '{"ok":true}')]);

		$source = $this->makePlainSource(
			[
				'circuitBreakerState' => 'open',
				'circuitBreakerOpenedAt' => (time() - 35),
				'circuitBreakerFailureCount' => 5,
			]
		);

		$service->call(source: $source, endpoint: '/v1/items');

		$sourceSaves = array_values(array_filter($this->saved, static fn ($row) => $row['schema'] === 'source'));
		$last = end($sourceSaves)['object'];
		$this->assertSame('closed', $last['circuitBreakerState']);
		$this->assertSame(0, $last['circuitBreakerFailureCount']);
	}//end testSuccessfulHalfOpenProbeClosesTheBreaker()

	/**
	 * TC-7b / REQ-008 — a failed half-open probe reopens the breaker
	 * immediately with a fresh `circuitBreakerOpenedAt`.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-per-source-circuit-breaker-generalized-into-callservice-req-008
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-a-failed-half-open-probe-reopens-the-breaker-immediately
	 */
	public function testFailedHalfOpenProbeReopensTheBreakerImmediately(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$service = $this->buildBrokeredCallService($brokered);

		$this->mockGuzzleSequence($service, [new Response(503, [], '')]);

		$openedAt = (time() - 35);
		$source = $this->makePlainSource(
			[
				'circuitBreakerState' => 'open',
				'circuitBreakerOpenedAt' => $openedAt,
				'circuitBreakerFailureCount' => 5,
			]
		);

		$service->call(source: $source, endpoint: '/v1/items');

		$sourceSaves = array_values(array_filter($this->saved, static fn ($row) => $row['schema'] === 'source'));
		$last = end($sourceSaves)['object'];
		$this->assertSame('open', $last['circuitBreakerState']);
		$this->assertGreaterThan($openedAt, $last['circuitBreakerOpenedAt']);
	}//end testFailedHalfOpenProbeReopensTheBreakerImmediately()

	/**
	 * REQ-009 — `tripCircuitBreaker()` forces the breaker open immediately,
	 * regardless of prior state/failure count.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-manual-circuit-breaker-trip-and-reset-req-009
	 */
	public function testTripCircuitBreakerForcesOpenRegardlessOfPriorState(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$service = $this->buildBrokeredCallService($brokered);

		$source = $this->makePlainSource();
		$saved = $service->tripCircuitBreaker(source: $source);

		$data = $saved->getObject();
		$this->assertSame('open', $data['circuitBreakerState']);
		$this->assertNotNull($data['circuitBreakerOpenedAt']);
		$this->assertSame(5, $data['circuitBreakerFailureCount']);
	}//end testTripCircuitBreakerForcesOpenRegardlessOfPriorState()

	/**
	 * REQ-009 — `resetCircuitBreaker()` restores the breaker to closed with
	 * a zero failure count.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-manual-circuit-breaker-trip-and-reset-req-009
	 */
	public function testResetCircuitBreakerRestoresClosedState(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$service = $this->buildBrokeredCallService($brokered);

		$source = $this->makePlainSource(
			[
				'circuitBreakerState' => 'open',
				'circuitBreakerOpenedAt' => time(),
				'circuitBreakerFailureCount' => 7,
			]
		);
		$saved = $service->resetCircuitBreaker(source: $source);

		$data = $saved->getObject();
		$this->assertSame('closed', $data['circuitBreakerState']);
		$this->assertSame(0, $data['circuitBreakerFailureCount']);
		$this->assertNull($data['circuitBreakerOpenedAt']);
	}//end testResetCircuitBreakerRestoresClosedState()

	/**
	 * stream-file-content #110: a `$sink` resource passed to call() is handed to
	 * Guzzle as its `sink` request option (so the body streams into it), and the
	 * resource is kept OUT of the persisted CallLog request config.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-binary-file-downloads-shall-stream-to-storage-without-full-in-memory-buffering
	 */
	public function testCallPassesSinkToGuzzleAndKeepsItOutOfTheCallLog(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$service = $this->buildBrokeredCallService($brokered);

		$capturedOptions = null;
		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->method('request')->willReturnCallback(
			function ($method, $url, $options) use (&$capturedOptions) {
				$capturedOptions = $options;

				return new Response(200, [], 'binary-bytes');
			}
		);

		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$source = new ObjectEntity();
		$source->setUuid('source-uuid-sink');
		$source->setObject(
			[
				'name' => 'sink-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'configuration' => [],
			]
		);

		$sink = fopen('php://temp', 'r+');

		$service->call(source: $source, endpoint: '/download', sink: $sink);

		// The sink was handed to Guzzle as its `sink` request option.
		$this->assertIsArray($capturedOptions);
		$this->assertArrayHasKey('sink', $capturedOptions);
		$this->assertSame($sink, $capturedOptions['sink']);

		// The resource is never persisted into the CallLog request config.
		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$this->assertArrayNotHasKey('sink', $logs[0]['object']['request']);

		fclose($sink);
	}//end testCallPassesSinkToGuzzleAndKeepsItOutOfTheCallLog()

	/**
	 * Regression: with no `$sink` argument, call() passes no `sink` option to
	 * Guzzle — existing callers are byte-for-byte unchanged.
	 *
	 * @return void
	 */
	public function testCallWithoutSinkPassesNoSinkOptionToGuzzle(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$service = $this->buildBrokeredCallService($brokered);

		$capturedOptions = null;
		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->method('request')->willReturnCallback(
			function ($method, $url, $options) use (&$capturedOptions) {
				$capturedOptions = $options;

				return new Response(200, [], '[]');
			}
		);

		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$source = new ObjectEntity();
		$source->setUuid('source-uuid-nosink');
		$source->setObject(
			[
				'name' => 'nosink-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'configuration' => [],
			]
		);

		$service->call(source: $source, endpoint: '/things');

		$this->assertIsArray($capturedOptions);
		$this->assertArrayNotHasKey('sink', $capturedOptions);
	}//end testCallWithoutSinkPassesNoSinkOptionToGuzzle()

	/**
	 * ocon#111 Task 0: `call()` is synchronous and declared `): ObjectEntity`.
	 * Its old `$asynchronous === true` branch returned a Guzzle promise, which
	 * was an unconditional TypeError. The flag must now fail loudly and name the
	 * sibling rather than fatal on a return-type mismatch.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-a-single-object-s-multiple-files-shall-be-fetched-concurrently
	 */
	public function testCallRejectsTheAsynchronousFlagAndNamesTheSibling(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$service = $this->buildBrokeredCallService($brokered);

		// Nothing may be dispatched: the guard must trip before any HTTP happens.
		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->expects($this->never())->method('request');
		$mockClient->expects($this->never())->method('requestAsync');

		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$source = new ObjectEntity();
		$source->setUuid('source-uuid-async-flag');
		$source->setObject(
			[
				'name' => 'async-flag-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'configuration' => [],
			]
		);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessageMatches('/callAsync/');

		$service->call(source: $source, endpoint: '/things', asynchronous: true);
	}//end testCallRejectsTheAsynchronousFlagAndNamesTheSibling()

	/**
	 * ocon#111 Task 0: `callAsync()` dispatches through `requestAsync()` and
	 * resolves to the same `CallLog` ObjectEntity the synchronous path returns —
	 * one consumed shape, so the save phase does not branch on dispatch mode.
	 * ADR-003 also requires an asynchronous call to produce a CallLog.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-a-single-object-s-multiple-files-shall-be-fetched-concurrently
	 */
	public function testCallAsyncResolvesToACallLogEntity(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$service = $this->buildBrokeredCallService($brokered);

		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->expects($this->never())->method('request');
		$mockClient->expects($this->once())
			->method('requestAsync')
			->willReturn(\GuzzleHttp\Promise\Create::promiseFor(new Response(200, [], '{"ok":true}')));

		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$source = new ObjectEntity();
		$source->setUuid('source-uuid-async-ok');
		$source->setObject(
			[
				'name' => 'async-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'configuration' => [],
			]
		);

		$promise = $service->callAsync(source: $source, endpoint: '/things');

		$this->assertInstanceOf(\GuzzleHttp\Promise\PromiseInterface::class, $promise);

		$callLog = $promise->wait();

		$this->assertInstanceOf(
			ObjectEntity::class,
			$callLog,
			'callAsync() must resolve to the same CallLog shape call() returns'
		);
		$this->assertSame(200, ($callLog->getObject()['response']['statusCode'] ?? null));
	}//end testCallAsyncResolvesToACallLogEntity()

	/**
	 * ocon#111: `callAsync()` must refuse a stream-resource sink at the boundary.
	 *
	 * This is the exact defect stream-file-content shipped a fix for — Guzzle
	 * wraps a resource-typed sink in a PSR-7 Stream and closes the resource when
	 * that stream is destructed — and asynchronous dispatch makes it strictly
	 * worse, because the destruct happens at a moment the caller does not
	 * control. A path is the only safe form.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-a-single-object-s-multiple-files-shall-be-fetched-concurrently
	 */
	public function testCallAsyncRefusesAResourceSink(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$service = $this->buildBrokeredCallService($brokered);

		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->expects($this->never())->method('requestAsync');

		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$source = new ObjectEntity();
		$source->setUuid('source-uuid-async-resource');
		$source->setObject(
			[
				'name' => 'async-resource-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'configuration' => [],
			]
		);

		$handle = fopen('php://temp', 'r+');

		try {
			$this->expectException(\InvalidArgumentException::class);
			$this->expectExceptionMessageMatches('/PATH/');

			$service->callAsync(source: $source, endpoint: '/file', sink: $handle);
		} finally {
			if (is_resource($handle) === true) {
				fclose($handle);
			}
		}
	}//end testCallAsyncRefusesAResourceSink()

	/**
	 * ocon#111: the `on_headers` callback reaches Guzzle's request options and is
	 * kept OUT of the persisted CallLog request config — the same treatment
	 * `sink` gets, and for the same reason: a closure is not JSON-persistable and
	 * must never reach Twig rendering or secret redaction.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-concurrency-shall-be-capped-and-configurable
	 */
	public function testCallAsyncPassesOnHeadersToGuzzleAndKeepsItOutOfTheCallLog(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$service = $this->buildBrokeredCallService($brokered);

		$capturedOptions = null;
		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->method('requestAsync')->willReturnCallback(
			function ($method, $url, $options) use (&$capturedOptions) {
				$capturedOptions = $options;

				return \GuzzleHttp\Promise\Create::promiseFor(new Response(200, ['Content-Length' => '1234'], 'x'));
			}
		);

		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$source = new ObjectEntity();
		$source->setUuid('source-uuid-async-headers');
		$source->setObject(
			[
				'name' => 'async-headers-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'configuration' => [],
			]
		);

		$callLog = $service->callAsync(
			source: $source,
			endpoint: '/file',
			onHeaders: function ($response): void {
				// Intentionally empty: presence in the Guzzle options is the assertion.
			}
		)->wait();

		$this->assertIsArray($capturedOptions);
		$this->assertArrayHasKey('on_headers', $capturedOptions);
		$this->assertIsCallable($capturedOptions['on_headers']);

		$persistedRequest = ($callLog->getObject()['request'] ?? []);
		$this->assertArrayNotHasKey(
			'on_headers',
			$persistedRequest,
			'a closure must never reach the persisted CallLog request config'
		);
	}//end testCallAsyncPassesOnHeadersToGuzzleAndKeepsItOutOfTheCallLog()

	/**
	 * ocon#111: a source that is disabled (or rate-limited, or breaker-open)
	 * short-circuits with a synthetic CallLog on the synchronous path. The
	 * asynchronous sibling must FULFIL with that same CallLog rather than reject,
	 * so callers consume one shape and a rejection unambiguously means a
	 * transport failure.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-one-file-s-failure-shall-not-abort-the-others-or-the-object
	 */
	public function testCallAsyncFulfilsWithTheShortCircuitCallLog(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$service = $this->buildBrokeredCallService($brokered);

		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->expects($this->never())->method('requestAsync');

		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$source = new ObjectEntity();
		$source->setUuid('source-uuid-async-disabled');
		$source->setObject(
			[
				'name' => 'disabled-source',
				'isEnabled' => false,
				'location' => 'https://api.example.invalid',
				'configuration' => [],
			]
		);

		$callLog = $service->callAsync(source: $source, endpoint: '/things')->wait();

		$this->assertInstanceOf(
			ObjectEntity::class,
			$callLog,
			'a guard short-circuit must fulfil with its synthetic CallLog, not reject'
		);
	}//end testCallAsyncFulfilsWithTheShortCircuitCallLog()

	/**
	 * Invokes a private CallService method.
	 *
	 * @param string $method The private method name.
	 * @param mixed ...$args The arguments to pass.
	 *
	 * @return mixed The method's return value.
	 */
	private function callPrivate(string $method, ...$args) {
		$ref = new \ReflectionMethod(CallService::class, $method);
		$ref->setAccessible(true);

		return $ref->invoke($this->service, ...$args);
	}//end callPrivate()

	/**
	 * Every secret-bearing header must be replaced, and every other header kept verbatim.
	 *
	 * Guards the key-only iteration in redactSecretsFromConfig(): the loop walks
	 * array_keys($config['headers']) and writes back through $config['headers'][$name].
	 * A loop that iterated a copy, or that dropped the non-secret entries, would fail
	 * here rather than silently ship un-redacted credentials into a CallLog.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	public function testRedactSecretsFromConfigRedactsSecretHeadersAndKeepsTheRest(): void {
		$redacted = $this->callPrivate(
			'redactSecretsFromConfig',
			[
				'headers' => [
					'Authorization' => 'Bearer super-secret',
					'Proxy-Authorization' => 'Basic abc',
					'Cookie' => 'session=1',
					'Set-Cookie' => 'session=1',
					'X-Api-Key' => 'key-123',
					'Accept' => 'application/json',
					'Content-Type' => 'application/json',
				],
			]
		);

		foreach (['Authorization', 'Proxy-Authorization', 'Cookie', 'Set-Cookie', 'X-Api-Key'] as $secret) {
			$this->assertSame(
				'***REDACTED***',
				$redacted['headers'][$secret],
				sprintf('%s must be redacted before the config is persisted', $secret)
			);
		}

		$this->assertSame(
			'application/json',
			$redacted['headers']['Accept'],
			'a non-secret header must survive redaction unchanged'
		);
		$this->assertSame(
			'application/json',
			$redacted['headers']['Content-Type'],
			'a non-secret header must survive redaction unchanged'
		);
		$this->assertCount(
			7,
			$redacted['headers'],
			'redaction must not add or drop header entries'
		);

	}//end testRedactSecretsFromConfigRedactsSecretHeadersAndKeepsTheRest()

	/**
	 * Secret query and form parameters are redacted; ordinary ones are untouched.
	 *
	 * Guards the key-only iteration over the `query` / `form_params` bags.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	public function testRedactSecretsFromConfigRedactsSecretQueryAndFormParams(): void {
		$redacted = $this->callPrivate(
			'redactSecretsFromConfig',
			[
				'query' => [
					'api_key' => 'key-123',
					'page' => '2',
				],
				'form_params' => [
					'password' => 'hunter2',
					'locale' => 'nl',
				],
				'auth' => ['alice', 'hunter2'],
				'cert' => '/etc/ssl/client.pem',
				'ssl_key' => '/etc/ssl/client.key',
			]
		);

		$this->assertSame('***REDACTED***', $redacted['query']['api_key'], 'a secret query param must be redacted');
		$this->assertSame('2', $redacted['query']['page'], 'a non-secret query param must be preserved');
		$this->assertSame('***REDACTED***', $redacted['form_params']['password'], 'a secret form param must be redacted');
		$this->assertSame('nl', $redacted['form_params']['locale'], 'a non-secret form param must be preserved');
		$this->assertSame('***REDACTED***', $redacted['auth'], 'basic-auth credentials must be redacted wholesale');
		$this->assertSame('***REDACTED***', $redacted['cert'], 'a TLS certificate path must be redacted');
		$this->assertSame('***REDACTED***', $redacted['ssl_key'], 'a TLS private-key path must be redacted');

	}//end testRedactSecretsFromConfigRedactsSecretQueryAndFormParams()

	/**
	 * Basic auth scrubs the password from logs and bodies, never the user name.
	 *
	 * A user name such as `stackiq` is not a secret, and scrubbing it rewrote
	 * the response a flow reads (`stackiqId` became `***REDACTED***Id`).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-12-connectors-service-desk-templates/design.md
	 */
	public function testBasicAuthScrubsThePasswordAndNotTheUserName(): void {
		$values = $this->callPrivate('collectSecretValues', ['auth' => ['stackiq', 'mock-password']], 'https://desk.example.org/api');

		$this->assertContains('mock-password', $values);
		$this->assertNotContains('stackiq', $values);

	}//end testBasicAuthScrubsThePasswordAndNotTheUserName()

	/**
	 * A URL keeps its non-secret query parameters and loses only the secret ones.
	 *
	 * Guards the key-only iteration in redactSecretsFromUrl(), which writes back
	 * through $params[$name] while iterating array_keys($params).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	public function testRedactSecretsFromUrlRedactsOnlyTheSecretParameters(): void {
		$redacted = $this->callPrivate(
			'redactSecretsFromUrl',
			'https://api.example.invalid/things?api_key=key-123&page=2&password=hunter2'
		);

		parse_str((string)parse_url($redacted, PHP_URL_QUERY), $params);

		$this->assertSame('***REDACTED***', $params['api_key'], 'a secret query param must be redacted');
		$this->assertSame('***REDACTED***', $params['password'], 'a secret query param must be redacted');
		$this->assertSame('2', $params['page'], 'a non-secret query param must be preserved');
		$this->assertStringStartsWith(
			'https://api.example.invalid/things?',
			$redacted,
			'the URL path must be preserved verbatim'
		);

	}//end testRedactSecretsFromUrlRedactsOnlyTheSecretParameters()

	/**
	 * A URL without a query string, or with nothing secret in it, is returned untouched.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	public function testRedactSecretsFromUrlLeavesCleanUrlsUntouched(): void {
		$this->assertSame(
			'https://api.example.invalid/things',
			$this->callPrivate('redactSecretsFromUrl', 'https://api.example.invalid/things'),
			'a URL with no query string must be returned unchanged'
		);

		$this->assertSame(
			'https://api.example.invalid/things?page=2&sort=name',
			$this->callPrivate('redactSecretsFromUrl', 'https://api.example.invalid/things?page=2&sort=name'),
			'a URL with no secret parameters must be returned unchanged, not re-encoded'
		);

	}//end testRedactSecretsFromUrlLeavesCleanUrlsUntouched()

	/**
	 * App-injected credentials: a refused secret or certificate is a 409 log with nothing
	 * sent, and the hydrated source data and configuration are what the call is sent with.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 */
	public function testInjectedCredentialsRefuseOrReachTheDispatch(): void {
		$outcomes = [];
		foreach (['secret-refused', 'certificate-refused'] as $case) {
			$brokered = $this->createMock(BrokeredCallService::class);
			$brokered->method('hasCredentialRef')->willReturn(false);
			$brokered->method('hasInjectableCredentials')->willReturn(true);
			$brokered->method('hasInjectableTlsIdentity')->willReturn(true);
			if ($case === 'secret-refused') {
				$brokered->method('hydrateInjectableCredentials')->willThrowException(new BrokeredCallConfigurationException(message: 'The secret could not be read.'));
				$brokered->expects($this->never())->method('hydrateInjectableTlsIdentity');
			} else {
				$brokered->method('hydrateInjectableCredentials')->willReturnArgument(0);
				$brokered->method('hydrateInjectableTlsIdentity')->willThrowException(new BrokeredCallConfigurationException(message: 'The certificate could not be read.'));
			}

			$service = $this->buildBrokeredCallService($brokered);
			$this->mockGuzzleSequence($service, []);
			$service->call(source: $this->makePlainSource(), endpoint: '/v1/items');
			$logs = $this->savedCallLogs();
			$outcomes[$case] = [count($logs), $logs[0]['object']['statusCode'], $logs[0]['object']['statusMessage'], $logs[0]['rbac']];
		}

		$this->assertSame(
			[
				'secret-refused' => [1, 409, 'The secret could not be read.', false],
				'certificate-refused' => [1, 409, 'The certificate could not be read.', false],
			],
			$outcomes
		);

		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$brokered->method('hasInjectableCredentials')->willReturn(true);
		$brokered->method('hydrateInjectableCredentials')->willReturnCallback(
			static fn (array $sourceData): array => (['location' => 'https://hydrated.example.invalid'] + $sourceData)
		);
		$brokered->method('hasInjectableTlsIdentity')->willReturn(true);
		$brokered->method('hydrateInjectableTlsIdentity')->willReturnCallback(
			static fn (array $config): array => array_merge($config, ['headers' => ['X-Hydrated' => 'yes']])
		);
		$service = $this->buildBrokeredCallService($brokered);
		$sent = [];
		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->method('request')->willReturnCallback(
			static function (string $method, string $url, array $config) use (&$sent): Response {
				$sent = [$method, $url, ($config['headers']['X-Hydrated'] ?? null)];
				return new Response(200, [], '{}');
			}
		);
		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$service->call(source: $this->makePlainSource(), endpoint: '/v1/items');

		$this->assertSame(['GET', 'https://hydrated.example.invalid/v1/items', 'yes'], $sent);

	}//end testInjectedCredentialsRefuseOrReachTheDispatch()

	/**
	 * A readable configuration placeholder that cannot be resolved is a 409 log with
	 * nothing sent, carrying the refusal's message.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-credential-placeholder-may-configure-any-field-of-a-source-req-sbc-005
	 */
	public function testAReadableConfigurationThatCannotBeResolvedIsRefused(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$brokered->method('hasInjectableCredentials')->willReturn(false);
		$brokered->method('hasInjectableTlsIdentity')->willReturn(false);
		$brokered->method('hasInjectableConfiguration')->willReturn(true);
		$brokered->method('hydrateInjectableConfiguration')->willThrowException(
			new BrokeredCallConfigurationException(message: 'The client id could not be read.')
		);

		$service = $this->buildBrokeredCallService($brokered);
		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->expects($this->never())->method('request');
		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$service->call(source: $this->makePlainSource(), endpoint: '/v1/items');

		$logs = $this->savedCallLogs();
		$this->assertSame(
			[1, 409, 'The client id could not be read.'],
			[count($logs), $logs[0]['object']['statusCode'], $logs[0]['object']['statusMessage']]
		);

	}//end testAReadableConfigurationThatCannotBeResolvedIsRefused()

	/**
	 * The logged request and response of a finished call, and the trace step it adds:
	 * a non-UTF-8 body is logged base64, the remote IP falls back from X-Real-IP to
	 * X-Forwarded-For, and an error status is a failed step with the logged exchange.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-per-source-circuit-breaker-generalized-into-callservice-req-008
	 */
	public function testAFinishedCallLogsItsExchangeAndTracesIt(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$service = $this->buildBrokeredCallService($brokered);
		$this->mockGuzzleSequence(
			$service,
			[
				new Response(500, ['X-Forwarded-For' => '10.0.0.2', 'X-Thing' => 'y'], "\xff\xfe raw"),
				new Response(201, ['X-Real-IP' => '10.0.0.1', 'X-Forwarded-For' => '10.0.0.2'], '{"ok":true}'),
				new Response(204, [], ''),
			]
		);

		$steps = [];
		$trace = $this->createMock(\OCA\Integriq\Service\Helper\ExecutionTraceContext::class);
		$trace->method('addStep')->willReturnCallback(
			static function (...$arguments) use (&$steps): void {
				$steps[] = $arguments;
			}
		);

		$service->call(source: $this->makePlainSource(), endpoint: '/v1/items', config: ['logBody' => SloCurriculumClientHttp::class], trace: $trace);
		$service->call(source: $this->makePlainSource(), endpoint: '/v1/items', method: 'POST', config: ['logBody' => SloCurriculumClientHttp::class]);
		$service->call(source: $this->makePlainSource(), endpoint: '/v1/empty');

		$logs = $this->savedCallLogs();
		$failed = $logs[0]['object'];
		$this->assertSame(['url' => 'https://api.example.invalid/v1/items', 'method' => 'GET'], array_slice($failed['request'], 0, 2, true));
		$response = $failed['response'];
		$this->assertSame([500, 'Internal Server Error', '10.0.0.2', base64_encode("\xff\xfe raw"), 'base64'], [$response['statusCode'], $response['statusMessage'], $response['remoteIp'], $response['body'], $response['encoding']]);
		$this->assertSame(['statusCode', 'statusMessage', 'responseTime', 'size', 'remoteIp', 'headers', 'body', 'encoding'], array_keys($response));
		$this->assertGreaterThanOrEqual(0, $response['responseTime']);
		$this->assertSame(['y'], $response['headers']['X-Thing']);

		$this->assertSame(['10.0.0.1', '{"ok":true}', 'UTF-8', 'POST'], [$logs[1]['object']['response']['remoteIp'], $logs[1]['object']['response']['body'], $logs[1]['object']['response']['encoding'], $logs[1]['object']['request']['method']]);
		$this->assertNull($logs[2]['object']['response']['remoteIp']);

		$this->assertCount(1, $steps);
		[$type, $name, $status, $detail] = $steps[0];
		$this->assertSame(['call', 'retry-source', null, 'error'], [$type, $name, $detail['timing'], $status]);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string)$detail['spanId']);
		$this->assertSame('https://api.example.invalid/v1/items', $detail['input']['url']);
		$this->assertSame(500, $detail['output']['statusCode']);
		$this->assertLessThanOrEqual($detail['finishedAtMicrotime'], $detail['startedAtMicrotime']);

	}//end testAFinishedCallLogsItsExchangeAndTracesIt()

	/**
	 * An asynchronous call classifies its outcome for the breaker as the retry loop does:
	 * a retryable status counts a failure, a success below 400 resets the count, and a
	 * non-retryable error (404) records neither.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-per-source-circuit-breaker-generalized-into-callservice-req-008
	 */
	public function testCallAsyncRecordsTheBreakerOutcomeLikeTheRetryLoop(): void {
		$outcomes = [];
		foreach (['retryable' => 503, 'not-retryable' => 404, 'success' => 200] as $name => $status) {
			$this->saved = [];
			$brokered = $this->createMock(BrokeredCallService::class);
			$brokered->method('hasCredentialRef')->willReturn(false);
			$service = $this->buildBrokeredCallService($brokered);

			$mockClient = $this->createMock(\GuzzleHttp\Client::class);
			$mockClient->method('requestAsync')->willReturn(\GuzzleHttp\Promise\Create::promiseFor(new Response($status, [], '{}')));
			$clientProperty = new \ReflectionProperty(CallService::class, 'client');
			$clientProperty->setAccessible(true);
			$clientProperty->setValue($service, $mockClient);

			$source = new ObjectEntity();
			$source->setUuid('source-uuid-async-breaker');
			$source->setObject(
				[
					'name' => 'async-source',
					'isEnabled' => true,
					'location' => 'https://api.example.invalid',
					'configuration' => [],
					'circuitBreakerFailureCount' => 2,
				]
			);

			$service->callAsync(source: $source, endpoint: '/things')->wait();

			$sourceSaves = array_values(array_filter($this->saved, static fn ($row) => $row['schema'] === 'source'));
			$outcomes[$name] = array_map(
				static fn (array $row): array => [($row['object']['circuitBreakerFailureCount'] ?? null), ($row['object']['circuitBreakerState'] ?? null)],
				$sourceSaves
			);
		}

		$this->assertSame(['retryable' => [[3, null]], 'not-retryable' => [], 'success' => [[0, 'closed']]], $outcomes);

	}//end testCallAsyncRecordsTheBreakerOutcomeLikeTheRetryLoop()

	/**
	 * The network failures a call is logged as a synthetic 503 for.
	 *
	 * The failure is caught as PSR-18's NetworkExceptionInterface rather than a
	 * Guzzle class, because Nextcloud core loads its own Guzzle: Guzzle 7's
	 * ConnectException and Guzzle 8's NetworkException both implement it. A
	 * Guzzle-8-only class is not constructed here, because on a server whose
	 * core ships Guzzle 7 its parent is core's and the class does not load.
	 *
	 * @return array<string, array{0: \Throwable}>
	 */
	public static function networkFailureProvider(): array {
		$request = new \GuzzleHttp\Psr7\Request('GET', 'https://api.example.invalid/v1/items');

		return [
			'a refused connection' => [new \GuzzleHttp\Exception\ConnectException('cURL error 7: Failed to connect', $request)],
			// Guzzle 7 (Nextcloud core's, loaded first) raises a plain
			// RequestException for cURL error 56, with no response.
			'a tunnel the proxy refused, as Guzzle 7 raises it' => [
				new \GuzzleHttp\Exception\RequestException('cURL error 56: CONNECT tunnel failed, response 502', $request),
			],
			'a tunnel the proxy refused' => [
				new class('cURL error 56: CONNECT tunnel failed, response 502', $request)
					extends \RuntimeException
					implements \Psr\Http\Client\NetworkExceptionInterface, \GuzzleHttp\Exception\GuzzleException {
					/**
					 * @param string                                $message The failure.
					 * @param \Psr\Http\Message\RequestInterface $request The request that failed.
					 */
					public function __construct(string $message, private readonly \Psr\Http\Message\RequestInterface $request) {
						parent::__construct(message: $message);
					}

					/**
					 * @return \Psr\Http\Message\RequestInterface
					 */
					public function getRequest(): \Psr\Http\Message\RequestInterface {
						return $this->request;
					}
				},
			],
		];

	}//end networkFailureProvider()

	/**
	 * An upstream that fails below HTTP (a refused or reset connection, a
	 * timeout without a response or a proxy refusing the tunnel) is logged as
	 * the same synthetic 503, synchronously and async, whichever Guzzle raised it.
	 *
	 * @param \Throwable $failure The network failure the client raises.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('networkFailureProvider')]
	public function testANetworkFailureThatIsNotARefusedConnectionIsLoggedAs503(\Throwable $failure): void {
		foreach (['sync', 'async'] as $mode) {
			$brokered = $this->createMock(BrokeredCallService::class);
			$brokered->method('hasCredentialRef')->willReturn(false);
			$service = $this->buildBrokeredCallService(brokered: $brokered);

			$mockClient = $this->createMock(\GuzzleHttp\Client::class);
			$mockClient->method('request')->willThrowException($failure);
			$mockClient->method('requestAsync')->willReturn(\GuzzleHttp\Promise\Create::rejectionFor($failure));
			$clientProperty = new \ReflectionProperty(CallService::class, 'client');
			$clientProperty->setAccessible(true);
			$clientProperty->setValue($service, $mockClient);

			$source = new ObjectEntity();
			$source->setUuid('source-uuid-network-failure');
			$source->setObject(
				[
					'name' => 'unreachable-source',
					'isEnabled' => true,
					'location' => 'https://api.example.invalid',
					'configuration' => [],
				]
			);

			if ($mode === 'sync') {
				$service->call(source: $source, endpoint: '/v1/items');
			} else {
				$service->callAsync(source: $source, endpoint: '/v1/items')->wait();
			}

			$logs = $this->savedCallLogs();
			$this->assertCount(expectedCount: 1, haystack: $logs, message: $mode);
			$this->assertSame(expected: 503, actual: $logs[0]['object']['statusCode'], message: $mode);
		}

	}//end testANetworkFailureThatIsNotARefusedConnectionIsLoggedAs503()

	/**
	 * A transfer failure that carries the upstream's answer (a proxy refusing
	 * with 407, raised as Guzzle 7's plain RequestException) is logged with
	 * that answer's status, not the synthetic 503, synchronously and async.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
	 */
	public function testATransferFailureWithAResponseIsLoggedWithThatResponsesStatus(): void {
		$request = new \GuzzleHttp\Psr7\Request('GET', 'https://api.example.invalid/v1/items');
		// Shaped like Guzzle 7's RequestException (core's, loaded first), which
		// carries the response it got; Guzzle 8's own class takes none.
		$failure = new class('Proxy Authentication Required', $request, new \GuzzleHttp\Psr7\Response(407, [], 'proxy says no'))
			extends \RuntimeException
			implements \Psr\Http\Client\RequestExceptionInterface, \GuzzleHttp\Exception\GuzzleException {
			/**
			 * @param string                                 $message  The failure.
			 * @param \Psr\Http\Message\RequestInterface  $request  The request that failed.
			 * @param \Psr\Http\Message\ResponseInterface $response The answer the proxy gave.
			 */
			public function __construct(
				string $message,
				private readonly \Psr\Http\Message\RequestInterface $request,
				private readonly \Psr\Http\Message\ResponseInterface $response
			) {
				parent::__construct(message: $message);
			}

			/**
			 * @return \Psr\Http\Message\RequestInterface
			 */
			public function getRequest(): \Psr\Http\Message\RequestInterface {
				return $this->request;
			}

			/**
			 * @return \Psr\Http\Message\ResponseInterface
			 */
			public function getResponse(): \Psr\Http\Message\ResponseInterface {
				return $this->response;
			}
		};

		foreach (['sync', 'async'] as $mode) {
			$brokered = $this->createMock(BrokeredCallService::class);
			$brokered->method('hasCredentialRef')->willReturn(false);
			$service = $this->buildBrokeredCallService(brokered: $brokered);

			$mockClient = $this->createMock(\GuzzleHttp\Client::class);
			$mockClient->method('request')->willThrowException($failure);
			$mockClient->method('requestAsync')->willReturn(\GuzzleHttp\Promise\Create::rejectionFor($failure));
			$clientProperty = new \ReflectionProperty(CallService::class, 'client');
			$clientProperty->setAccessible(true);
			$clientProperty->setValue($service, $mockClient);

			$source = new ObjectEntity();
			$source->setUuid('source-uuid-transfer-failure-with-response');
			$source->setObject(
				[
					'name' => 'proxied-source',
					'isEnabled' => true,
					'location' => 'https://api.example.invalid',
					'configuration' => [],
				]
			);

			if ($mode === 'sync') {
				$service->call(source: $source, endpoint: '/v1/items');
			} else {
				$service->callAsync(source: $source, endpoint: '/v1/items')->wait();
			}

			$logs = $this->savedCallLogs();
			$this->assertCount(expectedCount: 1, haystack: $logs, message: $mode);
			$this->assertSame(expected: 407, actual: $logs[0]['object']['statusCode'], message: $mode);
		}

	}//end testATransferFailureWithAResponseIsLoggedWithThatResponsesStatus()

	/**
	 * The outcomes of a synchronous dispatch (an answer, or a failure it
	 * catches), each of which must delete the certificate and key it wrote to
	 * disk for the request.
	 *
	 * @return array<string, array{0: \Throwable|null, 1: int}>
	 */
	public static function transferOutcomeProvider(): array {
		$request = new \GuzzleHttp\Psr7\Request('GET', 'https://api.example.invalid/v1/items');

		return [
			'a 200 answer' => [null, 200],
			'an error answer' => [
				new \GuzzleHttp\Exception\ServerException('Server error', $request, new Response(500, [], 'boom')),
				500,
			],
			'a refused connection' => [
				new \GuzzleHttp\Exception\ConnectException('cURL error 7: Failed to connect', $request),
				503,
			],
			'a tunnel the proxy refused, as Guzzle 7 raises it' => [
				new \GuzzleHttp\Exception\RequestException('cURL error 56: CONNECT tunnel failed, response 502', $request),
				503,
			],
		];

	}//end transferOutcomeProvider()

	/**
	 * A synchronous call removes the client certificate and private key it
	 * wrote for the request, whatever the transfer's outcome: an answer, an
	 * error answer, a refused connection or another transfer failure. The
	 * files hold key material and must not outlive the request.
	 *
	 * @param \Throwable|null $failure The failure the client raises, null for a 200 answer.
	 * @param int             $status  The status the call is logged with.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('transferOutcomeProvider')]
	public function testASyncCallRemovesTheCertificateFilesItWroteWhateverTheOutcome(?\Throwable $failure, int $status): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$service = $this->buildBrokeredCallService(brokered: $brokered);

		$written = [];
		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->method('request')->willReturnCallback(
			function (string $method, string $url, array $options) use (&$written, $failure) {
				$written = [$options['cert'], $options['ssl_key']];
				foreach ($written as $path) {
					$this->assertFileExists(filename: $path);
				}

				if ($failure === null) {
					return new Response(200, [], '{}');
				}

				throw $failure;
			}
		);
		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$source = new ObjectEntity();
		$source->setUuid('source-uuid-failed-transfer-cleanup');
		$source->setObject(
			[
				'name' => 'mtls-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'configuration' => [
					'cert' => "-----BEGIN CERTIFICATE-----\nfixture\n-----END CERTIFICATE-----",
					'ssl_key' => "-----BEGIN PRIVATE KEY-----\nfixture\n-----END PRIVATE KEY-----",
				],
			]
		);

		$service->call(source: $source, endpoint: '/v1/items');

		$this->assertCount(expectedCount: 2, haystack: $written);
		foreach ($written as $path) {
			$this->assertFileDoesNotExist(filename: $path);
		}

		$logs = $this->savedCallLogs();
		$this->assertCount(expectedCount: 1, haystack: $logs);
		$this->assertSame(expected: $status, actual: $logs[0]['object']['statusCode']);

	}//end testASyncCallRemovesTheCertificateFilesItWroteWhateverTheOutcome()

	/**
	 * A CallService over the given collaborators, for the private-helper tests below.
	 *
	 * @param LoggerInterface $logger        The logger.
	 * @param string          $insecureFlag  The `allow_insecure_tls` app config value.
	 * @param BrokeredCallService|null $brokered The brokered-call double.
	 *
	 * @return CallService
	 */
	private function helperService(LoggerInterface $logger, string $insecureFlag = 'false', ?BrokeredCallService $brokered = null): CallService {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $key === 'allow_insecure_tls' ? $insecureFlag : $default
		);
		if ($brokered === null) {
			$brokered = $this->createMock(BrokeredCallService::class);
			$brokered->method('hasCredentialRef')->willReturn(false);
		}

		return new CallService(
			$this->objectService,
			new ArrayLoader([]),
			$this->createMock(AuthenticationService::class),
			$appConfig,
			$logger,
			$brokered,
			new SensitiveFieldRegistry(),
			new BodyCapturePolicy(appConfig: $appConfig),
		);
	}//end helperService()

	/**
	 * Run a private CallService method.
	 *
	 * @param CallService $service The service.
	 * @param string      $method  The method name.
	 * @param mixed       ...$args The arguments.
	 *
	 * @return mixed
	 */
	private function invokePrivate(CallService $service, string $method, mixed ...$args): mixed {
		return (new \ReflectionMethod(CallService::class, $method))->invoke($service, ...$args);
	}//end invokePrivate()

	/**
	 * A zero retention keeps a call log for ever; otherwise the longest retention sets the expiry.
	 *
	 * @return void
	 */
	public function testCalculateExpiresTakesTheLongestRetentionAndZeroMeansNever(): void {
		$this->assertNull($this->invokePrivate($this->service, 'calculateExpires', 60000, 0));

		$before = time();
		$expires = $this->invokePrivate($this->service, 'calculateExpires', 1000, 7200000, 60000);
		$this->assertInstanceOf(\DateTime::class, $expires);
		$this->assertGreaterThanOrEqual($before + 7199, $expires->getTimestamp());
		$this->assertLessThanOrEqual(time() + 7201, $expires->getTimestamp());
	}//end testCalculateExpiresTakesTheLongestRetentionAndZeroMeansNever()

	/**
	 * A path value spells booleans as words, refuses null and objects, and percent-encodes the rest.
	 *
	 * @return void
	 */
	public function testEscapeForPathContextSpellsBooleansAndRefusesNonScalars(): void {
		$this->assertSame('true', $this->invokePrivate($this->service, 'escapeForPathContext', true));
		$this->assertSame('false', $this->invokePrivate($this->service, 'escapeForPathContext', false));
		$this->assertSame('', $this->invokePrivate($this->service, 'escapeForPathContext', null));
		$this->assertSame('', $this->invokePrivate($this->service, 'escapeForPathContext', new \stdClass()));
		$this->assertSame('a%2Fb%20c', $this->invokePrivate($this->service, 'escapeForPathContext', 'a/b c'));
		$this->assertSame(['true', 'x%3F'], $this->invokePrivate($this->service, 'escapeForPathContext', [true, 'x?']));
	}//end testEscapeForPathContextSpellsBooleansAndRefusesNonScalars()

	/**
	 * The create, update and destroy method overrides replace their default, and only theirs.
	 *
	 * @return void
	 */
	public function testDecideMethodHonoursTheOverrideOfEachDefault(): void {
		$overrides = ['createMethod' => 'PUT', 'updateMethod' => 'POST', 'destroyMethod' => 'POST'];

		$this->assertSame('PUT', $this->invokePrivate($this->service, 'decideMethod', 'POST', $overrides));
		$this->assertSame('POST', $this->invokePrivate($this->service, 'decideMethod', 'PUT', $overrides));
		$this->assertSame('POST', $this->invokePrivate($this->service, 'decideMethod', 'PATCH', $overrides));
		$this->assertSame('POST', $this->invokePrivate($this->service, 'decideMethod', 'DELETE', $overrides));

		$this->assertSame('POST', $this->invokePrivate($this->service, 'decideMethod', 'POST', []));
		$this->assertSame('PATCH', $this->invokePrivate($this->service, 'decideMethod', 'PATCH', []));
		$this->assertSame('DELETE', $this->invokePrivate($this->service, 'decideMethod', 'DELETE', []));
	}//end testDecideMethodHonoursTheOverrideOfEachDefault()

	/**
	 * verify:false is turned back on for a remote source unless the admin allowed insecure TLS, and an accept list is flattened.
	 *
	 * @return void
	 */
	public function testNormaliseRequestConfigRefusesVerifyFalseForARemoteSource(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with($this->stringContains('refusing verify:false on non-localhost source'), ['location' => 'https://remote.example/api']);
		$config = $this->invokePrivate(
			$this->helperService(logger: $logger),
			'normaliseRequestConfig',
			['verify' => false, 'headers' => ['accept' => ['application/json', 'text/xml']]],
			['location' => 'https://remote.example/api']
		)['config'];

		$this->assertTrue($config['verify']);
		$this->assertSame('application/json', $config['headers']['accept']);
	}//end testNormaliseRequestConfigRefusesVerifyFalseForARemoteSource()

	/**
	 * verify:false stands for a loopback source and when the admin opted out of TLS checks.
	 *
	 * @return void
	 */
	public function testNormaliseRequestConfigKeepsVerifyFalseForLoopbackOrWhenAllowed(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');

		$strict = $this->helperService(logger: $logger);
		foreach (['localhost', 'localhost:8080/api', 'http://127.0.0.1:9000', 'http://[::1]/x'] as $location) {
			$config = $this->invokePrivate($strict, 'normaliseRequestConfig', ['verify' => false], ['location' => $location])['config'];
			$this->assertFalse($config['verify'], $location);
		}

		$allowed = $this->helperService(logger: $logger, insecureFlag: 'true');
		$config = $this->invokePrivate($allowed, 'normaliseRequestConfig', ['verify' => false], ['location' => 'https://remote.example'])['config'];
		$this->assertFalse($config['verify']);
	}//end testNormaliseRequestConfigKeepsVerifyFalseForLoopbackOrWhenAllowed()

	/**
	 * Rate-limit counters are capped at a million and an unknown kind is taken as is.
	 *
	 * @return void
	 */
	public function testClampRateLimitHeaderCapsCountersAndPassesUnknownKinds(): void {
		$this->assertSame(1000000, $this->invokePrivate($this->service, 'clampRateLimitHeader', '5000000', 'window'));
		$this->assertSame(60, $this->invokePrivate($this->service, 'clampRateLimitHeader', ['60', '30'], 'window'));
		$this->assertSame(5000000, $this->invokePrivate($this->service, 'clampRateLimitHeader', 5000000, 'other'));
		$this->assertNull($this->invokePrivate($this->service, 'clampRateLimitHeader', '-1', 'other'));
	}//end testClampRateLimitHeaderCapsCountersAndPassesUnknownKinds()

	/**
	 * A failing bulk write of buffered call logs is logged, and the batch is not written twice.
	 *
	 * @return void
	 */
	public function testFlushCallLogsLogsAFailedWriteAndEmptiesTheBuffer(): void {
		$this->objectService->expects($this->once())->method('saveObjects')->willThrowException(new \RuntimeException('db gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')
			->with('CallService: could not flush {count} buffered call logs: {error}', ['count' => 2, 'error' => 'db gone']);
		$service = $this->helperService(logger: $logger);
		(new \ReflectionProperty(CallService::class, 'callLogBuffer'))->setValue($service, [['statusCode' => 200], ['statusCode' => 500]]);

		$this->assertSame(2, $service->flushCallLogs());
		$this->assertSame(0, $service->flushCallLogs());
	}//end testFlushCallLogsLogsAFailedWriteAndEmptiesTheBuffer()

	/**
	 * An effective retry policy keeps at least one attempt and the default status codes when given no list.
	 *
	 * @return void
	 */
	public function testEffectiveRetryPolicyRepairsAttemptsAndStatusCodes(): void {
		$policy = $this->invokePrivate(
			$this->service,
			'resolveEffectiveRetryPolicy',
			['retryPolicy' => ['maxAttempts' => 0, 'unknown' => 'dropped']],
			['retryableStatusCodes' => '503']
		);

		$this->assertSame(1, $policy['maxAttempts']);
		$this->assertSame([429, 502, 503, 504], $policy['retryableStatusCodes']);
		$this->assertArrayNotHasKey('unknown', $policy);
	}//end testEffectiveRetryPolicyRepairsAttemptsAndStatusCodes()

	/**
	 * Exponential backoff doubles per attempt up to the cap, and jitter stays within a tenth of it.
	 *
	 * @return void
	 */
	public function testExponentialBackoffIsCappedAndJitteredWithinATenth(): void {
		$policy = ['baseDelayMs' => 20, 'backoffStrategy' => 'exponential', 'maxDelayMs' => 60, 'jitter' => true];

		$start = microtime(true);
		// 20 * 2^(4-1) = 160 ms, capped at 60 ms, plus or minus 6 ms of jitter.
		$this->invokePrivate($this->service, 'sleepRetryBackoff', $policy, 4);
		$elapsed = (microtime(true) - $start) * 1000;

		$this->assertGreaterThanOrEqual(53, $elapsed);
		$this->assertLessThan(150, $elapsed);
	}//end testExponentialBackoffIsCappedAndJitteredWithinATenth()

	/**
	 * A source whose raw re-read fails is dispatched as passed, with a warning.
	 *
	 * @return void
	 */
	public function testAFailedRawReReadFallsBackToThePassedSource(): void {
		$this->objectService->method('find')->willThrowException(new \RuntimeException('register offline'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with(
				'CallService could not re-resolve source raw for dispatch; using the passed entity. register offline',
				$this->callback(static fn (array $context): bool => $context['sourceUuid'] === 'source-uuid-retry')
			);
		$source = $this->makePlainSource();

		$this->assertSame($source, $this->invokePrivate($this->helperService(logger: $logger), 'resolveSourceForDispatch', $source, false));
	}//end testAFailedRawReReadFallsBackToThePassedSource()

	/**
	 * A source whose data cannot be read is not taken for a brokered one.
	 *
	 * @return void
	 */
	public function testAnUnreadableSourceIsNotBrokered(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->expects($this->once())->method('hasCredentialRef')->with([])->willReturn(false);
		$source = $this->createMock(ObjectEntity::class);
		$source->method('getObject')->willThrowException(new \RuntimeException('corrupt'));

		$this->assertFalse(
			$this->invokePrivate($this->helperService(logger: $this->createMock(LoggerInterface::class), brokered: $brokered), 'dispatchesThroughBroker', $source, [])
		);
	}//end testAnUnreadableSourceIsNotBrokered()

	/**
	 * callAsync to a brokered source runs the synchronous brokered call and fulfils with its call log.
	 *
	 * @return void
	 */
	public function testCallAsyncToABrokeredSourceFulfilsWithTheSynchronousCallLog(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(true);
		$brokered->method('prepare')->willReturn(['credentialId' => '00000000-0000-0000-0000-000000000000', 'actingUserId' => null]);
		$brokered->expects($this->once())->method('dispatch')
			->with('00000000-0000-0000-0000-000000000000', null, 'POST', 'https://api.example.invalid/v1/items')
			->willReturn(new Response(201, ['Content-Type' => ['application/json']], '{"id":1}'));
		$service = $this->buildBrokeredCallService($brokered);

		$promise = $service->callAsync(source: $this->makeBrokeredSource(), endpoint: '/v1/items', method: 'POST');

		$this->assertSame('fulfilled', $promise->getState());
		$callLog = $promise->wait();
		$this->assertInstanceOf(ObjectEntity::class, $callLog);
		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs);
		$this->assertSame(201, $logs[0]['object']['statusCode']);
	}//end testCallAsyncToABrokeredSourceFulfilsWithTheSynchronousCallLog()

	/**
	 * An expired rate-limit window is cleared on the source and written back; a live one is left alone.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-rate-limit-window-rolls-over-before-dispatch
	 */
	public function testAnExpiredRateLimitWindowIsResetAndSaved(): void {
		$this->objectService->expects($this->once())->method('saveObject')
			->with(...LegacyObjectArgs::with(method: 'saveObject', expected: [
				'object' => ['name' => 'retry-source', 'rateLimitReset' => null, 'rateLimitRemaining' => null],
				'register' => 'integriq',
				'schema' => 'source',
				'uuid' => 'source-uuid-retry',
				'_rbac' => false,
				'_multitenancy' => false,
			]))
			->willReturn(new ObjectEntity());
		$method = new \ReflectionMethod(CallService::class, 'checkAndResetRateLimit');
		$source = $this->makePlainSource();

		$expired = ['name' => 'retry-source', 'rateLimitReset' => time() - 10, 'rateLimitRemaining' => 0];
		$method->invokeArgs($this->service, [$source, &$expired]);
		$this->assertNull($expired['rateLimitReset']);
		$this->assertNull($expired['rateLimitRemaining']);

		$live = ['name' => 'retry-source', 'rateLimitReset' => time() + 600, 'rateLimitRemaining' => 0];
		$method->invokeArgs($this->service, [$source, &$live]);
		$this->assertSame(0, $live['rateLimitRemaining']);
	}//end testAnExpiredRateLimitWindowIsResetAndSaved()

	/**
	 * The certificate snapshot keeps cert, ssl_key and a string verify path, and nothing else.
	 *
	 * @return void
	 */
	public function testSnapshotCertPathsKeepsOnlyTheCertificateFiles(): void {
		$this->assertSame(
			['cert' => '/tmp/c.pem', 'ssl_key' => ['/tmp/k.pem', 'pw'], 'verify' => '/tmp/ca.pem'],
			$this->invokePrivate(
				$this->service,
				'snapshotCertPaths',
				['cert' => '/tmp/c.pem', 'ssl_key' => ['/tmp/k.pem', 'pw'], 'verify' => '/tmp/ca.pem', 'headers' => ['a' => 'b']]
			)
		);
		$this->assertSame([], $this->invokePrivate($this->service, 'snapshotCertPaths', ['verify' => true]));
	}//end testSnapshotCertPathsKeepsOnlyTheCertificateFiles()
	/**
	 * A concurrent file fetch goes through callAsync() and keeps what the synchronous
	 * engine does for the source: the configured auth header and client certificate
	 * reach Guzzle's asynchronous request, the certificate files are removed once the
	 * promise settles, and the call is logged. The blocking request() is never used.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-files/spec.md#scenario-concurrent-fetch-reuses-callservice-behaviour
	 */
	public function testAnAsynchronousFetchKeepsAuthCertificateCleanupAndCallLogging(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$service = $this->buildBrokeredCallService(brokered: $brokered);

		$options = null;
		$certFiles = [];
		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->expects($this->never())->method('request');
		$mockClient->expects($this->once())->method('requestAsync')->willReturnCallback(
			function (string $method, string $url, array $requestOptions) use (&$options, &$certFiles) {
				$options = $requestOptions;
				$certFiles = [($requestOptions['cert'] ?? null), ($requestOptions['ssl_key'] ?? null)];
				foreach ($certFiles as $path) {
					$this->assertFileExists(filename: (string)$path, message: 'the certificate is written for the request');
				}

				return \GuzzleHttp\Promise\Create::promiseFor(new Response(200, [], 'file-bytes'));
			}
		);
		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$source = new ObjectEntity();
		$source->setUuid('source-uuid-async-auth-cert');
		$source->setObject(
			[
				'name' => 'mtls-file-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'configuration' => [
					'headers' => ['Authorization' => 'Bearer file-token'],
					'cert' => "-----BEGIN CERTIFICATE-----\nfixture\n-----END CERTIFICATE-----",
					'ssl_key' => "-----BEGIN PRIVATE KEY-----\nfixture\n-----END PRIVATE KEY-----",
				],
			]
		);

		$callLog = $service->callAsync(source: $source, endpoint: '/attachment/1')->wait();

		$this->assertIsArray($options, 'the file is fetched through the asynchronous Guzzle transport');
		$this->assertSame('Bearer file-token', ($options['headers']['Authorization'] ?? null), 'the source auth reaches the async request');
		$this->assertCount(2, $certFiles);
		foreach ($certFiles as $path) {
			$this->assertFileDoesNotExist(filename: (string)$path, message: 'the certificate files are removed once the fetch settles');
		}

		$this->assertSame(200, ($callLog->getObject()['response']['statusCode'] ?? null));
		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs, 'the asynchronous fetch is logged like a synchronous call');
		$this->assertSame(200, $logs[0]['object']['statusCode']);
	}//end testAnAsynchronousFetchKeepsAuthCertificateCleanupAndCallLogging()

	/**
	 * A rate-limited source is refused by callAsync() exactly as by call(): nothing is
	 * dispatched, and the promise fulfils with the logged 429.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-files/spec.md#scenario-concurrent-fetch-reuses-callservice-behaviour
	 */
	public function testAnAsynchronousFetchFromARateLimitedSourceIsRefusedWithoutDispatch(): void {
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);
		$service = $this->buildBrokeredCallService(brokered: $brokered);

		$mockClient = $this->createMock(\GuzzleHttp\Client::class);
		$mockClient->expects($this->never())->method('request');
		$mockClient->expects($this->never())->method('requestAsync');
		$clientProperty = new \ReflectionProperty(CallService::class, 'client');
		$clientProperty->setAccessible(true);
		$clientProperty->setValue($service, $mockClient);

		$source = new ObjectEntity();
		$source->setUuid('source-uuid-async-rate-limited');
		$source->setObject(
			[
				'name' => 'rate-limited-file-source',
				'isEnabled' => true,
				'location' => 'https://api.example.invalid',
				'rateLimitRemaining' => 0,
				'rateLimitReset' => (time() + 3600),
				'configuration' => [],
			]
		);

		$callLog = $service->callAsync(source: $source, endpoint: '/attachment/1')->wait();

		$this->assertSame(429, ($callLog->getObject()['statusCode'] ?? ($callLog->getObject()['response']['statusCode'] ?? null)));
		$logs = $this->savedCallLogs();
		$this->assertCount(1, $logs, 'the refusal is logged');
		$this->assertSame(429, $logs[0]['object']['statusCode']);
	}//end testAnAsynchronousFetchFromARateLimitedSourceIsRefusedWithoutDispatch()
}//end class
