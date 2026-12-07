<?php

/**
 * Stand-in for pipelinq's BRP handover event that is read through getters and answered through setAnswer().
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
 * Event with getters that may return any value, and an answer setter.
 */
class BrpConnectionHandoverEvent extends Event {

	/**
	 * The answer integriq gave, or null when none was given.
	 *
	 * @var array<string, string>|null
	 */
	public ?array $received = null;

	/**
	 * Constructor.
	 *
	 * @param mixed $settings   What getSettings() returns.
	 * @param mixed $sourceSlug What getSourceSlug() returns.
	 */
	public function __construct(private readonly mixed $settings, private readonly mixed $sourceSlug=null) {
		parent::__construct();

	}//end __construct()

	/**
	 * The settings.
	 *
	 * @return mixed
	 */
	public function getSettings(): mixed {
		return $this->settings;

	}//end getSettings()

	/**
	 * The source slug.
	 *
	 * @return mixed
	 */
	public function getSourceSlug(): mixed {
		return $this->sourceSlug;

	}//end getSourceSlug()

	/**
	 * Receive the answer.
	 *
	 * @param array<string, string> $answer The answer.
	 *
	 * @return void
	 */
	public function setAnswer(array $answer): void {
		$this->received = $answer;

	}//end setAnswer()
}//end class
