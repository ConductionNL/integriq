<?php

/**
 * Refuses to build a service whose peer-app class is not loadable.
 *
 * @category Kernel
 * @package  OCA\Integriq\Kernel
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Kernel;

use OCP\AppFramework\QueryException;

/**
 * Guards container factories that build on a class of a peer app.
 *
 * The admin settings form and section extend OpenRegister's AppHost
 * generics. When OpenRegister is disabled its autoloader is not registered,
 * so constructing them fails with a fatal "class not found" Error that
 * Nextcloud's settings manager does not catch: every admin settings page of
 * the instance answers 500. Nextcloud's settings manager does catch
 * QueryException (it logs and skips that setting), so the factories throw
 * that instead and integriq's own section and form simply stay away.
 *
 * @spec openspec/specs/apphost-adoption/spec.md
 */
final class PeerClassGuard {
	/**
	 * Throw a QueryException when a peer-app class cannot be loaded.
	 *
	 * @param string $className The fully qualified peer-app class the service needs.
	 * @param string $service   The service being built, for the log line.
	 *
	 * @return void
	 *
	 * @throws QueryException When the class is not loadable (its app is disabled or absent).
	 *
	 * @spec openspec/specs/apphost-adoption/spec.md
	 */
	public static function requireLoadable(string $className, string $service): void {
		if (class_exists($className) === true) {
			return;
		}

		throw new QueryException(
			sprintf('%s is not available: %s cannot be loaded (is OpenRegister enabled?)', $service, $className)
		);
	}//end requireLoadable()
}//end class
