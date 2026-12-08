<?php

/**
 * Unit tests for GraphqlHttpRequest.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Endpoint
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Endpoint;

use OCA\Integriq\Service\Endpoint\GraphqlHttpRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The GraphQL HTTP request carries what it was built with.
 */
#[CoversClass(GraphqlHttpRequest::class)]
final class GraphqlHttpRequestTest extends TestCase {

	/**
	 * Every member keeps its constructor value.
	 *
	 * @return void
	 */
	public function testKeepsMembers(): void {
		$request = new GraphqlHttpRequest(
			method: 'POST',
			parameters: ['query' => '{ a }'],
			rawBody: '{"query":"{ a }"}',
			contentType: 'application/json',
		);

		$this->assertSame('POST', $request->method);
		$this->assertSame(['query' => '{ a }'], $request->parameters);
		$this->assertSame('{"query":"{ a }"}', $request->rawBody);
		$this->assertSame('application/json', $request->contentType);
	}//end testKeepsMembers()
}//end class
