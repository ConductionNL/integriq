<?php

/**
 * A namespace-level stand-in for `file_get_contents` in the controller namespace.
 *
 * A CLI test cannot write `php://input`. PHP resolves an unqualified call in
 * the class's namespace first, so while a test has set
 * `$GLOBALS['integriqControllerPhpInput']` (a string, or false for a failed
 * read) a controller reading `php://input` gets that. Likewise a path that is a
 * key of `$GLOBALS['integriqControllerFileContents']` reads as its value (false
 * for an unreadable file). Every other read goes to the real function.
 *
 * @category Test
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

if (function_exists('OCA\Integriq\Controller\file_get_contents') === false) {
	/**
	 * The test's php://input, a test's canned read of one file (integriqControllerFileContents), or the real read.
	 *
	 * @param string        $filename       The file to read.
	 * @param bool          $use_include_path Whether to search the include path.
	 * @param resource|null $context        A stream context.
	 * @param int           $offset         Where to start reading.
	 * @param int|null      $length         How much to read.
	 *
	 * @return string|false
	 */
	function file_get_contents(string $filename, bool $use_include_path=false, $context=null, int $offset=0, ?int $length=null): string|false {
		if ($filename === 'php://input' && array_key_exists('integriqControllerPhpInput', $GLOBALS) === true) {
			return $GLOBALS['integriqControllerPhpInput'];
		}

		if (array_key_exists($filename, ($GLOBALS['integriqControllerFileContents'] ?? [])) === true) {
			return $GLOBALS['integriqControllerFileContents'][$filename];
		}

		return \file_get_contents($filename, $use_include_path, $context, $offset, $length);
	}//end file_get_contents()
}
