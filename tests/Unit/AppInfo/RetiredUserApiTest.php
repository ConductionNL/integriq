<?php

/**
 * Integriq's own user API is retired.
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
 * @spec openspec/changes/archive/2026-12-11-remove-user-api/tasks.md#task-1.1
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\AppInfo;

use PHPUnit\Framework\TestCase;

/**
 * No route, controller, service or setting of the retired `/api/user/*` surface ships.
 */
class RetiredUserApiTest extends TestCase {

	/**
	 * The app root.
	 *
	 * @return string The path.
	 */
	private function root(): string {
		return dirname(__DIR__, 3);
	}//end root()

	/**
	 * No route points at the user controller or answers under `/api/user`.
	 *
	 * @return void
	 */
	public function testNoUserApiRouteIsDeclared(): void {
		$routes = include $this->root() . '/appinfo/routes.php';
		$this->assertIsArray(actual: $routes);

		foreach ($routes as $group) {
			foreach ($group as $route) {
				$this->assertStringStartsNotWith(
					prefix: 'user#',
					string: (string)($route['name'] ?? ''),
					message: 'appinfo/routes.php still routes to the retired UserController.'
				);
				$this->assertDoesNotMatchRegularExpression(
					pattern: '#^/api/user(/|$)#',
					string: (string)($route['url'] ?? ''),
					message: 'appinfo/routes.php still declares ' . ($route['url'] ?? '') . '.'
				);
			}
		}
	}//end testNoUserApiRouteIsDeclared()

	/**
	 * The controller and the services that only served it are gone.
	 *
	 * @return void
	 */
	public function testTheControllerAndItsServicesAreGone(): void {
		$files = [
			'lib/Controller/UserController.php',
			'lib/Service/UserService.php',
			'lib/Service/UserServiceInterface.php',
			'lib/Service/UserApiOriginPolicy.php',
			'lib/Service/SecondFactorGate.php',
			'lib/Service/SecurityService.php',
			'lib/Service/SecurityServiceInterface.php',
			'lib/Service/LoginAttempt.php',
			'lib/Service/LoginAttemptCounts.php',
		];

		foreach ($files as $file) {
			$this->assertFileDoesNotExist(filename: $this->root() . '/' . $file);
		}
	}//end testTheControllerAndItsServicesAreGone()

	/**
	 * Nothing reads the retired CORS allow-list setting, and the API document no longer offers the paths.
	 *
	 * @return void
	 */
	public function testNothingReadsTheRetiredOriginSetting(): void {
		$lib = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root() . '/lib', \FilesystemIterator::SKIP_DOTS));
		foreach ($lib as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}

			$this->assertStringNotContainsString(
				needle: 'user_api_allowed_origins',
				haystack: (string)file_get_contents($file->getPathname()),
				message: $file->getPathname() . ' still reads the retired user_api_allowed_origins setting.'
			);
		}

		$document = json_decode((string)file_get_contents($this->root() . '/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
		foreach (array_keys($document['paths']) as $path) {
			$this->assertStringStartsNotWith(prefix: '/user/', string: (string)$path);
		}
	}//end testNothingReadsTheRetiredOriginSetting()
}//end class
