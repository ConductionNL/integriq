<?php
/**
 * The retired DSO case-handoff endpoint has no route and no controller action.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\AppInfo
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/dso-omgevingsloket/spec.md#requirement-no-case-handoff-from-a-dso-verzoek-req-dso-021
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\AppInfo;

use OCA\Integriq\Controller\DSOController;
use PHPUnit\Framework\TestCase;

/**
 * A POST to /api/dso/verzoeken/{id}/handoff matches no route, so no zaak can be made from it.
 */
class DsoHandoffRouteRetiredTest extends TestCase {

	/**
	 * Every route of appinfo/routes.php, across its groups.
	 *
	 * @return array<int, array<string, mixed>> The routes.
	 */
	private function routes(): array {
		$groups = include dirname(__DIR__, 3) . '/appinfo/routes.php';
		$this->assertIsArray(actual: $groups);
		$all = [];
		foreach ($groups as $group) {
			foreach ($group as $route) {
				$all[] = $route;
			}
		}

		return $all;
	}//end routes()

	/**
	 * Whether a route's URL template matches a concrete path.
	 *
	 * @param array<string, mixed> $route The route.
	 * @param string               $path  The concrete path.
	 *
	 * @return bool True when the template matches.
	 */
	private function routeMatches(array $route, string $path): bool {
		$requirements = (array)($route['requirements'] ?? []);
		$pattern = preg_replace_callback(
			pattern: '/\\\\\{([A-Za-z0-9_]+)\\\\\}/',
			callback: static fn (array $m): string => '(' . ($requirements[$m[1]] ?? '[^/]+') . ')',
			subject: preg_quote(str: (string)($route['url'] ?? ''), delimiter: '#')
		);

		return preg_match(pattern: '#^' . $pattern . '$#', subject: $path) === 1;
	}//end routeMatches()

	/**
	 * Scenario: The retired handoff endpoint is called.
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#requirement-no-case-handoff-from-a-dso-verzoek-req-dso-021
	 *
	 * @return void
	 */
	public function testTheRetiredHandoffEndpointIsCalled(): void {
		$path = '/api/dso/verzoeken/3f2c1a9e-0000-4000-8000-000000000001/handoff';
		$routes = $this->routes();
		$this->assertNotEmpty(actual: $routes);

		$answering = array_filter(
			array: $routes,
			callback: fn (array $route): bool => strtoupper((string)($route['verb'] ?? 'GET')) === 'POST' && $this->routeMatches(route: $route, path: $path)
		);
		$this->assertSame(expected: [], actual: array_values(array: $answering), message: 'No route may answer a POST to the retired handoff endpoint.');

		// The neighbouring status route does match, so the matcher itself works.
		$this->assertTrue(
			condition: $this->routeMatches(route: ['url' => '/api/dso/verzoeken/{id}/status'], path: '/api/dso/verzoeken/3f2c1a9e-0000-4000-8000-000000000001/status')
		);

		$this->assertFalse(
			condition: method_exists(object_or_class: DSOController::class, method: 'handoff'),
			message: 'DSOController keeps no handoff action that could make a zaak.'
		);
	}//end testTheRetiredHandoffEndpointIsCalled()
}//end class
