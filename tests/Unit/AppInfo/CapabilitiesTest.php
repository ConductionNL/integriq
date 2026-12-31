<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit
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

use OCA\Integriq\AppInfo\Capabilities;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The capabilities block advertises the dashboard HTTP data source.
 */
#[CoversClass(\OCA\Integriq\AppInfo\Capabilities::class)]
class CapabilitiesTest extends TestCase {

	/**
	 * The block names the facade, its contract version and that it is on.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/dashboard-http-datasource/spec.md#scenario-capability-present
	 */
	public function testAdvertisesTheDashboardHttpDatasource(): void {
		$this->assertSame(
			['dashboard_http_datasource' => ['name' => 'dashboard-http-datasource', 'version' => '1.0.0', 'enabled' => true]],
			(new Capabilities())->getCapabilities()
		);
	}//end testAdvertisesTheDashboardHttpDatasource()
}//end class
