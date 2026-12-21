<?php
/**
 * LifecycleOffEdgeMoveInterface: move an object's lifecycle state off its declared transitions on behalf of an app.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Contract
 * @package  OCA\OpenRegister\Kernel\Contracts\Processes
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenRegister.nl
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Kernel\Contracts\Processes;

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Moves a state off the declared transitions for an app that checked its caller; the app and the reason are recorded.
 */
interface LifecycleOffEdgeMoveInterface {

	/**
	 * Move the object to a known state its transitions do not reach from where it is.
	 *
	 * @param string $objectId The object's uuid.
	 * @param string $toState  The state to move to.
	 * @param string $app      The app asking.
	 * @param string $reason   Why.
	 *
	 * @return ObjectEntity The saved object.
	 */
	public function moveOffTheEdges(string $objectId, string $toState, string $app, string $reason): ObjectEntity;
}//end interface
