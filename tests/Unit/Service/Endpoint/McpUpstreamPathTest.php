<?php

/**
 * How an MCP endpoint's sub-path is joined to its upstream location.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Endpoint;

use OCA\Integriq\Service\Endpoint\McpUpstreamPath;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The path is appended with exactly one slash between location and path.
 */
#[CoversClass(McpUpstreamPath::class)]
final class McpUpstreamPathTest extends TestCase {

	/**
	 * Location, path, expected suffix.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function cases(): array {
		return [
			'empty path stays empty'           => ['https://mcp.example/api', '', ''],
			'a query string is kept verbatim'  => ['https://mcp.example/api', '?x=1', '?x=1'],
			'trailing-slash location'          => ['https://mcp.example/api/', '/tools', 'tools'],
			'location without trailing slash'  => ['https://mcp.example/api', 'tools', '/tools'],
			'leading slashes collapse to one'  => ['https://mcp.example/api', '//tools', '/tools'],
		];
	}//end cases()

	/**
	 * Each case joins as expected.
	 *
	 * @param string $location The upstream location.
	 * @param string $path     The sub-path.
	 * @param string $expected The suffix.
	 *
	 * @return void
	 */
	#[DataProvider('cases')]
	public function testJoinsThePath(string $location, string $path, string $expected): void {
		$this->assertSame($expected, (new McpUpstreamPath())->under($location, $path));
	}//end testJoinsThePath()
}//end class
