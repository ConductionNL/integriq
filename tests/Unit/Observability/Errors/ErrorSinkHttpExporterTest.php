<?php

/**
 * Unit tests for ErrorSinkHttpExporter: the shared HTTP post and JSON encoding of the error-sink exporters.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Observability\Errors
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Observability\Errors;

use OCA\Integriq\Observability\Errors\ErrorSinkHttpExporter;
use OCA\Integriq\Observability\Errors\ErrorSinkSettings;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The post options, the status check and the transport failure.
 */
class ErrorSinkHttpExporterTest extends TestCase {

	/**
	 * Options of the last post.
	 *
	 * @var array<string,mixed>
	 */
	private array $options = [];

	/**
	 * An exporter over a client that answers $status or throws $error.
	 *
	 * @param int             $status     The status the client answers.
	 * @param bool            $allowLocal Whether local addresses are allowed.
	 * @param \Throwable|null $error      What the client throws instead.
	 *
	 * @return ErrorSinkHttpExporter An exporter whose export() posts the event's JSON.
	 */
	private function exporter(int $status=200, bool $allowLocal=false, ?\Throwable $error=null): ErrorSinkHttpExporter {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(
			function (string $url, array $options) use ($response, $error): IResponse {
				$this->assertSame('https://sink.example/api', $url);
				$this->options = $options;
				if ($error !== null) {
					throw $error;
				}

				return $response;
			}
		);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$settings = $this->createMock(ErrorSinkSettings::class);
		$settings->method('allowLocal')->willReturn($allowLocal);

		return new class($service, $settings) extends ErrorSinkHttpExporter {

			public function body(array $event): string {
				return $this->json($event);
			}

			public function export(array $event): void {
				$this->post('https://sink.example/api', $this->body($event), ['Content-Type' => 'application/json']);
			}
		};

	}//end exporter()

	public function testASuccessfulPostSendsBodyHeadersAndTimeout(): void {
		$this->exporter()->export(['message' => 'boom', 'url' => 'https://a/b']);
		$this->assertSame('{"message":"boom","url":"https://a/b"}', $this->options['body']);
		$this->assertSame(['Content-Type' => 'application/json'], $this->options['headers']);
		$this->assertSame(3, $this->options['timeout']);
		$this->assertArrayNotHasKey('nextcloud', $this->options);

	}//end testASuccessfulPostSendsBodyHeadersAndTimeout()

	public function testLocalAddressesAreAllowedOnlyWhenSet(): void {
		$this->exporter(allowLocal: true)->export([]);
		$this->assertSame(['allow_local_address' => true], $this->options['nextcloud']);

	}//end testLocalAddressesAreAllowedOnlyWhenSet()

	public function testANonTwoHundredAnswerIsAnError(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('The error service answered 500.');
		$this->exporter(status: 500)->export([]);

	}//end testANonTwoHundredAnswerIsAnError()

	public function testARedirectIsAnError(): void {
		$this->expectExceptionMessage('The error service answered 302.');
		$this->exporter(status: 302)->export([]);

	}//end testARedirectIsAnError()

	public function testAnUnreachableServiceIsWrapped(): void {
		$cause = new \Exception('connection refused');
		try {
			$this->exporter(error: $cause)->export([]);
			$this->fail('Expected RuntimeException');
		} catch (RuntimeException $e) {
			$this->assertSame('The error service could not be reached: connection refused', $e->getMessage());
			$this->assertSame($cause, $e->getPrevious());
		}

	}//end testAnUnreachableServiceIsWrapped()

	public function testInvalidUtf8IsSubstitutedNotFatal(): void {
		$body = $this->exporter()->body(['m' => "bad \xB1 byte"]);
		$this->assertStringContainsString('bad', $body);
		$this->assertNotFalse(json_decode($body, true));

	}//end testInvalidUtf8IsSubstitutedNotFatal()
}//end class
