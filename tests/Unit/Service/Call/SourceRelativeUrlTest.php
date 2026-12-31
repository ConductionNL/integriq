<?php

/**
 * SourceRelativeUrl: a link a source returns becomes an endpoint relative to the source location.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-synchronizations-page-by-body-token-and-by-link-header-req-src-page
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Call;

use OCA\Integriq\Service\Call\SourceRelativeUrl;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Service\Call\SourceRelativeUrl::class)]
class SourceRelativeUrlTest extends TestCase {

	private const LOCATION = 'https://api.example.org/4';

	/**
	 * The links a source returns and the endpoint each becomes.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string|null}>
	 */
	public static function links(): array {
		return [
			'absolute under the location' => ['https://api.example.org/4/items?offset=50', self::LOCATION, '/items?offset=50'],
			'host casing and default port' => ['HTTPS://API.example.org:443/4/items', self::LOCATION, '/items'],
			'host-relative with the version path' => ['/4/items?offset=50', self::LOCATION, '/items?offset=50'],
			'already relative to the location' => ['/items?offset=50', self::LOCATION, '/items?offset=50'],
			'location with a trailing slash' => ['https://api.example.org/4/items', self::LOCATION . '/', '/items'],
			'bare relative path' => ['items?page=2', self::LOCATION, '/items?page=2'],
			'protocol-relative' => ['//api.example.org/4/items', self::LOCATION, '/items'],
			'another host' => ['https://evil.example.com/4/items', self::LOCATION, null],
			'another scheme' => ['http://api.example.org/4/items', self::LOCATION, null],
			'another port' => ['https://api.example.org:8443/4/items', self::LOCATION, null],
			'outside the location path' => ['https://api.example.org/5/items', self::LOCATION, null],
			'location without a path' => ['https://api.example.org/repos?page=2', 'https://api.example.org', '/repos?page=2'],
			'empty link' => ['', self::LOCATION, null],
		];
	}//end links()

	/**
	 * Each link resolves to its endpoint, or to null when the location cannot reach it.
	 *
	 *
	 * @param string      $link     The link.
	 * @param string      $location The source location.
	 * @param string|null $expected The endpoint.
	 *
	 * @return void
	 */
	#[DataProvider('links')]
	public function testTheLinkBecomesAnEndpointRelativeToTheLocation(string $link, string $location, ?string $expected): void {
		$this->assertSame($expected, SourceRelativeUrl::endpoint(link: $link, location: $location));
	}//end testTheLinkBecomesAnEndpointRelativeToTheLocation()

	/**
	 * Joined onto the location, the version path appears once.
	 *
	 * @return void
	 */
	public function testTheVersionPathIsNotRepeated(): void {
		$endpoint = SourceRelativeUrl::endpoint(link: '/4/worklogs?offset=50', location: self::LOCATION);

		$this->assertSame('https://api.example.org/4/worklogs?offset=50', self::LOCATION . $endpoint);
	}//end testTheVersionPathIsNotRepeated()
}//end class
