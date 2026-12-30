<?php

/**
 * Pass-through shadows of global functions for OCA\Integriq\Service\Security, switched by FunctionShadow.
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

namespace OCA\Integriq\Service\Security;

use OCA\Integriq\Tests\Support\FunctionShadow;

if (function_exists('OCA\\Integriq\\Service\\Security\\inet_pton') === false) {
	/**
	 * Shadow of \inet_pton().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function inet_pton(mixed ...$args): mixed {
		return FunctionShadow::call('inet_pton', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\Security\\dns_get_record') === false) {
	/**
	 * Shadow of \dns_get_record().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function dns_get_record(mixed ...$args): mixed {
		return FunctionShadow::call('dns_get_record', $args);
	}
}

if (function_exists('OCA\\Integriq\\Service\\Security\\json_encode') === false) {
	/**
	 * Shadow of \json_encode().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function json_encode(mixed ...$args): mixed {
		return FunctionShadow::call('json_encode', $args);
	}
}
