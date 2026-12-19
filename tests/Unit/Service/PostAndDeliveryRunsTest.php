<?php

/**
 * Unit tests for MtlsJsonPost, StatusPushRun and DeliveryIngestRun.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Event\DeliveryRequestedEvent;
use OCA\Integriq\Service\DeliveryIngestRun;
use OCA\Integriq\Service\MtlsJsonPost;
use OCA\Integriq\Service\StatusPushRun;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;

/**
 * The mTLS JSON post options, the status push payload and the opt-out refusal of a delivery.
 */
class PostAndDeliveryRunsTest extends TestCase {

	/**
	 * Post through an MtlsJsonPost and return the options the client got.
	 *
	 * @param string|null $certPath The client certificate path.
	 *
	 * @return array<string,mixed> The options.
	 */
	private function postOptions(?string $certPath): array {
		$seen = [];
		$response = $this->createMock(IResponse::class);
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('post')->willReturnCallback(
			static function (string $uri, array $options) use (&$seen, $response): IResponse {
				$seen = ['uri' => $uri] + $options;
				return $response;
			}
		);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$this->assertSame($response, (new MtlsJsonPost(clientService: $service, certPath: $certPath))->post('https://dso.example/status', ['a' => 1]));
		return $seen;

	}//end postOptions()

	public function testAPostWithACertificateSendsIt(): void {
		$this->assertSame(
			['uri' => 'https://dso.example/status', 'json' => ['a' => 1], 'headers' => ['Content-Type' => 'application/json'], 'cert' => '/certs/client.pem'],
			$this->postOptions('/certs/client.pem')
		);

	}//end testAPostWithACertificateSendsIt()

	public function testAPostWithoutACertificateSendsNone(): void {
		$this->assertArrayNotHasKey('cert', $this->postOptions(null));

	}//end testAPostWithoutACertificateSendsNone()

	public function testAStatusPushReadsRequestIdAndStatusFromThePayload(): void {
		$run = new StatusPushRun(uri: 'https://dso.example', payload: ['verzoekId' => 'V-1', 'status' => 'ontvangen']);
		$this->assertSame('V-1', $run->requestId());
		$this->assertSame('ontvangen', $run->dsoStatus());
		$this->assertSame(0, $run->attempt);

	}//end testAStatusPushReadsRequestIdAndStatusFromThePayload()

	public function testADeliveryIsRefusedOnlyWhenTheOptOutDecisionSaysNoSend(): void {
		$run = new DeliveryIngestRun(request: $this->createMock(DeliveryRequestedEvent::class));
		$this->assertFalse($run->isRefused(), 'no opt-out check yet');
		$run->optOut = ['decision' => ['send' => true]];
		$this->assertFalse($run->isRefused());
		$run->optOut = ['decision' => ['send' => false]];
		$this->assertTrue($run->isRefused());
		$run->optOut = ['decision' => ['send' => 'yes']];
		$this->assertTrue($run->isRefused(), 'only a strict true lets it through');

	}//end testADeliveryIsRefusedOnlyWhenTheOptOutDecisionSaysNoSend()
}//end class
