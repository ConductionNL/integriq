<?php

/**
 * Stub for OCA\OpenRegister\Service\Config\RegisterShareableConfigTypesEvent.
 *
 * Records the types apps contribute instead of handing them to a registry.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Config;

use OCP\EventDispatcher\Event;

/**
 * Collects the shareable configuration types every app contributes.
 */
class RegisterShareableConfigTypesEvent extends Event {

	/**
	 * The contributed types.
	 *
	 * @var IShareableConfigType[]
	 */
	public array $types = [];

	public function registerType(IShareableConfigType $type): void {
		$this->types[] = $type;
	}//end registerType()
}//end class
