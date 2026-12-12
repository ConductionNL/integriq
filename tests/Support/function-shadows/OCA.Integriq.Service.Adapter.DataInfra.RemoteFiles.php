<?php

/**
 * Pass-through shadows of global functions for OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles, switched by FunctionShadow.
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

namespace OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles;

use OCA\Integriq\Tests\Support\FunctionShadow;

if (function_exists('OCA\\Integriq\\Service\\Adapter\\DataInfra\\RemoteFiles\\fopen') === false) {
	/**
	 * Shadow of \fopen().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function fopen(mixed ...$args): mixed {
		return FunctionShadow::call('fopen', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\Adapter\\DataInfra\\RemoteFiles\\gmmktime') === false) {
	/**
	 * Shadow of \gmmktime().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function gmmktime(mixed ...$args): mixed {
		return FunctionShadow::call('gmmktime', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\Adapter\\DataInfra\\RemoteFiles\\stream_get_contents') === false) {
	/**
	 * Shadow of \stream_get_contents().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function stream_get_contents(mixed ...$args): mixed {
		return FunctionShadow::call('stream_get_contents', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\Adapter\\DataInfra\\RemoteFiles\\preg_split') === false) {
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

if (function_exists('OCA\\Integriq\\Service\\Adapter\\DataInfra\\RemoteFiles\\curl_init') === false) {
	/**
	 * Shadow of \curl_init().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function curl_init(mixed ...$args): mixed {
		return FunctionShadow::call('curl_init', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\Adapter\\DataInfra\\RemoteFiles\\curl_setopt_array') === false) {
	/**
	 * Shadow of \curl_setopt_array().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function curl_setopt_array(mixed ...$args): mixed {
		return FunctionShadow::call('curl_setopt_array', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\Adapter\\DataInfra\\RemoteFiles\\curl_exec') === false) {
	/**
	 * Shadow of \curl_exec().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function curl_exec(mixed ...$args): mixed {
		return FunctionShadow::call('curl_exec', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\Adapter\\DataInfra\\RemoteFiles\\curl_error') === false) {
	/**
	 * Shadow of \curl_error().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function curl_error(mixed ...$args): mixed {
		return FunctionShadow::call('curl_error', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\Adapter\\DataInfra\\RemoteFiles\\curl_getinfo') === false) {
	/**
	 * Shadow of \curl_getinfo().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function curl_getinfo(mixed ...$args): mixed {
		return FunctionShadow::call('curl_getinfo', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\Adapter\\DataInfra\\RemoteFiles\\curl_close') === false) {
	/**
	 * Shadow of \curl_close().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function curl_close(mixed ...$args): mixed {
		return FunctionShadow::call('curl_close', $args);
	}
}
