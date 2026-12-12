<?php

/**
 * Pass-through shadows of global functions for OCA\Integriq\Command\Integration, switched by FunctionShadow.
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

namespace OCA\Integriq\Command\Integration;

use OCA\Integriq\Tests\Support\FunctionShadow;

if (function_exists('OCA\\Integriq\\Command\\Integration\\file_put_contents') === false) {
	/**
	 * Shadow of \file_put_contents().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function file_put_contents(mixed ...$args): mixed {
		return FunctionShadow::call('file_put_contents', $args);
	}
}

if (function_exists('OCA\\Integriq\\Command\\Integration\\glob') === false) {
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
