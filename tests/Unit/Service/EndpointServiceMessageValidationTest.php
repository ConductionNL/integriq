<?php

/**
 * An endpoint validates its request and its proxied answer (REQ-MSV-002).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/message-schema-validation/spec.md#requirement-an-endpoint-validates-its-request-and-its-proxied-answer-req-msv-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Http\ProblemResponse;
use OCA\Integriq\Rule\AvgBsnPolicyRule;
use OCA\Integriq\Rule\CompositeFanoutRule;
use OCA\Integriq\Rule\ReferenceNumberRule;
use OCA\Integriq\Service\ApprovalService;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridge;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\ConsumerScopeService;
use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\MessageValidation\EndpointMessageGate;
use OCA\Integriq\Service\MessageValidation\JsonSchemaChecker;
use OCA\Integriq\Service\MessageValidation\OpenApiChecker;
use OCA\Integriq\Service\MessageValidation\XsdChecker;
use OCA\Integriq\Service\MessageValidationService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\PerUserAccountNotConnectedException;
use OCA\Integriq\Service\RateLimit\InboundRateLimitService;
use OCA\Integriq\Service\RuleService;
use OCA\Integriq\Service\StorageService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\WebhookSignatureService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\FileService as ORFileService;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IRequestId;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * The whole request path of a proxying endpoint, with the real gate and the
 * real checkers; only the source call, the stored objects and the raw body
 * are stand-ins.
 */
class EndpointServiceMessageValidationTest extends TestCase {

	/**
	 * The message schema the endpoint references.
	 */
	private const SCHEMA_UUID = 'b7f1c2d3-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

	/**
	 * The stored objects.
	 *
	 * @var ORObjectService&MockObject
	 */
	private ORObjectService $objects;

	/**
	 * The source call.
	 *
	 * @var CallService&MockObject
	 */
	private CallService $callService;

