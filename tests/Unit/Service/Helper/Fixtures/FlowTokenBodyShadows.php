<?php

/**
 * Namespace-level stand-ins for the two body readers FlowToken calls unqualified.
 *
 * FlowToken calls `request_parse_body()` (a PHP 8.4 function) and
 * `file_get_contents('php://input')`, neither of which a CLI test can steer.
 * PHP resolves an unqualified call in the class's namespace first, so these
 * stand-ins answer while a test has set `$GLOBALS['flowTokenBodyShadow']`
 * and fall through to the real functions otherwise.
 *
 * @category Test
 * @package  OCA\Integriq\Service\Helper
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

namespace OCA\Integriq\Service\Helper;

if (function_exists('OCA\Integriq\Service\Helper\request_parse_body') === false) {
	/**
	 * The parsed multipart body the running test set.
	 *
	 * @return array{0: array, 1: array}
	 */
	function request_parse_body(): array {
		return $GLOBALS['flowTokenBodyShadow']['multipart'];
	}//end request_parse_body()
}

if (function_exists('OCA\Integriq\Service\Helper\file_get_contents') === false) {
	/**
	 * Fail reading php://input, or answer a set body, when the running test asks for it; read for real otherwise.
	 *
	 * @param string $filename The file to read.
	 *
	 * @return string|false
	 */
	function file_get_contents(string $filename): string|false {
		if ($filename === 'php://input' && ($GLOBALS['flowTokenBodyShadow']['inputFails'] ?? false) === true) {
			return false;
		}

		if ($filename === 'php://input' && isset($GLOBALS['flowTokenBodyShadow']['input']) === true) {
			return $GLOBALS['flowTokenBodyShadow']['input'];
		}

		return \file_get_contents($filename);
	}//end file_get_contents()
}
