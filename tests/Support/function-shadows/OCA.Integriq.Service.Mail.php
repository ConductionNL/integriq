<?php

/**
 * Pass-through shadows of global functions for OCA\Integriq\Service\Mail, switched by FunctionShadow.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Mail;

use OCA\Integriq\Tests\Support\FunctionShadow;

if (function_exists('OCA\\Integriq\\Service\\Mail\\preg_split') === false) {
	/**
	 * Shadow of \preg_split().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function preg_split(mixed ...$args): mixed {
		return FunctionShadow::call('preg_split', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\Mail\\iconv') === false) {
	/**
	 * Shadow of \iconv().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function iconv(mixed ...$args): mixed {
		return FunctionShadow::call('iconv', $args);
	}
}
