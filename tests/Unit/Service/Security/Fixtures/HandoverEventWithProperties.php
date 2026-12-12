<?php

/**
 * Stand-in for pipelinq's BRP handover event that only carries public properties and takes no answer.
 *
 * Loaded only inside a separate process, so it never clashes with another stand-in of the same name.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Security\Fixtures
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Pipelinq\Event;

use OCP\EventDispatcher\Event;

/**
 * Event with public settings and sourceSlug, no getters and no setAnswer().
 */
class BrpConnectionHandoverEvent extends Event {

	/**
	 * Constructor.
	 *
	 * @param mixed $settings   The settings.
	 * @param mixed $sourceSlug The source slug.
	 */
	public function __construct(public mixed $settings=null, public mixed $sourceSlug=null) {
		parent::__construct();

	}//end __construct()
}//end class
