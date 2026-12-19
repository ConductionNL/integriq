<?php

/**
 * Call service dispatcher test: the endpoint of a replayed record (iq-f4).
 *
 * A stored call record keeps `url` and `method`, not `endpoint`, so the
 * dispatcher must turn the stored URL back into an endpoint under the source,
 * and refuse a URL it cannot trust.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/outbound-call-log/spec.md#requirement-captured-bodies-age-out-and-the-record-stays-req-ocd-009
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound;

use OCA\Integriq\Outbound\Call\CallDispatchException;
use OCA\Integriq\Outbound\Call\CallServiceDispatcher;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CallServiceDispatcherTest extends TestCase {

	/**
	 * The endpoints the engine was asked to call.
	 *
	 * @var array<int,string>
	 */
	private array $endpoints = [];

	/**
	 * Build the dispatcher over a source at `https://zaken.example.nl/api`.
	 *
	 * @return CallServiceDispatcher
	 */
	private function dispatcher(): CallServiceDispatcher {
		$this->endpoints = [];
		$objects = $this->getMockBuilder(ORObjectService::class)->disableOriginalConstructor()->getMock();
		$objects->method('find')->willReturn(
			ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://zaken.example.nl/api/'], 'source-1')
		);

		$callService = $this->getMockBuilder(CallService::class)->disableOriginalConstructor()->getMock();
		$callService->method('call')->willReturnCallback(
			function (...$args) {
				$this->endpoints[] = (string)($args['endpoint'] ?? $args[1]);
				return ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => 200, 'statusMessage' => 'OK', 'response' => ['body' => 'ok']], 'log-1');
			}
		);

		return new CallServiceDispatcher($callService, $objects);
	}//end dispatcher()

	/**
	 * An `endpoint` is used as it is; a stored `url` under the source's address becomes its endpoint.
	 *
	 * @return void
	 */
	public function testAStoredUrlUnderTheSourceBecomesTheEndpoint(): void {
		$dispatcher = $this->dispatcher();

		$dispatcher->dispatch('source-1', ['method' => 'GET', 'endpoint' => '/zaken']);
		$dispatcher->dispatch('source-1', ['method' => 'GET', 'url' => 'https://zaken.example.nl/api/zaken/1?x=2']);
		$dispatcher->dispatch('source-1', ['method' => 'GET', 'url' => 'https://zaken.example.nl/api/zaken/a.b?back=../x']);

		$this->assertSame(['/zaken', '/zaken/1?x=2', '/zaken/a.b?back=../x'], $this->endpoints, 'dots inside a name or in the query are fine');
	}//end testAStoredUrlUnderTheSourceBecomesTheEndpoint()

	/**
	 * A URL outside the source's address, one cut inside a path segment, or one with a redacted part is refused.
	 *
	 * @return void
	 */
	public function testAUrlItCannotTrustIsRefused(): void {
		$dispatcher = $this->dispatcher();

		$urls = [
			'https://other.example.nl/api/zaken',
			'https://zaken.example.nl/apiary/zaken',
			'https://zaken.example.nl/api/zaken?key=***REDACTED***',
			'https://zaken.example.nl/api/../admin',
			'https://zaken.example.nl/api/zaken/./1',
			'https://zaken.example.nl/api/%2e%2e/admin',
			'https://zaken.example.nl/api/%2E%2E%2Fadmin',
			'https://zaken.example.nl/api/zaken/..',
			'https://zaken.example.nl/api/%252e%252e/admin',
		];
		foreach ($urls as $url) {
			try {
				$dispatcher->dispatch('source-1', ['method' => 'GET', 'url' => $url]);
				$this->fail('Expected a refusal for ' . $url);
			} catch (CallDispatchException $exception) {
				$this->assertStringContainsString('cannot be replayed', $exception->getMessage());
			}
		}

		$this->assertSame([], $this->endpoints, 'nothing was called');
	}//end testAUrlItCannotTrustIsRefused()
	/**
	 * Headers, query and body reach the engine; a scalar response is the body; no headers is an empty list.
	 *
	 * @return void
	 */
	public function testTheRequestPartsReachTheEngineAndAScalarResponseIsTheBody(): void {
		$objects = $this->getMockBuilder(ORObjectService::class)->disableOriginalConstructor()->getMock();
		$objects->method('find')->willReturn(
			ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://zaken.example.nl/api/'], 'source-1')
		);
		$seen = [];
		$callService = $this->getMockBuilder(CallService::class)->disableOriginalConstructor()->getMock();
		$callService->method('call')->willReturnCallback(
			function (...$args) use (&$seen) {
				$seen = $args;
				return ObjectServiceMockBuilder::objectEntity($this, ['response' => 'plain text', 'statusMessage' => 'Accepted'], 'log-2');
			}
		);

		$result = (new CallServiceDispatcher($callService, $objects))->dispatch(
			'source-1',
			['method' => 'put', 'endpoint' => '/zaken', 'headers' => ['X-A' => '1'], 'query' => ['q' => 'z'], 'body' => '{}']
		);

		$this->assertSame('PUT', $seen[2]);
		$this->assertSame(['headers' => ['X-A' => '1'], 'query' => ['q' => 'z'], 'body' => '{}'], $seen[3]);
		$this->assertSame('plain text', $result['body']);
		$this->assertSame([], $result['headers']);
		$this->assertSame(0, $result['statusCode']);
		$this->assertSame('Accepted', $result['detail']);
	}//end testTheRequestPartsReachTheEngineAndAScalarResponseIsTheBody()

	/**
	 * A parsed JSON body (as the screen and a stored record send it) reaches the engine as a JSON
	 * string with a JSON content type; a content type the request names is kept.
	 *
	 * @return void
	 */
	public function testAnArrayBodyIsSentAsJson(): void {
		$objects = $this->getMockBuilder(ORObjectService::class)->disableOriginalConstructor()->getMock();
		$objects->method('find')->willReturn(
			ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://zaken.example.nl/api/'], 'source-1')
		);
		$seen = [];
		$callService = $this->getMockBuilder(CallService::class)->disableOriginalConstructor()->getMock();
		$callService->method('call')->willReturnCallback(
			function (...$args) use (&$seen) {
				$seen[] = $args[3];
				return ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => 201], 'log-3');
			}
		);
		$dispatcher = new CallServiceDispatcher($callService, $objects);

		$dispatcher->dispatch('source-1', ['endpoint' => '/zaken', 'body' => ['kanaal' => 'zaken/1', 'naam' => 'é']]);
		$dispatcher->dispatch(
			'source-1',
			['endpoint' => '/zaken', 'headers' => ['content-type' => 'application/merge-patch+json'], 'body' => ['a' => 1]]
		);

		$this->assertSame('{"kanaal":"zaken/1","naam":"é"}', $seen[0]['body']);
		$this->assertSame(['Content-Type' => 'application/json'], $seen[0]['headers']);
		$this->assertSame('{"a":1}', $seen[1]['body']);
		$this->assertSame(['content-type' => 'application/merge-patch+json'], $seen[1]['headers']);

		$dispatcher->dispatch('source-1', ['endpoint' => '/zaken', 'headers' => 'not-a-list', 'body' => ['b' => 2]]);
		$this->assertSame('{"b":2}', $seen[2]['body']);
		$this->assertSame(['Content-Type' => 'application/json'], $seen[2]['headers'], 'unusable headers are replaced');
	}//end testAnArrayBodyIsSentAsJson()

	/**
	 * An unknown source, and a lookup that finds nothing, are refused before any call.
	 *
	 * @return void
	 */
	public function testAnUnknownSourceIsRefused(): void {
		$callService = $this->getMockBuilder(CallService::class)->disableOriginalConstructor()->getMock();
		$callService->expects($this->never())->method('call');
		$objects = $this->getMockBuilder(ORObjectService::class)->disableOriginalConstructor()->getMock();
		$objects->method('find')->willReturnOnConsecutiveCalls(
			$this->throwException(new DoesNotExistException('gone')),
			null
		);
		$dispatcher = new CallServiceDispatcher($callService, $objects);

		foreach (['missing-1', 'missing-2'] as $target) {
			try {
				$dispatcher->dispatch($target, ['endpoint' => '/x']);
				$this->fail('Expected a refusal for ' . $target);
			} catch (CallDispatchException $exception) {
				$this->assertSame('No source "' . $target . '" to call.', $exception->getMessage());
			}
		}
	}//end testAnUnknownSourceIsRefused()

	/**
	 * An engine that throws is reported as a call that could not be made.
	 *
	 * @return void
	 */
	public function testAnEngineErrorIsADispatchError(): void {
		$objects = $this->getMockBuilder(ORObjectService::class)->disableOriginalConstructor()->getMock();
		$objects->method('find')->willReturn(
			ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://zaken.example.nl/api/'], 'source-1')
		);
		$callService = $this->getMockBuilder(CallService::class)->disableOriginalConstructor()->getMock();
		$callService->method('call')->willThrowException(new RuntimeException('boom'));

		$this->expectException(CallDispatchException::class);
		$this->expectExceptionMessage('The call could not be made: boom');
		(new CallServiceDispatcher($callService, $objects))->dispatch('source-1', ['endpoint' => '/x']);
	}//end testAnEngineErrorIsADispatchError()
}//end class
