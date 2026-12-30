<?php

/**
 * Characterisation tests for EndpointsController::handlePath().
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\EndpointsController;
use OCA\Integriq\Controller\XMLResponse;
use OCA\Integriq\Http\ProblemResponse;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridge;
use OCA\Integriq\Service\EndpointCacheService;
use OCA\Integriq\Service\EndpointCorsPolicy;
use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\Format\ArrayToXml;
use OCA\Integriq\Service\ObjectService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Pins handlePath(): which endpoint answers, the 404 and 409 answers, the
 * route through EndpointService, the XML conversion and the CORS headers.
 */
class EndpointsControllerHandlePathTest extends TestCase {

	/**
	 * Every call made, in order.
	 *
	 * @var list<string>
	 */
	private array $calls = [];

	/**
	 * Build the controller.
	 *
	 * @param mixed    $found  What the cache answers: an endpoint, null or an exception.
	 * @param string   $accept The Accept header.
	 * @param Response $served What EndpointService answers.
	 *
	 * @return EndpointsController
	 */
	private function controller(mixed $found, string $accept, Response $served, string $method = 'PATCH'): EndpointsController {
		$request = $this->createMock(IRequest::class);
		$request->method('getMethod')->willReturn($method);
		$request->method('getId')->willReturn('req-7');
		$request->method('getHeader')->willReturnCallback(static fn (string $name): string => ($name === 'Accept' ? $accept : ''));
		$cache = $this->createMock(EndpointCacheService::class);
		$cache->method('findByPathRegex')->willReturnCallback(
			function (string $path, string $method) use ($found) {
				$this->calls[] = 'find ' . $path . ' ' . $method;
				if ($found instanceof \Exception) {
					throw $found;
				}

				return $found;
			}
		);
		$endpoints = $this->createMock(EndpointService::class);
		$endpoints->method('handleRequest')->willReturnCallback(
			function ($endpoint, $request, string $path) use ($served): Response {
				$this->calls[] = 'handleRequest ' . $path;
				return $served;
			}
		);
		$bridge = $this->createMock(OpenRegisterCredentialBridge::class);
		$bridge->method('corsAfterController')->willReturnCallback(
			function ($request, Response $response): Response {
				$this->calls[] = 'cors ' . get_class($response);
				$response->addHeader('Access-Control-Allow-Origin', 'echo');
				return $response;
			}
		);
		$policy = $this->createMock(EndpointCorsPolicy::class);
		$policy->method('headersFor')->willReturnCallback(
			static fn (ObjectEntity $endpoint): ?array => ($endpoint->getObject()['cors'] ?? null)
		);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));

		return new EndpointsController('integriq', $request, $endpoints, $bridge, $this->createMock(ObjectService::class), $cache, $this->createMock(LoggerInterface::class), $l, $policy, xmlEncoder: new ArrayToXml());

	}//end controller()

	/**
	 * The headers a response set itself.
	 *
	 * @param Response $response The response.
	 *
	 * @return array<string, mixed>
	 */
	private function rawHeaders(Response $response): array {
		$property = new \ReflectionProperty(Response::class, 'headers');
		$property->setAccessible(true);

		return $property->getValue($response);

	}//end rawHeaders()

	/**
	 * An endpoint.
	 *
	 * @param array $data Its object data.
	 *
	 * @return ObjectEntity
	 */
	private function endpoint(array $data): ObjectEntity {
		$endpoint = new ObjectEntity();
		$endpoint->setObject($data);

		return $endpoint;

	}//end endpoint()

	/**
	 * No match answers 404 naming path and method; a cache failure 409 without the
	 * exception text (ADR-050); both as problem documents with their instance.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-ambiguous-match-returns-409
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-no-matching-endpoint-returns-404
	 */
	public function testNoMatchAndAnAmbiguousMatchAreRefused(): void {
		$missing = $this->controller(null, '', new JSONResponse())->handlePath('a/b');
		$this->assertInstanceOf(expected: ProblemResponse::class, actual: $missing);
		$this->assertSame(expected: 404, actual: $missing->getStatus());
		$this->assertSame(expected: 'No matching endpoint found for path and method: a/b PATCH', actual: $missing->getData()['error']);
		$this->assertSame(expected: 'No matching endpoint found for path and method: a/b PATCH', actual: $missing->getData()['detail']);
		$this->assertSame(expected: 'req-7', actual: $missing->getData()['instance']);
		$this->assertStringEndsWith(suffix: '/not-found', string: $missing->getData()['type']);

		$ambiguous = $this->controller(new RuntimeException('two endpoints match: internal-config-id 42'), '', new JSONResponse())->handlePath('a/b');
		$this->assertSame(expected: 409, actual: $ambiguous->getStatus());
		$this->assertSame(expected: 'The endpoint for this path could not be resolved uniquely', actual: $ambiguous->getData()['error']);
		$this->assertSame(expected: 'The endpoint for this path could not be resolved uniquely', actual: $ambiguous->getData()['detail']);
		$this->assertStringNotContainsString(needle: 'internal-config-id', haystack: (string)json_encode($ambiguous->getData()));
		$this->assertSame(expected: 'req-7', actual: $ambiguous->getData()['instance']);
		$this->assertSame(['find a/b PATCH', 'find a/b PATCH'], $this->calls);

	}//end testNoMatchAndAnAmbiguousMatchAreRefused()

	/**
	 * An unknown ORI resource slug matches no registered endpoint, so the GET
	 * answers the generic 404 and nothing is served.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ori-public-serving/spec.md#scenario-unknown-resource-slug-returns-404
	 */
	public function testAnUnknownOriResourceSlugAnswers404(): void {
		$missing = $this->controller(null, '', new JSONResponse(), 'GET')->handlePath('api/ori/v1/not-a-real-resource');

		$this->assertSame(expected: 404, actual: $missing->getStatus());
		$this->assertSame(expected: 'No matching endpoint found for path and method: api/ori/v1/not-a-real-resource GET', actual: $missing->getData()['error']);
		$this->assertSame(['find api/ori/v1/not-a-real-resource GET'], $this->calls);

	}//end testAnUnknownOriResourceSlugAnswers404()

	/**
	 * A non-simple endpoint is served by EndpointService; its JSON answer is
	 * converted to XML when XML is accepted; CORS then the endpoint's policy.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-single-matching-endpoint-is-routed-with-cors
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-xml-accept-header-converts-the-response
	 */
	public function testTheServedAnswerIsConvertedAndGetsItsHeaders(): void {
		$served = new class(['a' => 1], 201) extends JSONResponse {
			/**
			 * Headers without a running server.
			 *
			 * @return array
			 */
			public function getHeaders(): array {
				return ['X-Served' => 'yes'];
			}
		};
		$endpoint = $this->endpoint(['cors' => ['Access-Control-Allow-Origin' => 'policy', 'X-Policy' => 'p']]);

		$response = $this->controller($endpoint, 'text/html, application/xml;q=0.9', $served)->handlePath('things');

		$this->assertInstanceOf(XMLResponse::class, $response);
		$this->assertSame(201, $response->getStatus());
		$headers = $this->rawHeaders($response);
		$this->assertSame('yes', $headers['X-Served']);
		$this->assertSame('application/xml; charset=utf-8', $headers['Content-Type']);
		$this->assertSame('policy', $headers['Access-Control-Allow-Origin']);
		$this->assertSame('p', $headers['X-Policy']);
		$this->assertSame(['find things PATCH', 'handleRequest things', 'cors ' . XMLResponse::class], $this->calls);

	}//end testTheServedAnswerIsConvertedAndGetsItsHeaders()

	/**
	 * A JSON answer stays JSON without an XML Accept, a non-JSON answer is
	 * never converted, and no policy leaves the echoed origin.
	 *
	 * @return void
	 */
	public function testOtherAnswersAreLeftAsServed(): void {
		$json = new JSONResponse(['a' => 1]);
		$response = $this->controller($this->endpoint([]), 'application/json', $json)->handlePath('p');
		$this->assertSame($json, $response);
		$this->assertSame('echo', $this->rawHeaders($response)['Access-Control-Allow-Origin']);

		$plain = new Response();
		$this->assertSame($plain, $this->controller($this->endpoint([]), 'application/xml', $plain)->handlePath('p'));

	}//end testOtherAnswersAreLeftAsServed()

	/**
	 * A public GET on a plain register/schema endpoint takes the fast path and
	 * never reaches EndpointService; without a targetId it answers 500.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-simple-endpoint-bypasses-the-full-pipeline
	 */
	public function testASimpleEndpointTakesTheFastPath(): void {
		$endpoint = $this->endpoint(['isPublic' => true, 'targetType' => 'register/schema']);

		$response = $this->controller($endpoint, 'application/json', new JSONResponse(), 'GET')->handlePath('things');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Endpoint misconfigured: empty targetId'], $response->getData());
		$this->assertSame(['find things GET', 'cors ' . JSONResponse::class], $this->calls);

	}//end testASimpleEndpointTakesTheFastPath()

	/**
	 * A path naming an `.xml` document is answered as XML without an XML
	 * Accept header; a path that only contains `.xml` is not.
	 *
	 * @return void
	 */
	public function testAnXmlPathIsAnsweredAsXml(): void {
		$feed = new class(['@root' => 'source', 'job' => [['title' => 'Developer']]]) extends JSONResponse {
			/**
			 * Headers without a running server.
			 *
			 * @return array
			 */
			public function getHeaders(): array {
				return [];
			}
		};

		$response = $this->controller($this->endpoint([]), '*/*', $feed)->handlePath('jobfeeds/indeed.XML');

		$this->assertInstanceOf(XMLResponse::class, $response);
		$this->assertSame('application/xml; charset=utf-8', $this->rawHeaders($response)['Content-Type']);
		$this->assertStringContainsString('<source>', $response->render());
		$this->assertStringContainsString('<job>', $response->render());
		$this->assertStringContainsString('<title>Developer</title>', $response->render());

		$json = new JSONResponse(['a' => 1]);
		$this->assertSame($json, $this->controller($this->endpoint([]), '*/*', $json)->handlePath('files.xml/list'));

	}//end testAnXmlPathIsAnsweredAsXml()

}//end class
