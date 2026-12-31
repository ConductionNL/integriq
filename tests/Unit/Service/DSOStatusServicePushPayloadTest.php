<?php

/**
 * Tests for what a status push to DSO-LV carries.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\DSOStatusService;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The request a status push makes: where it goes and what the body says.
 *
 * @spec openspec/specs/dso-omgevingsloket/spec.md
 */
class DSOStatusServicePushPayloadTest extends TestCase {

	/**
	 * Push one status and return what the client was asked to post.
	 *
	 * @param string $caseStatus The internal zaak status.
	 *
	 * @return array{uri: string, options: array<string, mixed>, pushed: bool}
	 */
	private function push(string $caseStatus): array {
		$sent = [];
		$response = $this->createMock(originalClassName: IResponse::class);
		$response->method('getStatusCode')->willReturn(201);
		$client = $this->createMock(originalClassName: IClient::class);
		$client->method('post')->willReturnCallback(
			function (string $uri, array $options) use (&$sent, $response): IResponse {
				$sent[] = ['uri' => $uri, 'options' => $options];
				return $response;
			}
		);
		$clientService = $this->createMock(originalClassName: IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$service = new DSOStatusService(logger: $this->createMock(originalClassName: LoggerInterface::class), clientService: $clientService);
		$pushed = $service->pushStatusToDSO(requestId: 'dso-77', caseStatus: $caseStatus, dsoApiUrl: 'https://dso.example/api');

		$this->assertCount(expectedCount: 1, haystack: $sent, message: 'an accepted push is posted once');

		return ['uri' => $sent[0]['uri'], 'options' => $sent[0]['options'], 'pushed' => $pushed];
	}//end push()

	/**
	 * A zaak that is buiten behandeling gesteld is pushed as the DSO status "buiten behandeling".
	 *
	 * @return void
	 */
	public function testABuitenBehandelingZaakIsPushedAsThatStatusToTheStatusEndpoint(): void {
		$result = $this->push(caseStatus: 'buiten_behandeling');

		$this->assertTrue(condition: $result['pushed']);
		$this->assertSame(expected: 'https://dso.example/api/statussen', actual: $result['uri']);
		$this->assertSame(expected: 'dso-77', actual: $result['options']['json']['verzoekId']);
		$this->assertSame(expected: 'buiten behandeling', actual: $result['options']['json']['status']);
		$this->assertSame(expected: ['Content-Type' => 'application/json'], actual: $result['options']['headers']);
	}//end testABuitenBehandelingZaakIsPushedAsThatStatusToTheStatusEndpoint()

	/**
	 * A zaak with no mapped status is pushed as "onbekend", not dropped.
	 *
	 * @return void
	 */
	public function testAnUnmappedStatusIsPushedAsOnbekend(): void {
		$result = $this->push(caseStatus: 'something_else');

		$this->assertSame(expected: 'onbekend', actual: $result['options']['json']['status']);
	}//end testAnUnmappedStatusIsPushedAsOnbekend()
}//end class
