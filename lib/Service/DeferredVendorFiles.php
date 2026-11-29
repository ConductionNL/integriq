<?php

/**
 * DeferredVendorFiles
 *
 * @category Service
 * @package  OCA\Integriq\Service
 * @author   Conduction Development Team <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/integriq
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec exclude Autoloader plumbing for vendored packages, no functional requirement.
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

/**
 * Requires the composer "files" entries scripts/defer-autoload-files.php took out of the eager autoloader.
 *
 * Each file is required once, under composer's own guard
 * (`$GLOBALS['__composer_autoload_files']`), so a vendor tree the script did
 * not process (the files are then already loaded) is handled the same way.
 *
 * @spec exclude Autoloader plumbing for vendored packages, no functional requirement.
 */
final class DeferredVendorFiles {

	/**
	 * Constructor.
	 *
	 * @param string $vendorDir The vendor directory; integriq's own by default.
	 */
	public function __construct(
		private readonly string $vendorDir = __DIR__.'/../../vendor',
	) {
	}//end __construct()

	/**
	 * Require every deferred file that is not loaded yet.
	 *
	 * @return int How many files were required now.
	 */
	public function load(): int {
		$listFile = $this->vendorDir.'/composer/deferred_files.php';
		if (is_file($listFile) === false) {
			return 0;
		}

		$loaded = 0;
		foreach ((array)require $listFile as $identifier => $relative) {
			if (empty($GLOBALS['__composer_autoload_files'][$identifier]) === false) {
				continue;
			}

			$GLOBALS['__composer_autoload_files'][$identifier] = true;
			require $this->vendorDir.'/'.$relative;
			$loaded++;
		}

		return $loaded;
	}//end load()
}//end class
