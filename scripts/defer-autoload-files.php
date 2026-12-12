#!/usr/bin/env php
<?php
/**
 * Moves the composer "files" entries of DEFERRED_PACKAGES out of the eager autoloader.
 *
 * Composer requires every package's "files" on EVERY request, before any app
 * code runs. azjezz/psl and veewee/xml (pulled in by the php-soap SOAP engine)
 * register hundreds of function files that way: ~3 ms of every Nextcloud
 * request on the reference stack, for an engine only SOAPService uses. This
 * script, run from post-autoload-dump, takes their entries out of
 * vendor/composer/autoload_files.php and autoload_static.php and writes them
 * to vendor/composer/deferred_files.php, which DeferredVendorFiles::load()
 * requires (with composer's own once-only guard) before SOAP code runs.
 *
 * Usage: php scripts/defer-autoload-files.php [<project-dir>]
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Scripts
 * @package  OCA\Integriq\Scripts
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/integriq
 */

declare(strict_types=1);

/**
 * The packages whose "files" load on demand. Kept here rather than under
 * composer.json extra, which is part of composer.lock's content hash.
 */
const DEFERRED_PACKAGES = ['azjezz/psl', 'veewee/xml'];

/**
 * Defer the "files" autoload entries of the given packages.
 *
 * @param string   $vendorDir Absolute vendor directory.
 * @param string[] $packages  Package names whose files are deferred.
 *
 * @return array<string, string> The deferred entries: file identifier => path relative to the vendor dir.
 */
function deferAutoloadFiles(string $vendorDir, array $packages): array {
	$composerDir = $vendorDir.'/composer';
	$deferredFile = $composerDir.'/deferred_files.php';
	$deferred = [];
	if (is_file($deferredFile) === true) {
		$deferred = (array)require $deferredFile;
	}

	foreach (['autoload_files.php', 'autoload_static.php'] as $name) {
		$path = $composerDir.'/'.$name;
		if (is_file($path) === false) {
			continue;
		}

		$lines = explode("\n", (string)file_get_contents($path));
		$kept = [];
		foreach ($lines as $line) {
			$match = deferredEntry(line: $line, packages: $packages);
			if ($match === null) {
				$kept[] = $line;
				continue;
			}

			$deferred[$match[0]] = $match[1];
		}

		file_put_contents($path, implode("\n", $kept));
	}

	ksort($deferred);
	file_put_contents(
		$deferredFile,
		"<?php\n\n// Written by scripts/defer-autoload-files.php: composer \"files\" entries loaded on demand.\n\nreturn "
			.var_export($deferred, true).";\n"
	);

	return $deferred;
}//end deferAutoloadFiles()

/**
 * The file identifier and vendor-relative path of a "files" entry of a deferred package, or null.
 *
 * @param string   $line     One line of autoload_files.php or autoload_static.php.
 * @param string[] $packages The deferred packages.
 *
 * @return array{0: string, 1: string}|null
 */
function deferredEntry(string $line, array $packages): ?array {
	$pattern = "#^\s*'([0-9a-f]{32})' => (?:\\\$vendorDir \. |__DIR__ \. '/\.\.' \. )'/([^']+)',\s*$#";
	if (preg_match($pattern, $line, $m) !== 1) {
		return null;
	}

	foreach ($packages as $package) {
		if (str_starts_with($m[2], $package.'/') === true) {
			return [$m[1], $m[2]];
		}
	}

	return null;
}//end deferredEntry()

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	$projectDir = rtrim(($argv[1] ?? dirname(__DIR__)), '/');
	$deferred = deferAutoloadFiles(vendorDir: $projectDir.'/vendor', packages: DEFERRED_PACKAGES);
	fwrite(STDOUT, 'defer-autoload-files: '.count($deferred).' file(s) loaded on demand'.PHP_EOL);
}
