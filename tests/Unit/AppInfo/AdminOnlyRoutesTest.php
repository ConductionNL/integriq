<?php

/**
 * Routes Nextcloud must refuse to a non-administrator before the controller runs.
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\AppInfo;

use OCA\Integriq\Controller\EventsController;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Nextcloud's security middleware refuses a non-administrator on a controller
 * method that carries neither NoAdminRequired nor PublicPage; the
 * AuthorizedAdminSetting attribute names the one admin section that may
 * delegate it. Every routed method of these URL prefixes is held to that.
 */
class AdminOnlyRoutesTest extends TestCase {

	/**
	 * The routes whose URL starts with the prefix.
	 *
	 * @param string $prefix The URL prefix.
	 *
	 * @return array<int, array<string, mixed>> The matching routes.
	 */
	private function routesUnder(string $prefix): array {
		$routes = include dirname(__DIR__, 3) . '/appinfo/routes.php';
		$this->assertIsArray(actual: $routes);

		$found = [];
		foreach ($routes as $group) {
			foreach ($group as $route) {
				if (str_starts_with((string)($route['url'] ?? ''), $prefix) === true) {
					$found[] = $route;
				}
			}
		}

		return $found;
	}//end routesUnder()

	/**
	 * The pattern Nextcloud's ControllerMethodReflector reads an annotation
	 * with: a docblock line that starts with `@Name`. A name mentioned inside
	 * a sentence is not an annotation.
	 *
	 * @param string $name The annotation name.
	 *
	 * @return string The pattern.
	 */
	private static function annotation(string $name): string {
		return '/^\h+\*\h+@' . $name . '\b/m';
	}//end annotation()

	/**
	 * Assert that each route's controller method is admin-only.
	 *
	 * @param array<int, array<string, mixed>> $routes The routes.
	 *
	 * @return void
	 */
	private function assertAdminOnly(array $routes): void {
		foreach ($routes as $route) {
			[$controller, $action] = explode('#', (string)$route['name']);
			$method = new ReflectionMethod('OCA\\Integriq\\Controller\\' . ucfirst($controller) . 'Controller', $action);
			$label = $route['verb'] . ' ' . $route['url'];

			$this->assertSame([], $method->getAttributes(NoAdminRequired::class), $label . ' is open to every account');
			$this->assertSame([], $method->getAttributes(PublicPage::class), $label . ' is open to anyone');
			$this->assertDoesNotMatchRegularExpression(self::annotation('NoAdminRequired'), (string)$method->getDocComment(), $label);
			$this->assertDoesNotMatchRegularExpression(self::annotation('PublicPage'), (string)$method->getDocComment(), $label);

			$admin = $method->getAttributes(AuthorizedAdminSetting::class);
			$this->assertCount(1, $admin, $label . ' names no admin setting');
			$this->assertSame([IntegriqAdmin::class], $admin[0]->getArguments(), $label);
		}

	}//end assertAdminOnly()

	/**
	 * Every sync-item dead-letter endpoint is refused to a non-admin by Nextcloud.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#scenario-a-non-admin-user-is-rejected-from-sync-item-dead-letters
	 */
	public function testEverySyncDeadLetterEndpointIsAdminOnly(): void {
		$routes = $this->routesUnder('/api/sync-dead-letter');
		$this->assertCount(6, $routes);

		$this->assertAdminOnly($routes);

	}//end testEverySyncDeadLetterEndpointIsAdminOnly()

	/**
	 * Every event dead-letter endpoint is refused to a non-admin by Nextcloud
	 * and keeps its CSRF check.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#scenario-a-non-admin-user-is-rejected
	 */
	public function testEveryEventDeadLetterEndpointIsAdminOnly(): void {
		$routes = $this->routesUnder('/api/events/dead-letter');
		$this->assertCount(6, $routes);

		$this->assertAdminOnly($routes);

		foreach ($routes as $route) {
			[, $action] = explode('#', (string)$route['name']);
			$method = new ReflectionMethod(EventsController::class, $action);
			$label  = $route['verb'] . ' ' . $route['url'];
			$this->assertSame([], $method->getAttributes(NoCSRFRequired::class), $label . ' skips the CSRF check');
			$this->assertDoesNotMatchRegularExpression(self::annotation('NoCSRFRequired'), (string)$method->getDocComment(), $label);
		}

	}//end testEveryEventDeadLetterEndpointIsAdminOnly()

	/**
	 * Probing an app's connections is refused to a non-admin by Nextcloud.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/connection-registry/spec.md#scenario-only-an-administrator-checks
	 */
	public function testTheConnectionProbeIsAdminOnly(): void {
		$routes = array_values(
			array_filter(
				$this->routesUnder('/api/connections/probe'),
				static fn (array $route): bool => $route['verb'] === 'POST'
			)
		);
		$this->assertCount(1, $routes);

		$this->assertAdminOnly($routes);

	}//end testTheConnectionProbeIsAdminOnly()
}//end class
