<?php

/**
 * The databases integriq declares it runs on.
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

use PHPUnit\Framework\TestCase;

/**
 * Reads the database dependencies from appinfo/info.xml as Nextcloud's
 * dependency analyzer does.
 */
class DeclaredDatabasesTest extends TestCase {

	/**
	 * pgsql from 10, mysql from 8.0 and sqlite, and nothing else.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/platform-properties/spec.md#scenario-the-declared-databases
	 */
	public function testInfoXmlListsPostgresMysqlAndSqlite(): void {
		$info = simplexml_load_string((string)file_get_contents(dirname(__DIR__, 3) . '/appinfo/info.xml'));
		$this->assertNotFalse($info);

		$databases = [];
		foreach ($info->dependencies->database as $database) {
			$databases[(string)$database] = isset($database['min-version']) === true ? (string)$database['min-version'] : null;
		}

		ksort($databases);
		$this->assertSame(['mysql' => '8.0', 'pgsql' => '10', 'sqlite' => null], $databases);

	}//end testInfoXmlListsPostgresMysqlAndSqlite()
}//end class
