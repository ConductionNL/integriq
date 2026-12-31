<?php

/**
 * Whether a watched folder's target register and schema exist on this instance.
 *
 * @category Service
 * @package  OCA\Integriq\Service\WatchedFolder
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#scenario-opencatalogi-is-not-installed
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\WatchedFolder;

use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Looks the target register and schema up in OpenRegister, as the system.
 *
 * A target such as `opencatalogi/publication` is well formed whether or not
 * opencatalogi is installed; only this lookup tells the two apart.
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#scenario-opencatalogi-is-not-installed
 */
class WatchedFolderTargetCheck {

	/**
	 * OpenRegister's schema mapper, taken from the container.
	 */
	public const SCHEMA_MAPPER = 'OCA\OpenRegister\Db\SchemaMapper';

	/**
	 * OpenRegister's register mapper, taken from the container.
	 */
	public const REGISTER_MAPPER = 'OCA\OpenRegister\Db\RegisterMapper';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves the OpenRegister mappers.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * Whether the register and the schema of a target both exist.
	 *
	 * @param array{register: string, schema: string} $target The target, as WatchedFolder::target() gives it.
	 *
	 * @return bool False when either does not resolve, also when OpenRegister cannot be asked.
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#scenario-opencatalogi-is-not-installed
	 */
	public function resolves(array $target): bool {
		try {
			$this->container->get(self::REGISTER_MAPPER)->find(id: $target['register'], _rbac: false, _multitenancy: false);
			$this->container->get(self::SCHEMA_MAPPER)->find(id: $target['schema'], _extend: [], _rbac: false, _multitenancy: false);
		} catch (Throwable) {
			return false;
		}

		return true;
	}//end resolves()
}//end class
