<?php

/**
 * Stub of OpenRegister's step-level condition (openregister#14528).
 *
 * The synchronization-to-flow generator and the step-list migration only
 * check that this class exists, to know the engine applies a step's
 * `condition` + `conditionMode`. The constants match OpenRegister's.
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
 * Splits a step's input on its condition (stub: constants only).
 */
final class FlowStepCondition {

	public const CONDITION = 'condition';

	public const MODE = 'conditionMode';

	public const MODE_SKIP = 'skip';

	public const MODE_DROP = 'drop';

	public const MODES = [self::MODE_SKIP, self::MODE_DROP];

	public const REPORT_KEY = 'condition';

}//end class
