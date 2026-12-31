<?php

/**
 * Unit tests: the remaining small branches of CallService — certificate key
 * arrays, log expiry, source header defaults, loopback hosts without a scheme,
 * rate-limit header clamping, in-process case-system dispatch, secret
 * redaction edge cases, the rate-limit guard, retry on a thrown transport
 * failure and the relay short-circuit.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/http-call-engine/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use OCA\Integriq\Outbound\Call\BodyCapturePolicy;
use OCA\Integriq\Service\AuthenticationService;
use OCA\Integriq\Service\Call\CallRequest;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\CaseSystem\CaseSystemOperations;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\Integriq\Tests\Support\FunctionShadow;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Twig\Loader\ArrayLoader;

/**
 * Small CallService branches, each pinned to the behaviour it guards.
 */
#[CoversClass(\OCA\Integriq\Service\CallService::class)]
#[UsesClass(\OCA\Integriq\Service\Call\CallRequest::class)]
#[UsesClass(\OCA\Integriq\Service\Call\CallPreparation::class)]
#[UsesClass(\OCA\Integriq\Service\Call\FinishedCall::class)]
#[UsesClass(\OCA\Integriq\Outbound\Call\BodyCapturePolicy::class)]
#[UsesClass(\OCA\Integriq\Service\Security\SensitiveFieldRegistry::class)]
#[UsesClass(\OCA\Integriq\Service\Helper\ExecutionTraceContext::class)]
#[UsesClass(\OCA\Integriq\Service\RetentionSettings::class)]
#[UsesClass(\OCA\Integriq\Observability\Otel\TraceParent::class)]
class CallServiceTailBranchesTest extends TestCase {

	/**
	 * Saves handed to ObjectService::saveObject(), with their target schema.
	 *
	 * @var array<int,array{object:array,schema:string}>
	 */
	private array $saved = [];

	/**
	 * Temp files to remove after a test.
	 *
	 * @var array<int,string>
	 */
	private array $tempFiles = [];

	/**
	 * Remove any temp file a test left behind.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ($this->tempFiles as $file) {
			if (file_exists($file) === true) {
				unlink($file);
			}
		}

		parent::tearDown();
	}//end tearDown()

	/**
	 * A CallService over a recording ObjectService and the given Guzzle double.
	 *
	 * @param Client|null $client The HTTP client double, or null for one that answers 200.
	 * @param SensitiveFieldRegistry|null $registry The registry, or the real one.
	 * @param CaseSystemOperations|null $caseSystem The case-system handler, if any.
	 *
	 * @return CallService
	 */
	private function service(
		?Client $client = null,
		?SensitiveFieldRegistry $registry = null,
		?CaseSystemOperations $caseSystem = null,
	): CallService {
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('saveObject')->willReturnCallback(
			function ($object = [], ObjectSaveOptions $options = new ObjectSaveOptions()) {
				$this->saved[] = ['object' => $object, 'schema' => (string)$options->target->schema];
				$entity = new ObjectEntity();
				$entity->setUuid('saved-' . count($this->saved));
				$entity->setObject($object);
				return $entity;
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);
		$appConfig->method('getValueInt')->willReturnArgument(2);
		$appConfig->method('getValueString')->willReturnArgument(2);

		$clock = $this->createMock(ClockInterface::class);
		$clock->method('now')->willReturn(new DateTimeImmutable('2026-12-07T12:00:00+00:00'));

		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);

		$service = new CallService(
			objectService: $objectService,
			loader: new ArrayLoader([]),
			authenticationService: $this->createMock(AuthenticationService::class),
			appConfig: $appConfig,
			logger: $this->createMock(LoggerInterface::class),
			brokeredCallService: $brokered,
			sensitiveFieldRegistry: ($registry ?? new SensitiveFieldRegistry()),
			bodyCapturePolicy: new BodyCapturePolicy(appConfig: $appConfig, clock: $clock, userSession: $session),
			caseSystemOperations: $caseSystem,
		);

		if ($client === null) {
			$client = $this->createMock(Client::class);
			$client->method('request')->willReturn(new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}'));
		}

		$property = new ReflectionProperty(CallService::class, 'client');
		$property->setValue($service, $client);

		return $service;
	}//end service()

