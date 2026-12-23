<?php

/**
 * A writing node that can say what it would write without writing.
 *
 * A flow dry run calls simulate() in place of execute(): the node reads what
 * it needs to decide (the stored object a write would match, say) and returns
 * its items with the outcome each would have had, under `_write`, and reports
 * the counts as its step `outcomes`. It writes nothing.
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
 *
 * Stub of an OpenRegister type; specified in the openregister repository (flow dry run), not in this repo.
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Flow;

/**
 * A writer a dry run simulates.
 */
interface IFlowWriteSimulation {

	/**
	 * The items this step would output, each with the outcome it would have had, without writing.
	 *
	 * @param FlowNodeCall $call The step's items, configuration and run context.
	 *
	 * @return array The items, each with `_write.outcome`.
	 *
	 * Stub of an OpenRegister type; specified in the openregister repository (flow dry run), not in this repo.
	 */
	public function simulate(FlowNodeCall $call): array;

}//end interface
