<?php

/**
 * Stub of OpenRegister's RegistrySubscriptionEndedEvent, for unit tests that run without OpenRegister.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Event;

use OCP\EventDispatcher\Event;

/**
 * Dispatched by OpenRegister when one object ends its registry subscription.
 */
class RegistrySubscriptionEndedEvent extends Event {

	/**
	 * Constructor.
	 *
	 * @param string $objectUuid    The object that ended its subscription.
	 * @param string $registry      The registry id.
	 * @param string $identityValue The followed identity.
	 */
	public function __construct(
		private readonly string $objectUuid,
		private readonly string $registry,
		private readonly string $identityValue,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * @return string The object uuid.
	 */
	public function getObjectUuid(): string {
		return $this->objectUuid;
	}//end getObjectUuid()

	/**
	 * @return string The registry id.
	 */
	public function getRegistry(): string {
		return $this->registry;
	}//end getRegistry()

	/**
	 * @return string The followed identity.
	 */
	public function getIdentityValue(): string {
		return $this->identityValue;
	}//end getIdentityValue()
}//end class
