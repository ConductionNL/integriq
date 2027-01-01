<?php

/**
 * Pass-through shadows of global functions for OCA\Integriq\Service, switched by FunctionShadow.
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

namespace OCA\Integriq\Service;

use OCA\Integriq\Tests\Support\FunctionShadow;

if (function_exists('OCA\\Integriq\\Service\\file_get_contents') === false) {
	/**
	 * Shadow of \file_get_contents().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function file_get_contents(mixed ...$args): mixed {
		return FunctionShadow::call('file_get_contents', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\sleep') === false) {
	/**
	 * Shadow of \sleep().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function sleep(mixed ...$args): mixed {
		return FunctionShadow::call('sleep', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\class_exists') === false) {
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

if (function_exists('OCA\\Integriq\\Service\\openssl_pkey_get_public') === false) {
	/**
	 * Shadow of \openssl_pkey_get_public().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function openssl_pkey_get_public(mixed ...$args): mixed {
		return FunctionShadow::call('openssl_pkey_get_public', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\openssl_pkey_new') === false) {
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

if (function_exists('OCA\\Integriq\\Service\\openssl_pkey_get_details') === false) {
	/**
	 * Shadow of \openssl_pkey_get_details().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function openssl_pkey_get_details(mixed ...$args): mixed {
		return FunctionShadow::call('openssl_pkey_get_details', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\is_file') === false) {
	/**
	 * Shadow of \is_file().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function is_file(mixed ...$args): mixed {
		return FunctionShadow::call('is_file', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\glob') === false) {
	/**
	 * Shadow of \glob().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function glob(mixed ...$args): mixed {
		return FunctionShadow::call('glob', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\gzopen') === false) {
	/**
	 * Shadow of \gzopen().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function gzopen(mixed ...$args): mixed {
		return FunctionShadow::call('gzopen', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\preg_split') === false) {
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

if (function_exists('OCA\\Integriq\\Service\\openssl_x509_parse') === false) {
	/**
	 * Shadow of \openssl_x509_parse().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function openssl_x509_parse(mixed ...$args): mixed {
		return FunctionShadow::call('openssl_x509_parse', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\method_exists') === false) {
	/**
	 * Shadow of \method_exists().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function method_exists(mixed ...$args): mixed {
		return FunctionShadow::call('method_exists', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\tempnam') === false) {
	/**
	 * Shadow of \tempnam().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function tempnam(mixed ...$args): mixed {
		return FunctionShadow::call('tempnam', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\chmod') === false) {
	/**
	 * Shadow of \chmod().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function chmod(mixed ...$args): mixed {
		return FunctionShadow::call('chmod', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\openssl_pkey_export') === false) {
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
