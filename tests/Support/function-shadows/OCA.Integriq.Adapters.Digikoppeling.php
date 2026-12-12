<?php

/**
 * Pass-through shadows of global functions for OCA\Integriq\Adapters\Digikoppeling, switched by FunctionShadow.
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

namespace OCA\Integriq\Adapters\Digikoppeling;

use OCA\Integriq\Tests\Support\FunctionShadow;

if (function_exists('OCA\\Integriq\\Adapters\\Digikoppeling\\class_exists') === false) {
	/**
	 * Shadow of \class_exists().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function class_exists(mixed ...$args): mixed {
		return FunctionShadow::call('class_exists', $args);
	}
}

if (function_exists('OCA\\Integriq\\Adapters\\Digikoppeling\\openssl_sign') === false) {
	/**
	 * Shadow of \openssl_sign(); the signature stays by reference.
	 *
	 * @param mixed $first  The first argument.
	 * @param mixed $output The signature, by reference.
	 * @param mixed ...$rest The remaining arguments.
	 *
	 * @return mixed
	 */
	function openssl_sign(mixed $first, mixed &$output, mixed ...$rest): mixed {
		if (FunctionShadow::overrides('openssl_sign') === false) {
			return \openssl_sign($first, $output, ...$rest);
		}

		return FunctionShadow::call('openssl_sign', [$first, &$output, ...$rest]);
	}
}
