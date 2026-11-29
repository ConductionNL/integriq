<?php

/**
 * An IRequest that declares the `server` property.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Support;

use OCP\IRequest;

/**
 * Core's request exposes the web server's variables as `$request->server`,
 * which IRequest does not declare. Setting it on a mock of the interface
 * creates a dynamic property, which PHP 8.2+ deprecates. Mock this class
 * instead: the property is declared, so a test can set it.
 *
 * @spec openspec/changes/archive/2026-11-29-stop-cloudevent-recursion/tasks.md
 */
abstract class RequestWithServer implements IRequest {

	/**
	 * The $_SERVER-alike map the request exposes.
	 *
	 * @var array<string, mixed>
	 */
	public array $server = [];
}//end class
