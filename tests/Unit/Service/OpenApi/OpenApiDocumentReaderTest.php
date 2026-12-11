<?php

/**
 * Unit tests for OpenApiDocumentReader: text decodes through the normaliser;
 * a URL is checked by the egress guard, fetched without redirects, and refused
 * on a failed fetch, a non-2xx answer or an oversized body.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OpenApi
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-25-gateway-openapi-import-and-publish/specs/openapi-import-and-publish/spec.md#requirement-an-openapi-document-is-imported-as-a-source-and-endpoints-req-oapi-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OpenApi;

use InvalidArgumentException;
use OCA\Integriq\Exception\EgressRefusedException;
use OCA\Integriq\Service\OpenApi\OpenApiDocumentNormaliser;
use OCA\Integriq\Service\OpenApi\OpenApiDocumentReader;
use OCA\Integriq\Service\Security\EgressGuardInterface;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for reading a vendor document from text or a URL.
 */
#[CoversClass(OpenApiDocumentReader::class)]
#[UsesClass(OpenApiDocumentNormaliser::class)]
class OpenApiDocumentReaderTest extends TestCase {

	private const URL = 'https://vendor.example/openapi.json';

	/**
	 * The egress guard.
	 *
	 * @var EgressGuardInterface&MockObject
	 */
	private EgressGuardInterface $guard;

	/**
	 * The HTTP client.
	 *
	 * @var IClient&MockObject
	 */
	private IClient $client;

	/**
	 * Set up the guard and the client.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->guard  = $this->createMock(EgressGuardInterface::class);
		$this->client = $this->createMock(IClient::class);
	}//end setUp()

	/**
	 * The reader over the mocked guard and client and a real normaliser.
	 *
	 * @return OpenApiDocumentReader The reader.
	 */
	private function reader(): OpenApiDocumentReader {
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($this->client);

		return new OpenApiDocumentReader(egressGuard: $this->guard, clientService: $clients, normaliser: new OpenApiDocumentNormaliser());
	}//end reader()

	/**
	 * A response with a status and a body.
	 *
	 * @param int    $status The HTTP status.
	 * @param string $body   The body.
	 *
	 * @return IResponse The response.
	 */
	private function response(int $status, string $body): IResponse {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);

		return $response;
	}//end response()

	/**
	 * Text decodes as JSON or YAML; anything else is refused.
	 *
	 * @return void
	 */
	public function testTextDecodes(): void {
		$reader = $this->reader();

		$this->assertSame(['openapi' => '3.0.3'], $reader->decode(text: '{"openapi":"3.0.3"}'));
		$this->assertSame(['openapi' => '3.1.0', 'info' => ['title' => 'Y']], $reader->decode(text: "openapi: 3.1.0\ninfo:\n  title: Y\n"));

		$this->expectException(InvalidArgumentException::class);
		$reader->decode(text: '"just a string"');
	}//end testTextDecodes()

	/**
	 * A URL is checked, then fetched without redirects, and its body decoded.
	 *
	 * @return void
	 */
	public function testAUrlIsGuardedAndFetchedWithoutRedirects(): void {
		$this->guard->expects($this->once())->method('assertAllowed')->with(self::URL);
		$this->client->expects($this->once())->method('get')
			->with(
				self::URL,
				$this->callback(
					static fn (array $options): bool => $options['allow_redirects'] === false
						&& $options['http_errors'] === false
						&& $options['timeout'] === 30
						&& str_contains($options['headers']['Accept'], 'application/yaml') === true
				)
			)
			->willReturn($this->response(status: 200, body: '{"swagger":"2.0"}'));

		$this->assertSame(['swagger' => '2.0'], $this->reader()->fetch(url: self::URL));
	}//end testAUrlIsGuardedAndFetchedWithoutRedirects()

	/**
	 * A URL the guard refuses is never fetched.
	 *
	 * @return void
	 */
	public function testARefusedUrlIsNotFetched(): void {
		$this->guard->method('assertAllowed')->willThrowException(new EgressRefusedException('internal address'));
		$this->client->expects($this->never())->method('get');

		$this->expectException(EgressRefusedException::class);
		$this->reader()->fetch(url: 'https://10.0.0.1/openapi.json');
	}//end testARefusedUrlIsNotFetched()

	/**
	 * A failed fetch is refused with its reason.
	 *
	 * @return void
	 */
	public function testAFailedFetchIsRefused(): void {
		$this->client->method('get')->willThrowException(new RuntimeException('connection reset'));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The document could not be fetched: connection reset');
		$this->reader()->fetch(url: self::URL);
	}//end testAFailedFetchIsRefused()

	/**
	 * A non-2xx answer is refused with its status, on either side of the range.
	 *
	 * @return void
	 */
	public function testANonSuccessAnswerIsRefused(): void {
		foreach ([199, 300, 404] as $status) {
			$this->client = $this->createMock(IClient::class);
			$this->client->method('get')->willReturn($this->response(status: $status, body: '{"openapi":"3.0.3"}'));
			try {
				$this->reader()->fetch(url: self::URL);
				$this->fail('HTTP '.$status.' was accepted.');
			} catch (InvalidArgumentException $exception) {
				$this->assertSame('The document URL answered HTTP '.$status.'.', $exception->getMessage());
			}
		}

		$this->client = $this->createMock(IClient::class);
		$this->client->method('get')->willReturn($this->response(status: 299, body: '{"openapi":"3.0.3"}'));
		$this->assertSame(['openapi' => '3.0.3'], $this->reader()->fetch(url: self::URL));
	}//end testANonSuccessAnswerIsRefused()

	/**
	 * A body over the limit is refused; one at the limit is decoded.
	 *
	 * @return void
	 */
	public function testAnOversizedDocumentIsRefused(): void {
		$atLimit = '{"openapi":"3.0.3","x":"'.str_repeat('a', (OpenApiDocumentReader::MAX_DOCUMENT_BYTES - 26)).'"}';
		$this->assertSame(OpenApiDocumentReader::MAX_DOCUMENT_BYTES, strlen($atLimit));
		$this->client->method('get')->willReturnOnConsecutiveCalls(
			$this->response(status: 200, body: $atLimit),
			$this->response(status: 200, body: $atLimit.' ')
		);
		$reader = $this->reader();

		$this->assertSame('3.0.3', $reader->fetch(url: self::URL)['openapi']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('larger than '.OpenApiDocumentReader::MAX_DOCUMENT_BYTES.' bytes');
		$reader->fetch(url: self::URL);
	}//end testAnOversizedDocumentIsRefused()
}//end class
