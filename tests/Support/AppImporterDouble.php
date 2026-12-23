<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Support;

/**
 * Stands in for OpenRegister's ConfigurationService in the register import tests.
 *
 * InitializeRegister calls importApp(AppImport) when OpenRegister has it and
 * importFromApp() otherwise. A PHPUnit mock of the class only has the methods of
 * whichever ConfigurationService is loaded (the stub locally, the real class in CI),
 * so a test that stubs only importFromApp passes locally and fails in CI. This
 * double answers both the same way.
 */
final class AppImporterDouble {

	/**
	 * How often an import was asked for.
	 *
	 * @var integer
	 */
	public int $calls = 0;

	/**
	 * Build the double.
	 *
	 * @param \Closure $onImport Receives appId, data and version; returns the import result or throws.
	 */
	public function __construct(private readonly \Closure $onImport) {
	}//end __construct()

	/**
	 * The pre-AppImport import entry.
	 *
	 * @param string $appId   The app id.
	 * @param array  $data    The descriptor.
	 * @param string $version The version.
	 * @param bool   $force   Whether to force the import.
	 *
	 * @return array The import result.
	 */
	public function importFromApp(string $appId, array $data, string $version, bool $force=false): array {
		$this->calls++;

		return ($this->onImport)($appId, $data, $version);
	}//end importFromApp()

	/**
	 * The AppImport import entry.
	 *
	 * @param object $import The AppImport value (appId, data, version, force).
	 *
	 * @return array The import result.
	 */
	public function importApp(object $import): array {
		$this->calls++;

		return ($this->onImport)($import->appId, $import->data, $import->version);
	}//end importApp()
}//end class
