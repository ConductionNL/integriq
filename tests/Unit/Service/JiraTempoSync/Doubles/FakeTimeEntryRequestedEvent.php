<?php

/**
 * A stand-in for humaniq's TimeEntryRequestedEvent.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Doubles
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Doubles;

use OCP\EventDispatcher\Event;

/**
 * Carries the request and humaniq's answer, as the real command does.
 */
class FakeTimeEntryRequestedEvent extends Event {

	/**
	 * The answer.
	 *
	 * @var array<string, mixed>|null
	 */
	public ?array $result = null;

	/**
	 * The refusal.
	 *
	 * @var array<string, mixed>|null
	 */
	public ?array $refusal = null;

	/**
	 * Constructor.
	 *
	 * @param string               $sourceApp The asking app.
	 * @param array<string, mixed> $request   The request.
	 */
	public function __construct(public readonly string $sourceApp, public readonly array $request) {
		parent::__construct();
	}//end __construct()

	/**
	 * The answer.
	 *
	 * @return array<string, mixed>|null
	 */
	public function getResult(): ?array {
		return $this->result;
	}//end getResult()

	/**
	 * The refusal.
	 *
	 * @return array<string, mixed>|null
	 */
	public function getRefusal(): ?array {
		return $this->refusal;
	}//end getRefusal()
}//end class
