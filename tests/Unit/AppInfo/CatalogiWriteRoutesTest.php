<?php

/**
 * Every write verb on the Catalogi facade reaches the 405 answer.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\AppInfo
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/zgw-catalogi-facade/spec.md#requirement-integriq-serves-catalogussen-and-informatieobjecttypen-read-only-req-zcs-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\AppInfo;

use PHPUnit\Framework\TestCase;

/**
 * POST, PUT, PATCH and DELETE on both catalogi resources route to CatalogiApiController::write.
 */
class CatalogiWriteRoutesTest extends TestCase {

	/**
	 * The catalogi routes of appinfo/routes.php.
	 *
	 * @return array<int, array<string, mixed>> The routes under /catalogi/api/v1.
	 */
	private function catalogiRoutes(): array {
		$routes = include dirname(__DIR__, 3) . '/appinfo/routes.php';
		$this->assertIsArray(actual: $routes);

		$found = [];
		foreach ($routes as $group) {
			foreach ($group as $route) {
				if (str_starts_with((string)($route['url'] ?? ''), '/catalogi/api/v1/') === true) {
					$found[] = $route;
				}
			}
		}

		return $found;
	}//end catalogiRoutes()

	/**
	 * Each write verb on each resource, item and collection alike, has a route, and it is the 405 one.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/zgw-catalogi-facade/spec.md#scenario-a-write-is-refused
	 */
	public function testEveryWriteVerbRoutesToTheReadOnlyAnswer(): void {
		$routes = $this->catalogiRoutes();

		foreach ($routes as $route) {
			if (($route['verb'] ?? 'GET') !== 'GET') {
				$this->assertSame(
					expected: 'catalogiApi#write',
					actual: $route['name'],
					message: ($route['verb'] ?? '') . ' ' . $route['url'] . ' must answer 405 through catalogiApi#write.'
				);
			}
		}

		$expected = ['POST' => '/catalogi/api/v1/{resource}'];
		foreach (['PUT', 'PATCH', 'DELETE'] as $verb) {
			$expected[$verb] = '/catalogi/api/v1/{resource}/{uuid}';
		}

		foreach ($expected as $verb => $url) {
			$matches = array_values(
				array_filter(
					$routes,
					static fn (array $route): bool => ($route['verb'] ?? '') === $verb && $route['url'] === $url
				)
			);
			$this->assertCount(expectedCount: 1, haystack: $matches, message: "No $verb $url route on the catalogi facade.");
			foreach (['catalogussen', 'informatieobjecttypen'] as $resource) {
				$this->assertMatchesRegularExpression(
					pattern: '#^(' . $matches[0]['requirements']['resource'] . ')$#',
					string: $resource,
					message: "$verb on $resource does not reach the 405 answer."
				);
			}
		}

	}//end testEveryWriteVerbRoutesToTheReadOnlyAnswer()
}//end class
