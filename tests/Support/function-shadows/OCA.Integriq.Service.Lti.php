<?php

/**
 * Pass-through shadows of global functions for OCA\Integriq\Service\Lti, switched by FunctionShadow.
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

namespace OCA\Integriq\Service\Lti;

use OCA\Integriq\Tests\Support\FunctionShadow;

if (function_exists('OCA\\Integriq\\Service\\Lti\\openssl_pkey_new') === false) {
	/**
	 * Shadow of \openssl_pkey_new().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function openssl_pkey_new(mixed ...$args): mixed {
		return FunctionShadow::call('openssl_pkey_new', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\Lti\\openssl_pkey_export') === false) {
	/**
	 * Shadow of \openssl_pkey_export(); the exported key stays by reference.
	 *
	 * @param mixed $first  The first argument.
	 * @param mixed $output The exported key, by reference.
	 * @param mixed ...$rest The remaining arguments.
	 *
	 * @return mixed
	 */
	function openssl_pkey_export(mixed $first, mixed &$output, mixed ...$rest): mixed {
		if (FunctionShadow::overrides('openssl_pkey_export') === false) {
			return \openssl_pkey_export($first, $output, ...$rest);
		}

		return FunctionShadow::call('openssl_pkey_export', [$first, &$output, ...$rest]);
	}
}
