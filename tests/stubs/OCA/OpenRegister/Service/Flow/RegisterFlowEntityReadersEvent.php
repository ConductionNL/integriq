<?php

/**
 * Stub for OCA\OpenRegister\Service\Flow\RegisterFlowEntityReadersEvent.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Flow;

use OCP\EventDispatcher\Event;

/**
 * Collects entity readers contributed by other apps.
 */
class RegisterFlowEntityReadersEvent extends Event {
	/**
	 * @var array<string, callable>
	 */
	private array $readers = [];

	/**
	 * Contribute the reader of one entity type; a type registered twice keeps the first.
	 *
	 * @param string   $entityType The entity type.
	 * @param callable $reader     Called with a FlowEntityReadRequest.
	 * @return void
	 */
	public function registerReader(string $entityType, callable $reader): void {
		$this->readers[$entityType] ??= $reader;
	}

	/**
	 * Every contributed reader.
	 *
	 * @return array<string, callable>
	 */
	public function getReaders(): array {
		return $this->readers;
	}
}
