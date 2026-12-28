<?php

/**
 * Unit tests for JsonRpcBody.
 *
 * @category Test
 * @package  OCA\Integriq\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Middleware;

use OCA\Integriq\Middleware\JsonRpcBody;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Middleware\JsonRpcBody::class)]
final class JsonRpcBodyTest extends TestCase {

	/**
	 * Only a body declaring jsonrpc 2.0 exactly is a JSON-RPC message.
	 *
	 * @return void
	 */
	public function testOnlyAJsonRpcTwoBodyMatches(): void {
		$body = new JsonRpcBody();

		$this->assertTrue($body->matches(['jsonrpc' => '2.0', 'error' => ['code' => -32000]]));
		$this->assertFalse($body->matches(['jsonrpc' => '1.0']));
		$this->assertFalse($body->matches(['jsonrpc' => 2.0]));
		$this->assertFalse($body->matches(['type' => 'about:blank', 'status' => 429]));

	}//end testOnlyAJsonRpcTwoBodyMatches()
}//end class
