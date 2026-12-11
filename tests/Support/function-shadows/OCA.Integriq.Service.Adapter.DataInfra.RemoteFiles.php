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
