<?php

/**
 * Test stub of OpenRegister's FlowService: only the run() signature Integriq calls.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\OpenRegister\Service\Flow
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://OpenRegister.app
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Flow;

/**
 * Queues (or, with sync, executes) a run of a stored flow.
 */
class FlowService {

	/**
	 * Run a flow the caller may run.
	 *
	 * @param string $uuid    The flow uuid.
	 * @param array  $subject The run's subject.
	 * @param array  $context Run-level metadata.
	 * @param bool   $sync    Whether to execute inline.
	 * @param string $trigger What started the run.
	 *
	 * @return object The run entity (jsonSerialize()).
	 */
	public function run(string $uuid, array $subject=[], array $context=[], bool $sync=false, string $trigger='manual'): object {
		throw new \LogicException('stub');
	}//end run()
}//end class