	/**
	 * Invoke a private CallService method.
	 *
	 * @param CallService $service The service.
	 * @param string $method The method name.
	 * @param array $args Named arguments.
	 *
	 * @return mixed
	 */
	private function invoke(CallService $service, string $method, array $args): mixed {
		return (new ReflectionMethod(CallService::class, $method))->invokeArgs($service, $args);
	}//end invoke()

	/**
	 * A source with the given data.
	 *
	 * @param array $data The source object.
	 *
	 * @return ObjectEntity
	 */
	private function source(array $data): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('5b1c2b3a-4e5f-4a6b-8c7d-9e0f1a2b3c4d');
		$source->setObject($data);

		return $source;
	}//end source()

	/**
	 * The call_log records written.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function callLogs(): array {
		$logs = [];
		foreach ($this->saved as $row) {
			if ($row['schema'] === 'call_log') {
				$logs[] = $row['object'];
			}
		}

		return $logs;
	}//end callLogs()

	/**
	 * When tempnam() fails, the certificate still lands in a 0600 file under the legacy `<base>-<stamp>` name.
	 *
	 * @return void
	 */
	public function testCertificateFallsBackToTheLegacyNameWhenTempnamFails(): void {
		$service = $this->service();
		$config = ['cert' => 'pem1\npem2'];
		$cwd = (string)getcwd();
		$dir = sys_get_temp_dir() . '/integriq-legacy-cert-' . bin2hex(random_bytes(4));
		mkdir($dir);
		chdir($dir);
		FunctionShadow::override('tempnam', static fn (): bool => false);

		try {
			$service->getCertificate($config);
			$path = $config['cert'];
			$this->tempFiles[] = $dir . '/' . $path;

			$this->assertMatchesRegularExpression('/^certificate-0\.[0-9]+ [0-9]+[0-9]+$/', $path);
			$this->assertSame(expected: "pem1\npem2", actual: file_get_contents($path));
			$this->assertSame(expected: '0600', actual: substr(sprintf('%o', fileperms($path)), -4));
		} finally {
			FunctionShadow::reset();
			chdir($cwd);
			array_map('unlink', (glob($dir . '/*') ?: []));
			rmdir($dir);
		}
	}//end testCertificateFallsBackToTheLegacyNameWhenTempnamFails()

	/**
	 * A private key given as [contents, passphrase] is written to a 0600 temp file and removed again.
	 *
	 * @return void
	 */
	public function testPrivateKeyArrayIsWrittenToDiskAndRemoved(): void {
		$service = $this->service();
		$config = ['ssl_key' => ['line1\nline2', 'passphrase']];

		$service->getCertificate($config);
		$path = $config['ssl_key'][0];
		$this->tempFiles[] = $path;

		$this->assertNotSame(expected: 'line1\nline2', actual: $path);
		$this->assertSame(expected: 'passphrase', actual: $config['ssl_key'][1]);
		$this->assertSame(expected: "line1\nline2", actual: file_get_contents($path));
		$this->assertSame(expected: '0600', actual: substr(sprintf('%o', fileperms($path)), -4));

		$service->removeFiles($config);
		$this->assertFileDoesNotExist(filename: $path);
	}//end testPrivateKeyArrayIsWrittenToDiskAndRemoved()

	/**
	 * An early error log on a source with an error retention carries an expiry.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/platform-properties/spec.md#scenario-an-administrator-switches-off-an-outside-system
	 */
	public function testEarlyErrorLogCarriesExpiry(): void {
		$result = $this->service()->call(source: $this->source(data: ['isEnabled' => false, 'errorRetention' => 3600]));

		$logs = $this->callLogs();
		$this->assertCount(expectedCount: 1, haystack: $logs);
		$this->assertSame(expected: 409, actual: $logs[0]['statusCode']);
		$this->assertSame(expected: 'This source is not enabled', actual: $logs[0]['statusMessage']);
		$this->assertArrayHasKey(key: 'expires', array: $logs[0]);
		$this->assertGreaterThan(minimum: time(), actual: strtotime($logs[0]['expires']));
		$this->assertSame(expected: 409, actual: $result->getObject()['statusCode']);
	}//end testEarlyErrorLogCarriesExpiry()

	/**
	 * A source that never set isEnabled is refused like a disabled one.
	 *
	 * @return void
	 */
	public function testASourceWithoutIsEnabledIsRefused(): void {
		$result = $this->service()->call(source: $this->source(data: ['location' => 'https://api.example.invalid']));

		$this->assertSame(expected: 409, actual: $result->getObject()['statusCode']);
		$this->assertSame(expected: 'This source is not enabled', actual: $result->getObject()['statusMessage']);
	}//end testASourceWithoutIsEnabledIsRefused()

	/**
	 * A source switched off is refused with a 409 call log naming it, and nothing is sent.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-a-disabled-source-short-circuits-with-a-synthetic-409-calllog
	 */
	public function testADisabledSourceIsRefusedWithoutDispatchAndLoggedAgainstIt(): void {
		$client = $this->createMock(type: Client::class);
		$client->expects($this->never())->method('request');

		$result = $this->service(client: $client)->call(
			source: $this->source(data: ['isEnabled' => false, 'location' => 'https://api.example.invalid'])
		);

		$this->assertSame(expected: 409, actual: $result->getObject()['statusCode']);
		$this->assertSame(expected: 'This source is not enabled', actual: $result->getObject()['statusMessage']);
		$this->assertSame(expected: '5b1c2b3a-4e5f-4a6b-8c7d-9e0f1a2b3c4d', actual: $result->getObject()['source']);
		$this->assertCount(expectedCount: 1, haystack: $this->callLogs());
	}//end testADisabledSourceIsRefusedWithoutDispatchAndLoggedAgainstIt()

	/**
	 * A successful call's log carries the expiry of the source's log retention.
	 *
	 * @return void
	 */
	public function testSuccessLogCarriesExpiry(): void {
		$this->service()->call(
			source: $this->source(data: ['isEnabled' => true, 'location' => 'https://api.example.invalid', 'logRetention' => 3600])
		);

		$logs = $this->callLogs();
		$this->assertCount(expectedCount: 1, haystack: $logs);
		$this->assertSame(expected: 200, actual: $logs[0]['statusCode']);
		$this->assertArrayHasKey(key: 'expires', array: $logs[0]);
		$this->assertGreaterThan(minimum: time(), actual: strtotime($logs[0]['expires']));
	}//end testSuccessLogCarriesExpiry()

	/**
	 * The configured headers join the call's; the deprecated top-level
	 * `headers` field is not read (REQ-SDL-001).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
	 */
	public function testOnlyTheConfiguredHeadersAreMerged(): void {
		$config = $this->invoke(
			service: $this->service(),
			method: 'mergeSourceConfiguration',
			args: [
				'config' => ['headers' => ['Accept' => 'text/plain']],
				'sourceData' => [
					'headers' => ['X-Old' => 'oud'],
					'configuration' => ['headers' => ['Authorization' => 'Bearer x']],
				],
			]
		);

		$this->assertSame(expected: 'text/plain', actual: $config['headers']['Accept']);
		$this->assertSame(expected: 'Bearer x', actual: $config['headers']['Authorization']);
		$this->assertArrayNotHasKey(key: 'X-Old', array: $config['headers']);
	}//end testOnlyTheConfiguredHeadersAreMerged()

	/**
	 * A source's webhook registration is not a request setting, so it never reaches a call.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function testTheWebhookRegistrationIsNotMerged(): void {
		$config = $this->invoke(
			service: $this->service(),
			method: 'mergeSourceConfiguration',
			args: [
				'config' => [],
				'sourceData' => [
					'configuration' => [
						'headers' => ['Accept' => 'application/json'],
						'webhook' => ['registration' => ['create' => ['body' => ['url' => '{{ hookUrl }}']]]],
					],
				],
			]
		);

		$this->assertSame(expected: ['headers' => ['Accept' => 'application/json']], actual: $config);
	}//end testTheWebhookRegistrationIsNotMerged()

	/**
	 * A scheme-less host:port that parse_url reads as a scheme still has its port stripped.
	 *
	 * @return void
	 */
	public function testSchemelessHostWithPortIsJudgedOnHostAlone(): void {
		$service = $this->service();

		$this->assertTrue(condition: $this->invoke(service: $service, method: 'isLoopbackLocation', args: ['location' => 'localhost:api']));
		$this->assertFalse(condition: $this->invoke(service: $service, method: 'isLoopbackLocation', args: ['location' => 'example:api']));
	}//end testSchemelessHostWithPortIsJudgedOnHostAlone()

	/**
	 * A non-numeric or non-scalar rate-limit header is ignored rather than cast to 0.
	 *
	 * @return void
	 */
	public function testNonNumericRateLimitHeaderIsIgnored(): void {
		$service = $this->service();

		$this->assertNull(actual: $this->invoke(service: $service, method: 'clampRateLimitHeader', args: ['rawValue' => ['soon'], 'kind' => 'remaining']));
		$this->assertNull(actual: $this->invoke(service: $service, method: 'clampRateLimitHeader', args: ['rawValue' => [['5']], 'kind' => 'remaining']));
		$this->assertSame(
			expected: 5,
			actual: $this->invoke(service: $service, method: 'clampRateLimitHeader', args: ['rawValue' => ['5'], 'kind' => 'remaining'])
		);
	}//end testNonNumericRateLimitHeaderIsIgnored()

	/**
	 * A case-system source without the handler answers 503, wrapped in a promise when asynchronous.
	 *
	 * @return void
	 */
	public function testCaseSystemSourceWithoutHandlerAnswers503(): void {
		$source = $this->source(data: ['type' => CaseSystemOperations::SOURCE_TYPE]);
		$answer = $this->invoke(
			service: $this->service(),
			method: 'dispatchInProcess',
			args: ['source' => $source, 'endpoint' => 'zaken', 'config' => [], 'asynchronous' => true]
		);

		$this->assertInstanceOf(expected: FulfilledPromise::class, actual: $answer);
		$response = $answer->wait();
		$this->assertSame(expected: 503, actual: $response->getStatusCode());
		$this->assertStringContainsString(needle: 'not available', haystack: (string)$response->getBody());
	}//end testCaseSystemSourceWithoutHandlerAnswers503()

	/**
	 * A case-system source with the handler gets the handler's answer, for its endpoint and config.
	 *
	 * @return void
	 */
	public function testCaseSystemSourceIsAnsweredByTheHandler(): void {
		$source = $this->source(data: ['type' => CaseSystemOperations::SOURCE_TYPE]);
		$handlerResponse = new Response(201, [], '{"id":"z1"}');
		$caseSystem = $this->createMock(CaseSystemOperations::class);
		$caseSystem->expects($this->once())->method('handle')
			->with($source, 'zaken', ['body' => 'x'])
			->willReturn($handlerResponse);

		$answer = $this->invoke(
			service: $this->service(caseSystem: $caseSystem),
			method: 'dispatchInProcess',
			args: ['source' => $source, 'endpoint' => 'zaken', 'config' => ['body' => 'x'], 'asynchronous' => false]
		);

		$this->assertSame(expected: $handlerResponse, actual: $answer);
	}//end testCaseSystemSourceIsAnsweredByTheHandler()

	/**
	 * When the registry answers something other than an array, the exchange is kept as it was.
	 *
	 * @return void
	 */
	public function testMaskingFallsBackToTheExchangeOnNonArray(): void {
		$registry = $this->createMock(SensitiveFieldRegistry::class);
		$registry->method('maskPersonalData')->willReturn('masked');

		$exchange = ['body' => 'bsn 123456782'];
		$this->assertSame(
			expected: $exchange,
			actual: $this->invoke(service: $this->service(registry: $registry), method: 'maskPersonalData', args: ['exchange' => $exchange])
		);
	}//end testMaskingFallsBackToTheExchangeOnNonArray()

	/**
	 * The scrubber over a registry that flags nothing.
	 *
	 * @return \OCA\Integriq\Service\Call\SecretValueScrubber
	 */
	private function scrubber(): \OCA\Integriq\Service\Call\SecretValueScrubber {
		return new \OCA\Integriq\Service\Call\SecretValueScrubber(registry: new SensitiveFieldRegistry());
	}//end scrubber()

	/**
	 * Redaction edge cases: an empty query, a non-scalar secret and an empty secret value.
	 *
	 * @return void
	 */
	public function testRedactionEdgeCases(): void {
		$service = $this->service();

		$this->assertSame(
			expected: 'https://a.example.invalid/x?',
			actual: $this->invoke(service: $service, method: 'redactSecretsFromUrl', args: ['url' => 'https://a.example.invalid/x?'])
		);
		$this->assertSame(expected: [], actual: $this->scrubber()->flattenSecretValue(value: null));
		$this->assertSame(
			expected: 'token=***REDACTED*** ok',
			actual: $this->scrubber()->redactSecretValuesFromString(body: 'token=s3cr3t ok', secretValues: ['', 's3cr3t'])
		);
	}//end testRedactionEdgeCases()

	/**
	 * A transient call log made during a trace names the trace as its session.
	 *
	 * @return void
	 */
	public function testTransientCallLogNamesTheTrace(): void {
		$trace = new ExecutionTraceContext(entryPoint: 'test', traceId: '11111111-2222-4333-8444-555555555555');
		$log = $this->invoke(
			service: $this->service(),
			method: 'buildTransientCallLog',
			args: [
				'source' => $this->source(data: []),
				'data' => ['request' => [], 'response' => ['statusCode' => 200, 'statusMessage' => 'OK']],
				'trace' => $trace,
			]
		);

		$this->assertSame(expected: '11111111-2222-4333-8444-555555555555', actual: $log->getObject()['sessionId']);
	}//end testTransientCallLogNamesTheTrace()

	/**
	 * A source with no remaining rate-limit budget is refused with 429 before anything is sent.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-rate-limit-zero-blocks-the-call
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-a-rate-limited-source-short-circuits-with-a-synthetic-429-calllog
	 */
	public function testExhaustedRateLimitIsRefused(): void {
		$client = $this->createMock(Client::class);
		$client->expects($this->never())->method('request');

		$result = $this->service(client: $client)->call(
			source: $this->source(
				data: [
					'isEnabled' => true,
					'location' => 'https://api.example.invalid',
					'rateLimitRemaining' => 0,
					'rateLimitReset' => (time() + 600),
				]
			)
		);

		$this->assertSame(expected: 429, actual: $result->getObject()['statusCode']);
		$this->assertStringContainsString(needle: 'rate limit', haystack: $result->getObject()['statusMessage']);
		$this->assertSame(expected: '5b1c2b3a-4e5f-4a6b-8c7d-9e0f1a2b3c4d', actual: $result->getObject()['source']);
	}//end testExhaustedRateLimitIsRefused()

	/**
	 * With retryOnTimeout, a thrown transport failure counts against the breaker and is retried.
	 *
	 * @return void
	 */
	public function testThrownTransportFailureIsRetriedWhenConfigured(): void {
		$client = $this->createMock(Client::class);
		$client->expects($this->exactly(count: 2))->method('request')->willReturnOnConsecutiveCalls(
			$this->throwException(exception: new RuntimeException('connection timed out')),
			new Response(200, [], '{"ok":true}')
		);

		$result = $this->service(client: $client)->call(
			source: $this->source(
				data: [
					'isEnabled' => true,
					'location' => 'https://api.example.invalid',
					'retryPolicy' => ['retryOnTimeout' => true, 'maxAttempts' => 2, 'baseDelayMs' => 0],
				]
			)
		);

		$this->assertSame(expected: 200, actual: $result->getObject()['statusCode']);

		$sourceSaves = array_values(array_filter($this->saved, static fn (array $row): bool => $row['schema'] === 'source'));
		$this->assertNotEmpty(actual: $sourceSaves, message: 'The failed attempt is recorded on the source.');
		$this->assertSame(expected: 1, actual: $sourceSaves[0]['object']['circuitBreakerFailureCount']);
	}//end testThrownTransportFailureIsRetriedWhenConfigured()

	/**
	 * Without retryOnTimeout, a thrown transport failure propagates after one attempt.
	 *
	 * @return void
	 */
	public function testThrownTransportFailureIsRethrownByDefault(): void {
		$client = $this->createMock(Client::class);
		$client->expects($this->once())->method('request')->willThrowException(new RuntimeException('connection timed out'));

		$this->expectException(exception: RuntimeException::class);
		$this->service(client: $client)->call(source: $this->source(data: ['isEnabled' => true, 'location' => 'https://api.example.invalid']));
	}//end testThrownTransportFailureIsRethrownByDefault()

	/**
	 * A relay to a disabled source returns the early error log and sends nothing.
	 *
	 * @return void
	 */
	public function testRelayToDisabledSourceShortCircuits(): void {
		$client = $this->createMock(Client::class);
		$client->expects($this->never())->method('request');

		$result = $this->service(client: $client)->relay(
			source: $this->source(data: ['isEnabled' => false]),
			request: new CallRequest(
				endpoint: 'mcp',
				method: 'POST',
				config: [],
				sink: Utils::streamFor(''),
				onHeaders: static function (): void {
			},
				withholdBodies: true
			)
		);

		$this->assertSame(expected: 409, actual: $result->getObject()['statusCode']);
	}//end testRelayToDisabledSourceShortCircuits()

	/**
	 * Log fields that are not an array are dropped, and do not reach the request.
	 *
	 * @return void
	 */
	public function testNonArrayLogFieldsAreDropped(): void {
		$this->service()->relay(
			source: $this->source(data: ['isEnabled' => true, 'location' => 'https://api.example.invalid']),
			request: new CallRequest(
				endpoint: 'mcp',
				method: 'POST',
				config: ['logFields' => 'mcpTool'],
				sink: Utils::streamFor(''),
				onHeaders: static function (): void {
			},
				withholdBodies: true
			)
		);

		$logs = $this->callLogs();
		$this->assertCount(expectedCount: 1, haystack: $logs);
		$this->assertArrayNotHasKey(key: 'logFields', array: $logs[0]['request']['config'] ?? []);
		$this->assertStringNotContainsString(needle: 'mcpTool', haystack: (string)json_encode($logs[0]));
	}//end testNonArrayLogFieldsAreDropped()

	/**
	 * A prepared call whose headers are not an array gets no traceparent.
	 *
	 * @return void
	 */
	public function testTraceParentLeavesNonArrayHeadersAlone(): void {
		$prepared = ['config' => ['headers' => 'X-A: b']];
		$result = $this->invoke(
			service: $this->service(),
			method: 'withTraceParent',
			args: ['prepared' => $prepared, 'trace' => new ExecutionTraceContext(entryPoint: 'test')]
		);

		$this->assertSame(expected: $prepared, actual: $result);
	}//end testTraceParentLeavesNonArrayHeadersAlone()
}//end class
