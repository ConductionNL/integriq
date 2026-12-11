<?php

/**
 * Pass-through shadows of global functions for OCA\Integriq\Outbound\Identity, switched by FunctionShadow.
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

namespace OCA\Integriq\Outbound\Identity;

use OCA\Integriq\Tests\Support\FunctionShadow;

if (function_exists('OCA\\Integriq\\Outbound\\Identity\\function_exists') === false) {
	/**
	 * Shadow of \function_exists().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function function_exists(mixed ...$args): mixed {
		return FunctionShadow::call('function_exists', $args);
	}
}