	/**
	 * Build the service; the raw body is the given text.
	 *
	 * @param string $rawBody The request body.
	 * @param bool   $withGate Whether the gate is injected.
	 *
	 * @return EndpointService
	 */
	private function service(string $rawBody, bool $withGate = true): EndpointService {
		$logger = new NullLogger();
		$this->objects = ObjectServiceMockBuilder::make($this);
		$this->objects->method('find')->willReturnCallback(
			fn ($id, ?ObjectFindOptions $options = null): ?ObjectEntity => match (($options?->schema)) {
				'message_schema' => ObjectServiceMockBuilder::objectEntity($this, $this->personSchema(), self::SCHEMA_UUID),
				'source' => ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://bron.example.nl', 'isEnabled' => true], 'source-1'),
				'call_log' => ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => 200, 'direction' => 'outbound', 'response' => ['statusCode' => 200]], 'call-log-1'),
				default => null,
			}
		);

		$this->callService = $this->createMock(CallService::class);
		$this->callService->method('renderEndpointPath')->willReturn('/personen');

		$consumerScope = $this->createMock(ConsumerScopeService::class);
		$consumerScope->method('isAllowed')->willReturn(true);

		$json = new JsonSchemaChecker();
		$gate = null;
		if ($withGate === true) {
			$gate = new EndpointMessageGate(
				new MessageValidationService($json, new XsdChecker(), new OpenApiChecker($json)),
				$this->objects,
				$logger
			);
		}

		$service = $this->getMockBuilder(EndpointService::class)
			->setConstructorArgs(
				[
					$this->createMock(ObjectService::class),
					$this->callService,
					$logger,
					$this->urls(),
					$this->createMock(MappingService::class),
					$this->objects,
					$this->createMock(IConfig::class),
					$this->createMock(StorageService::class),
					$this->createMock(OpenRegisterCredentialBridge::class),
					$this->createMock(ContainerInterface::class),
					$this->createMock(SynchronizationService::class),
					$this->createMock(RuleService::class),
					new WebhookSignatureService($logger),
					$this->createMock(InboundRateLimitService::class),
					new CompositeFanoutRule($this->objects, $logger),
					new ReferenceNumberRule(),
					new AvgBsnPolicyRule(),
					$this->createMock(ApprovalService::class),
					$this->createMock(IRequestId::class),
					$this->createMock(originalClassName: EngineFlowRunnerInterface::class),
					$consumerScope,
					$this->createMock(SchemaMapper::class),
					$this->createMock(ORFileService::class),
					null,
					null,
					$gate,
				]
			)
			->onlyMethods(['getRawContent'])
			->getMock();
		$service->method('getRawContent')->willReturn($rawBody);

		return $service;
	}//end service()

	/**
	 * A JSON Schema message schema that requires a bsn.
	 *
	 * @return array<string, mixed>
	 */
	private function personSchema(): array {
		return [
			'name' => 'Person',
			'kind' => 'json-schema',
			'version' => '1',
			'document' => '{"type":"object","required":["bsn"],"properties":{"bsn":{"type":"string"}}}',
		];
	}//end personSchema()

	/**
	 * A proxying endpoint with the given validation block.
	 *
	 * @param array<string, mixed> $validation The validation block.
	 *
	 * @return ObjectEntity
	 */
	private function endpoint(array $validation): ObjectEntity {
		return ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'name' => 'Personen',
				'method' => 'POST',
				'endpoint' => '/personen',
				'targetType' => 'api',
				'targetId' => 'source-1',
				'validation' => $validation,
			],
			'endpoint-1'
		);
	}//end endpoint()

	/**
	 * A URL generator that spells out the route and its parameters.
	 *
	 * @return IURLGenerator
	 */
	private function urls(): IURLGenerator {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $parameters = []): string => 'https://cloud.example.nl/' . $route . '?' . http_build_query($parameters)
		);

		return $urls;
	}//end urls()

	/**
	 * A POST request.
	 *
	 * @return IRequest
	 */
	private function request(): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getMethod')->willReturn('POST');
		$request->method('getParams')->willReturn([]);
		$request->method('getHeader')->willReturn('');

		return $request;
	}//end request()

	/**
	 * The call log the source call answers with.
	 *
	 * @param string $body The answer body.
	 *
	 * @return ObjectEntity
	 */
	private function callLog(string $body): ObjectEntity {
		return ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 200, 'direction' => 'outbound', 'response' => ['statusCode' => 200, 'body' => $body]],
			'call-log-1'
		);
	}//end callLog()

	/**
	 * A header the response set itself; getHeaders() needs a running server.
	 *
	 * @param Response $response The response.
	 * @param string   $name     The header name.
	 *
	 * @return string|null
	 */
	private function header(Response $response, string $name): ?string {
		$headers = (new ReflectionProperty(Response::class, 'headers'))->getValue($response);
		return $headers[$name] ?? null;
	}//end header()

	/**
	 * Mode refuse: a request without bsn is answered 400, names /bsn, and the source is not called.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/message-schema-validation/spec.md#scenario-a-request-missing-a-required-field-is-refused
	 * @spec openspec/specs/message-schema-validation/spec.md#scenario-an-openapi-operation-checks-the-body
	 */
	public function testARequestMissingARequiredFieldIsRefusedAndNotDispatched(): void {
		$service = $this->service(rawBody: '{"naam":"Jansen"}');
		$this->callService->expects($this->never())->method('call');

		$response = $service->handleRequest(
			$this->endpoint(['mode' => 'refuse', 'request' => ['messageSchema' => self::SCHEMA_UUID]]),
			$this->request(),
			'/personen'
		);

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(400, $response->getStatus());
		$this->assertSame('application/problem+json', $this->header($response, 'Content-Type'));
		$this->assertContains('/bsn', array_column($response->getData()['errors'], 'path'));
	}//end testARequestMissingARequiredFieldIsRefusedAndNotDispatched()

	/**
	 * Mode record: the request is dispatched and the call log carries the error.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/message-schema-validation/spec.md#scenario-record-mode-lets-it-through-and-writes-the-error
	 */
	public function testRecordModeDispatchesAndWritesTheErrorToTheCallLog(): void {
		$service = $this->service(rawBody: '{"naam":"Jansen"}');
		$this->callService->expects($this->once())->method('call')->willReturn($this->callLog('{"ok":true}'));

		$saved = [];
		$this->objects->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$saved): ObjectEntity {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$saved[] = ['object' => $object, 'schema' => $schema, 'uuid' => $uuid];
				return new ObjectEntity();
			}
		);

		$response = $service->handleRequest(
			$this->endpoint(['mode' => 'record', 'request' => ['messageSchema' => self::SCHEMA_UUID]]),
			$this->request(),
			'/personen'
		);

		$this->assertSame(200, $response->getStatus());
		$this->assertCount(1, $saved);
		$this->assertSame('call_log', $saved[0]['schema']);
		$this->assertSame('call-log-1', $saved[0]['uuid']);
		$this->assertSame('request', $saved[0]['object']['validation'][0]['direction']);
		$this->assertContains('/bsn', array_column($saved[0]['object']['validation'][0]['errors'], 'path'));
	}//end testRecordModeDispatchesAndWritesTheErrorToTheCallLog()

	/**
	 * Mode refuse: a proxied answer that fails is answered 502.
	 *
	 * @return void
	 */
	public function testAFailingProxiedAnswerIsRefusedWith502(): void {
		$service = $this->service(rawBody: '{"bsn":"999993653"}');
		$this->callService->expects($this->once())->method('call')->willReturn($this->callLog('{"naam":"Jansen"}'));

		$response = $service->handleRequest(
			$this->endpoint(['mode' => 'refuse', 'request' => ['messageSchema' => self::SCHEMA_UUID], 'response' => ['messageSchema' => self::SCHEMA_UUID]]),
			$this->request(),
			'/personen'
		);

		$this->assertSame(502, $response->getStatus());
		$this->assertSame('application/problem+json', $this->header($response, 'Content-Type'));
		$this->assertContains('/bsn', array_column($response->getData()['errors'], 'path'));
	}//end testAFailingProxiedAnswerIsRefusedWith502()

	/**
	 * A valid request and answer pass untouched, and nothing is written.
	 *
	 * @return void
	 */
	public function testAValidRequestAndAnswerPass(): void {
		$service = $this->service(rawBody: '{"bsn":"999993653"}');
		$this->callService->expects($this->once())->method('call')->willReturn($this->callLog('{"bsn":"999993653"}'));
		$this->objects->expects($this->never())->method('saveObject');

		$response = $service->handleRequest(
			$this->endpoint(['mode' => 'refuse', 'request' => ['messageSchema' => self::SCHEMA_UUID], 'response' => ['messageSchema' => self::SCHEMA_UUID]]),
			$this->request(),
			'/personen'
		);

		$this->assertSame(200, $response->getStatus());
	}//end testAValidRequestAndAnswerPass()

	/**
	 * A declared validation is never skipped: without the gate, mode refuse refuses.
	 *
	 * @return void
	 */
	public function testADeclaredValidationWithoutTheValidatorIsRefusedNotSkipped(): void {
		$service = $this->service(rawBody: '{"bsn":"999993653"}', withGate: false);
		$this->callService->expects($this->never())->method('call');

		$response = $service->handleRequest(
			$this->endpoint(['mode' => 'refuse', 'request' => ['messageSchema' => self::SCHEMA_UUID]]),
			$this->request(),
			'/personen'
		);

		$this->assertSame(500, $response->getStatus());
	}//end testADeclaredValidationWithoutTheValidatorIsRefusedNotSkipped()

	/**
	 * An endpoint without a validation block behaves as before.
	 *
	 * @return void
	 */
	public function testAnEndpointWithoutValidationIsUnchanged(): void {
		$service = $this->service(rawBody: '{"naam":"Jansen"}');
		$this->callService->expects($this->once())->method('call')->willReturn($this->callLog('{"ok":true}'));
		$this->objects->expects($this->never())->method('saveObject');

		$response = $service->handleRequest($this->endpoint([]), $this->request(), '/personen');

		$this->assertSame(200, $response->getStatus());
	}//end testAnEndpointWithoutValidationIsUnchanged()

	/**
	 * A proxied answer reaches the inbound caller without the upstream's cookies, address or server headers.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-api-target-is-proxied-to-the-source
	 *
	 * @return void
	 */
	public function testAProxiedAnswerCarriesNoUpstreamSecrets(): void {
		$service = $this->service(rawBody: '{"naam":"Jansen"}');
		$callLog = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'statusCode' => 200,
				'response' => [
					'statusCode' => 200,
					'remoteIp' => '10.0.4.17',
					'headers' => ['Content-Type' => ['application/json'], 'Set-Cookie' => ['session=abc123secret'], 'Server' => ['nginx/1.25.3']],
					'body' => '{"ok":true}',
				],
			],
			'call-log-1'
		);
		$this->callService->method('call')->willReturn($callLog);

		$response = $service->handleRequest($this->endpoint([]), $this->request(), '/personen');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['statusCode' => 200, 'headers' => ['Content-Type' => ['application/json']], 'body' => '{"ok":true}'], $response->getData());
	}//end testAProxiedAnswerCarriesNoUpstreamSecrets()
	/**
	 * A refused request is a problem document: a type URI, the request id, invalid-params, and the old members.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-response-cache-and-problem-errors/specs/endpoint-runtime/spec.md#requirement-every-gateway-error-is-a-problem-document-req-rcpe-002
	 */
	public function testARefusedRequestIsAProblemDocument(): void {
		$service = $this->service(rawBody: '{"naam":"Jansen"}');
		$request = $this->request();
		$request->method('getId')->willReturn('req-42');

		$response = $service->handleRequest(
			$this->endpoint(['mode' => 'refuse', 'request' => ['messageSchema' => self::SCHEMA_UUID]]),
			$request,
			'/personen'
		);

		$this->assertInstanceOf(ProblemResponse::class, $response);
		$data = $response->getData();
		$this->assertSame('https://integriq.nl/problems/validation-failed', $data['type']);
		$this->assertSame(400, $data['status']);
		$this->assertSame('req-42', $data['instance']);
		$this->assertContains('/bsn', array_column($data['invalid-params'], 'name'));
		$this->assertContains('/bsn', array_column($data['errors'], 'path'));
	}//end testARefusedRequestIsAProblemDocument()

	/**
	 * An error the source itself answered is passed through as the source gave it, not as a problem document.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-response-cache-and-problem-errors/specs/endpoint-runtime/spec.md#requirement-every-gateway-error-is-a-problem-document-req-rcpe-002
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-api-target-is-proxied-to-the-source
	 */
	public function testAProxiedSourceErrorIsPassedThrough(): void {
		$service = $this->service(rawBody: '{"bsn":"999990019"}', withGate: false);
		$this->callService->expects($this->once())->method('call')->willReturn(
			ObjectServiceMockBuilder::objectEntity(
				$this,
				['statusCode' => 404, 'direction' => 'outbound', 'response' => ['statusCode' => 404, 'body' => '{"melding":"Persoon niet gevonden"}']],
				'call-log-404'
			)
		);

		$response = $service->handleRequest($this->endpoint([]), $this->request(), '/personen');

		$this->assertNotInstanceOf(ProblemResponse::class, $response);
		$this->assertSame(404, $response->getStatus());
		$this->assertNotSame('application/problem+json', $this->header($response, 'Content-Type'));
	}//end testAProxiedSourceErrorIsPassedThrough()
	/**
	 * A per-user source whose caller has not connected their account answers 401
	 * with the connect prompt, naming the provider and the broker's connect start
	 * (sources-per-user-oauth REQ-PUOA-002).
	 *
	 * @return void
	 */
	public function testAPerUserSourceWithoutAnAccountAnswersTheConnectPrompt(): void {
		$service = $this->service(rawBody: '{}');
		$this->callService->expects($this->once())->method('call')->willThrowException(new PerUserAccountNotConnectedException(provider: 'microsoft'));

		$response = $service->handleRequest($this->endpoint([]), $this->request(), '/personen');

		$this->assertSame(401, $response->getStatus());
		$this->assertInstanceOf(ProblemResponse::class, $response);
		$document = $response->getData();
		$this->assertSame(ProblemResponse::TYPE_BASE . 'connect-account-required', $document['type']);
		$this->assertSame('microsoft', $document['provider']);
		$this->assertSame(
			expected: 'https://cloud.example.nl/openregister.credentialOauth2.start?provider=microsoft&scope=personal&allowedApps%5B0%5D=integriq',
			actual: $document['connectUrl']
		);
		$this->assertStringContainsString('"microsoft"', $document['detail']);
	}//end testAPerUserSourceWithoutAnAccountAnswersTheConnectPrompt()
}//end class
