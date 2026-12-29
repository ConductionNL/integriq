<?php

/**
 * Unit tests for DatabaseConnectionSettings.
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

namespace OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\Database;

use OCA\Integriq\Service\Adapter\DataInfra\Database\DatabaseConnectionSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Service\Adapter\DataInfra\Database\DatabaseConnectionSettings::class)]
final class DatabaseConnectionSettingsTest extends TestCase {

	/**
	 * The settings keep each value, and the charset defaults to the driver default.
	 *
	 * @return void
	 */
	public function testTheSettingsKeepTheirValues(): void {
		$settings = new DatabaseConnectionSettings(
			driver: 'pdo_pgsql',
			host: 'db.example',
			port: null,
			dbname: 'zaken',
			user: 'reader',
			password: 's3cret',
			timeoutSeconds: 5,
		);

		$this->assertSame('pdo_pgsql', $settings->driver);
		$this->assertSame('db.example', $settings->host);
		$this->assertNull($settings->port);
		$this->assertSame('zaken', $settings->dbname);
		$this->assertSame('reader', $settings->user);
		$this->assertSame('s3cret', $settings->password);
		$this->assertSame(5, $settings->timeoutSeconds);
		$this->assertSame('', $settings->charset);

	}//end testTheSettingsKeepTheirValues()
}//end class
