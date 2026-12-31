<?php

/**
 * Unit tests for McpProxyResponse.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Endpoint
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Endpoint;

use OCA\Integriq\Service\Endpoint\McpProxyResponse;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * The proxy response hands the output to its relay and defaults to a bad gateway.
 *
 * @spec openspec/changes/archive/2026-11-25-gateway-mcp-proxy/specs/endpoint-runtime/spec.md#requirement-an-outside-mcp-server-is-published-as-a-gateway-endpoint-req-mcpx-001
 */
final class McpProxyResponseTest extends TestCase {

	/**
	 * The relay receives the very output the framework passes in.
	 *
	 * @return void
	 */
	public function testCallbackPassesTheOutputToTheRelay(): void {
		$output   = $this->createStub(type: IOutput::class);
		$received = null;
		$response = new McpProxyResponse(relay: function (IOutput $given) use (&$received): void {
			$received = $given;
		});

		$response->callback(output: $output);

		$this->assertSame(expected: $output, actual: $received);
	}//end testCallbackPassesTheOutputToTheRelay()

	/**
	 * Until the relay sets a status the response is a bad gateway.
	 *
	 * @return void
	 */
	public function testDefaultStatusIsBadGateway(): void {
		$response = new McpProxyResponse(relay: static function (IOutput $output): void {
		});

		$this->assertSame(expected: Http::STATUS_BAD_GATEWAY, actual: $response->getStatus());
	}//end testDefaultStatusIsBadGateway()
}//end class
