<?php

/**
 * Unit tests for the request edges of EndpointService: product headers and
 * logging around handleRequest, the mcp and feed targets' refusals, the
 * problem-document conversions and the inbound header filter.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/endpoint-runtime/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Http\ProblemResponse;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridge;
use OCA\Integriq\Service\Endpoint\GraphqlDocumentReader;
use OCA\Integriq\Service\Endpoint\GraphqlHttpRequest;
use OCA\Integriq\Service\Endpoint\GraphqlProxyHandler;
use OCA\Integriq\Service\Endpoint\McpProxyCall;
use OCA\Integriq\Service\Endpoint\McpProxyHandler;
use OCA\Integriq\Service\Endpoint\UpstreamPathTemplate;
use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\Helper\FlowToken;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Observability\Otel\TraceParent;
use OCA\Integriq\Service\ProductPolicyService;
use OCA\Integriq\Service\RateLimit\InboundRateLimitService;
use OCA\Integriq\Service\RateLimit\RateLimitDecision;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\Integriq\Tests\Support\FunctionShadow;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use UnexpectedValueException;

/**
 * The request edges of EndpointService, driven through its public entry point or reflection.
 */
#[CoversClass(EndpointService::class)]
#[UsesClass(ProblemResponse::class)]
#[UsesClass(RateLimitDecision::class)]
#[UsesClass(RegisterSave::class)]
#[UsesClass(FlowToken::class)]
#[UsesClass(ExecutionTraceContext::class)]
#[UsesClass(TraceParent::class)]
#[UsesClass(UpstreamPathTemplate::class)]
#[UsesClass(McpProxyCall::class)]
#[UsesClass(GraphqlProxyHandler::class)]
#[UsesClass(GraphqlHttpRequest::class)]
#[UsesClass(GraphqlDocumentReader::class)]
class EndpointServiceRequestEdgesTest extends TestCase {

	/**
	 * Collaborator doubles by constructor parameter name.
	 *
	 * @var array<string, mixed>
	 */
	private array $deps = [];

	/**
	 * Build the subject with doubles for every required collaborator and a fixed raw body.
	 *
	 * @param array<string, mixed> $overrides Constructor arguments by name.
	 * @param string               $rawBody   What getRawContent() answers.
	 *
	 * @return EndpointService&MockObject
	 */
	private function service(array $overrides = [], string $rawBody = ''): EndpointService {
		$args = [];
		foreach ((new ReflectionMethod(EndpointService::class, '__construct'))->getParameters() as $parameter) {
			$name = $parameter->getName();
			if (array_key_exists($name, $overrides) === true) {
				$args[$name] = $overrides[$name];
				continue;
			}

			if ($parameter->isOptional() === true) {
				continue;
			}

			$args[$name] = $this->createMock((string)$parameter->getType());
		}

		$this->deps = $args;

		$service = $this->getMockBuilder(EndpointService::class)
			->setConstructorArgs($args)
			->onlyMethods(['getRawContent'])
			->getMock();
		$service->method('getRawContent')->willReturn($rawBody);

		return $service;
	}//end service()

	/**
	 * Invoke a private method.
	 *
	 * @param EndpointService $service The subject.
	 * @param string          $name    The method.
	 * @param array           $args    Its arguments.
	 *
	 * @return mixed
	 */
	private function call(EndpointService $service, string $name, array $args): mixed {
		return (new ReflectionMethod(EndpointService::class, $name))->invokeArgs($service, $args);
	}//end call()

	/**
	 * A request double.
	 *
	 * @param string $method The HTTP method.
	 *
	 * @return IRequest&MockObject
	 */
	private function request(string $method = 'GET'): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getId')->willReturn('req-1');
		$request->method('getMethod')->willReturn($method);
		$request->method('getParams')->willReturn([]);
		$request->method('getHeader')->willReturn('');
		$request->method('getRemoteAddress')->willReturn('192.0.2.10');

