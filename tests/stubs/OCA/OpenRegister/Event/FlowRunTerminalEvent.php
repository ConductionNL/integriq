<?php

/**
 * Stub for OCA\OpenRegister\Event\FlowRunTerminalEvent.
 *
 * Copies the real event's constructor and accessors
 * (`lib/Event/FlowRunTerminalEvent.php` in ConductionNL/openregister):
 * `__construct(string $runUuid, string $status)`, `getRunUuid()`,
 * `getStatus()`.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Event;

use OCP\EventDispatcher\Event;

/**
 * A flow run was persisted in a terminal status.
 */
class FlowRunTerminalEvent extends Event {

	/**
	 * Constructor.
	 *
	 * @param string $runUuid The run's public uuid.
	 * @param string $status  The terminal status it was persisted with.
	 */
	public function __construct(
		private readonly string $runUuid,
		private readonly string $status,
	) {
		parent::__construct();
	}

	/**
	 * The run's public uuid.
	 *
	 * @return string The uuid.
	 */
	public function getRunUuid(): string {
		return $this->runUuid;
	}

	/**
	 * The terminal status.
	 *
	 * @return string One of FlowRun::TERMINAL.
	 */
	public function getStatus(): string {
		return $this->status;
	}
}