		return $request;
	}//end request()

	/**
	 * The headers a response holds; Response::getHeaders() needs a booted server.
	 *
	 * @param Response $response The response.
	 *
	 * @return array<string, string>
	 */
	private function headers(Response $response): array {
		return (new ReflectionProperty(Response::class, 'headers'))->getValue($response);
	}//end headers()

	// ---------------------------------------------------------------------
	// handleRequest around a product
	// ---------------------------------------------------------------------

	/**
	 * A product-attached endpoint answers with the rate-limit and deprecation headers,
	 * as a problem document, and leaves an inbound call log naming the product and the status.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-the-full-pipeline-path-also-carries-deprecation-headers
	 *
	 * @return void
	 */
	public function testAProductEndpointCarriesItsHeadersAndIsLogged(): void {
		$product = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Zaken', 'endpoints' => ['ep-1']], 'prod-1');

		$objects = $this->createMock(ORObjectService::class);
		// A row that is not an object is skipped, the product that lists the endpoint is found.
		$objects->method('findAll')->willReturn(['results' => ['not-an-object', $product]]);
		$objects->method('find')->willReturn(null);
		$saved = [];
		$objects->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved): ObjectEntity {
				$saved[] = $object;
				return new ObjectEntity();
			}
		);

		$policy = $this->createMock(ProductPolicyService::class);
		$policy->expects($this->once())->method('buildDeprecationHeaders')->with($product)
			->willReturn(['Deprecation' => '@1767225600', 'Sunset' => 'Thu, 31 Dec 2026 00:00:00 GMT']);

		$limits = $this->createMock(InboundRateLimitService::class);
		$limits->expects($this->once())->method('enforce')
			->with('endpoint:ep-1:ip:192.0.2.10', ['limit' => 10, 'window' => 60], null)
			->willReturn(new RateLimitDecision(allowed: true, hasRateLimit: true, limit: 10, remaining: 9, resetSeconds: 60));

		$service = $this->service(['orObjectService' => $objects, 'productPolicyService' => $policy, 'rateLimitService' => $limits]);
		$endpoint = ObjectServiceMockBuilder::objectEntity(
			$this,
			['targetType' => 'mcp', 'targetId' => 'src-missing', 'endpoint' => '/tools', 'anonymousRateLimit' => ['limit' => 10, 'window' => 60]],
			'ep-1'
		);

		$response = $service->handleRequest($endpoint, $this->request(), 'tools');

		$this->assertInstanceOf(ProblemResponse::class, $response);
		$this->assertSame(404, $response->getStatus());
		$this->assertSame('Source not found', $response->getData()['detail']);
		$headers = $this->headers($response);
		$this->assertSame('10', $headers['RateLimit-Limit']);
		$this->assertSame('9', $headers['RateLimit-Remaining']);
		$this->assertSame('60', $headers['RateLimit-Reset']);
		$this->assertSame('@1767225600', $headers['Deprecation']);
		$this->assertSame('Thu, 31 Dec 2026 00:00:00 GMT', $headers['Sunset']);

		$this->assertCount(1, $saved);
		$this->assertSame(404, $saved[0]['statusCode']);
		$this->assertSame('inbound', $saved[0]['direction']);
		$this->assertSame('prod-1', $saved[0]['product']);
		$this->assertSame('ep-1', $saved[0]['endpoint']);
		$this->assertIsInt($saved[0]['responseTime']);
	}//end testAProductEndpointCarriesItsHeadersAndIsLogged()

	/**
	 * An endpoint that belongs to no product answers without the deprecation headers and leaves no call log.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-an-endpoint-in-no-product-carries-neither-header
	 *
	 * @return void
	 */
	public function testAnEndpointInNoProductCarriesNeitherDeprecationHeader(): void {
		$objects = $this->createMock(ORObjectService::class);
		$objects->method('findAll')->willReturn(['results' => []]);
		$objects->method('find')->willReturn(null);
		$objects->expects($this->never())->method('saveObject');

		$policy = $this->createMock(ProductPolicyService::class);
		$policy->expects($this->never())->method('buildDeprecationHeaders');

		$service = $this->service(['orObjectService' => $objects, 'productPolicyService' => $policy]);
		$endpoint = ObjectServiceMockBuilder::objectEntity(
			$this,
			['targetType' => 'mcp', 'targetId' => 'src-missing', 'endpoint' => '/tools'],
			'ep-1'
		);

		$response = $service->handleRequest($endpoint, $this->request(), 'tools');

		$this->assertSame(404, $response->getStatus());
		$headers = $this->headers($response);
		$this->assertArrayNotHasKey('Deprecation', $headers);
		$this->assertArrayNotHasKey('Sunset', $headers);
	}//end testAnEndpointInNoProductCarriesNeitherDeprecationHeader()

	// ---------------------------------------------------------------------
	// handleMcpRequest
	// ---------------------------------------------------------------------

	/**
	 * An mcp endpoint whose source is not found answers 404 and renders no upstream path.
	 *
	 * @return void
	 */
	public function testAnMcpEndpointWithoutItsSourceAnswers404(): void {
		$calls = $this->createMock(CallService::class);
		$calls->expects($this->never())->method('renderEndpointPath');
		$service = $this->service(['callService' => $calls]);

		$response = $this->call(
			$service,
			'handleMcpRequest',
			[ObjectServiceMockBuilder::objectEntity($this, ['targetType' => 'mcp', 'targetId' => 'gone'], 'ep-mcp'), $this->request('POST'), 'mcp']
		);

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'Source not found'], $response->getData());
	}//end testAnMcpEndpointWithoutItsSourceAnswers404()

	/**
	 * An upstream path that escapes its source is refused with 400 and logged, without reaching the tool server.
	 *
	 * @return void
	 */
	public function testAnMcpUpstreamPathThatCannotBeResolvedIsRefused(): void {
		$objects = $this->createMock(ORObjectService::class);
		$objects->method('find')->willReturn(ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://tools.internal/'], 'src-1'));
		$calls = $this->createMock(CallService::class);
		$calls->method('renderEndpointPath')->willThrowException(new UnexpectedValueException('dot segments'));
		$calls->expects($this->never())->method('relay');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('integriq: refused upstream path for MCP endpoint ep-mcp: dot segments');

		$service = $this->service(['orObjectService' => $objects, 'callService' => $calls, 'logger' => $logger]);

		$response = $this->call(
			$service,
			'handleMcpRequest',
			[ObjectServiceMockBuilder::objectEntity($this, ['targetType' => 'mcp', 'targetId' => 'src-1'], 'ep-mcp'), $this->request('POST'), '../admin']
		);

		$this->assertSame(400, $response->getStatus());
		$this->assertSame(
			['error' => 'The upstream path for this endpoint could not be resolved to a contained path'],
			$response->getData()
		);
	}//end testAnMcpUpstreamPathThatCannotBeResolvedIsRefused()

	/**
	 * A resolved consumer, not the caller's address, keys the relay; the relay gets the rendered path and the body.
	 *
	 * @return void
	 */
	public function testAnMcpRelayIsKeyedOnTheResolvedConsumer(): void {
		$source = ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://tools.internal/'], 'src-1');
		$objects = $this->createMock(ORObjectService::class);
		$objects->method('find')->willReturn($source);
		$calls = $this->createMock(CallService::class);
		$calls->method('renderEndpointPath')->willReturn('mcp');
		$auth = $this->createMock(OpenRegisterCredentialBridge::class);
		$auth->method('getResolvedConsumer')->willReturn(ObjectServiceMockBuilder::objectEntity($this, [], 'consumer-7'));

		$service = $this->service(['orObjectService' => $objects, 'callService' => $calls, 'authorizationService' => $auth], '{"jsonrpc":"2.0"}');

		$relayed = new Response();
		$captured = null;
		$handler = $this->createMock(McpProxyHandler::class);
		$handler->expects($this->once())->method('handle')->willReturnCallback(
			function (McpProxyCall $call) use (&$captured, $relayed): Response {
				$captured = $call;
				return $relayed;
			}
		);
		(new ReflectionProperty(EndpointService::class, 'mcpProxyHandler'))->setValue($service, $handler);

		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['targetType' => 'mcp', 'targetId' => 'src-1'], 'ep-mcp');
		$response = $this->call($service, 'handleMcpRequest', [$endpoint, $this->request('POST'), 'mcp']);

		$this->assertSame($relayed, $response);
		$this->assertSame('consumer:consumer-7', $captured->consumerKey);
		$this->assertSame('mcp', $captured->upstreamPath);
		$this->assertSame('{"jsonrpc":"2.0"}', $captured->rawBody);
		$this->assertSame($source, $captured->source);
		$this->assertTrue((new ReflectionProperty(EndpointService::class, 'proxiedAnswer'))->getValue($service));
	}//end testAnMcpRelayIsKeyedOnTheResolvedConsumer()

	// ---------------------------------------------------------------------
	// Feed handler resolution
	// ---------------------------------------------------------------------

	/**
	 * A feed endpoint whose handler cannot be resolved answers 404 before any check runs.
	 *
	 * @return void
	 */
	public function testAFeedWithoutAResolvableHandlerAnswers404(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('not registered'));
		$limits = $this->createMock(InboundRateLimitService::class);
		$limits->expects($this->never())->method('enforce');
		$service = $this->service(['containerInterface' => $container, 'rateLimitService' => $limits]);

		$feed = ObjectServiceMockBuilder::objectEntity($this, ['targetType' => 'feed', 'feed' => ['schema' => 'zaak']], 'ep-feed');
		$response = $this->call($service, 'answerBeforeTarget', [$feed, $this->request(), [], true]);

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'This feed is not available.'], $response->getData());
	}//end testAFeedWithoutAResolvableHandlerAnswers404()

	/**
	 * A container entry that is not a feed handler is not used.
	 *
	 * @return void
	 */
	public function testAContainerEntryThatIsNotAFeedHandlerIsIgnored(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn(new stdClass());
		$service = $this->service(['containerInterface' => $container]);

		$this->assertNull($this->call($service, 'feedRequestHandler', []));
	}//end testAContainerEntryThatIsNotAFeedHandlerIsIgnored()

	// ---------------------------------------------------------------------
	// Problem documents
	// ---------------------------------------------------------------------

	/**
	 * A rule refusal whose body is not an array still becomes a problem document with the status and instance.
	 *
	 * @return void
	 */
	public function testARefusalWithANonArrayBodyBecomesAProblemDocument(): void {
		$service = $this->service();

		$response = $this->call($service, 'transformError', [new JSONResponse('plain text', 502), $this->request()]);

		$this->assertInstanceOf(ProblemResponse::class, $response);
		$this->assertSame(502, $response->getStatus());
		$data = $response->getData();
		$this->assertSame('req-1', $data['instance']);
		$this->assertNotContains('plain text', $data);
	}//end testARefusalWithANonArrayBodyBecomesAProblemDocument()

	/**
	 * A refusal that carries no data at all still becomes a problem document with the status.
	 *
	 * A bare Response has no getData(); reading it used to end in a fatal error.
	 *
	 * @return void
	 */
	public function testARefusalWithoutDataBecomesAProblemDocument(): void {
		$bare = new Response();
		$bare->setStatus(503);

		$response = $this->call($this->service(), 'transformError', [$bare, $this->request()]);

		$this->assertInstanceOf(ProblemResponse::class, $response);
		$this->assertSame(503, $response->getStatus());
		$this->assertSame('req-1', $response->getData()['instance']);
	}//end testARefusalWithoutDataBecomesAProblemDocument()

	/**
	 * A 2xx answer passes transformError unchanged.
	 *
	 * @return void
	 */
	public function testASuccessfulAnswerIsNotTransformed(): void {
		$ok = new JSONResponse(['ok' => true], 200);

		$this->assertSame($ok, $this->call($this->service(), 'transformError', [$ok, $this->request()]));
	}//end testASuccessfulAnswerIsNotTransformed()

	/**
	 * A gateway error whose body is a scalar is carried as its JSON in the problem document's detail.
	 *
	 * @return void
	 */
	public function testAScalarErrorBodyIsCarriedAsJsonDetail(): void {
		$response = $this->call($this->service(), 'asProblem', [new JSONResponse('boom', 500), $this->request()]);

		$this->assertInstanceOf(ProblemResponse::class, $response);
		$this->assertSame(500, $response->getStatus());
		$this->assertSame('"boom"', $response->getData()['detail']);
		$this->assertSame('"boom"', $response->getData()['error']);
	}//end testAScalarErrorBodyIsCarriedAsJsonDetail()

	/**
	 * An answer whose header store is not an array yields no headers.
	 *
	 * @return void
	 */
	public function testAnAnswerWithoutAHeaderStoreYieldsNoHeaders(): void {
		$response = new Response();
		(new ReflectionProperty(Response::class, 'headers'))->setValue($response, null);

		$method = new ReflectionMethod(EndpointService::class, 'headersWithoutContentType');

		$this->assertSame([], $method->invoke(null, $response));
	}//end testAnAnswerWithoutAHeaderStoreYieldsNoHeaders()

	// ---------------------------------------------------------------------
	// handleSourceRequest and getHeaders
	// ---------------------------------------------------------------------

	/**
	 * A graphql endpoint refuses an unreadable operation before any source is looked up or called.
	 *
	 * @return void
	 */
	public function testAGraphqlEndpointRefusesABadOperationBeforeTheSource(): void {
		$objects = $this->createMock(ORObjectService::class);
		$objects->expects($this->never())->method('find');
		$calls = $this->createMock(CallService::class);
		$calls->expects($this->never())->method('call');
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('no session'));

		$service = $this->service(['orObjectService' => $objects, 'callService' => $calls, 'containerInterface' => $container], 'not json');

		$request = $this->createMock(IRequest::class);
		$request->method('getMethod')->willReturn('POST');
		$request->method('getParams')->willReturn([]);
		$request->method('getHeader')->willReturn('application/json');

		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['targetType' => 'graphql', 'targetId' => 'src-gql'], 'ep-gql');
		$response = $this->call($service, 'handleSourceRequest', [$endpoint, $request, '']);

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(400, $response->getStatus());
	}//end testAGraphqlEndpointRefusesABadOperationBeforeTheSource()

	/**
	 * Only HTTP_ entries become headers, and the proxy headers are dropped unless asked for.
	 *
	 * @return void
	 */
	public function testProxyHeadersAreDroppedUnlessAskedFor(): void {
		$server = [
			'HTTP_ACCEPT' => 'application/json',
			'HTTP_X_FORWARDED_FOR' => '203.0.113.1',
			'HTTP_X_FORWARDED_PROTO' => 'https',
			'HTTP_X_REAL_IP' => '203.0.113.2',
			'HTTP_X_ORIGINAL_URI' => '/secret',
			'SERVER_NAME' => 'nc.example',
		];
		$service = $this->service();

		$this->assertSame(['accept' => 'application/json'], $this->call($service, 'getHeaders', [$server, false]));
		$this->assertSame(
			[
				'accept' => 'application/json',
				'x_forwarded_for' => '203.0.113.1',
				'x_forwarded_proto' => 'https',
				'x_real_ip' => '203.0.113.2',
				'x_original_uri' => '/secret',
			],
			$this->call($service, 'getHeaders', [$server, true])
		);
	}//end testProxyHeadersAreDroppedUnlessAskedFor()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * A request body PHP cannot read is the empty body.
	 *
	 * @return void
	 */
	public function testAnUnreadableRequestBodyIsEmpty(): void {
		$service = (new \ReflectionClass(EndpointService::class))->newInstanceWithoutConstructor();
		$read = new \ReflectionMethod(EndpointService::class, 'getRawContent');
		$asked = [];
		FunctionShadow::override('file_get_contents', static function (array $args) use (&$asked): bool {
			$asked[] = ($args['filename'] ?? $args[0]);
			return false;
		});

		$this->assertSame('', $read->invoke($service));
		$this->assertSame(['php://input'], $asked);
	}//end testAnUnreadableRequestBodyIsEmpty()
}//end class
