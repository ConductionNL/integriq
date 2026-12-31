<?php

/**
 * A cursor ledger that records proposals instead of storing them.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Service\Synchronization\CursorRead;
use OCA\Integriq\Service\Synchronization\IncrementalCursorLedger;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Records each proposal: the run, the cursor key, the watermark and the read's verdict.
 */
class RecordingCursorLedger extends IncrementalCursorLedger {

	/**
	 * Every proposal, in order.
	 *
	 * @var list<array{run: string, read: CursorRead}>
	 */
	public array $proposals = [];

	/**
	 * Bypass the real constructor: nothing is stored.
	 */
	public function __construct() {
	}//end __construct()

	/**
	 * Record the proposal.
	 *
	 * @param ObjectEntity $synchronization The synchronization.
	 * @param string       $runUuid         The run.
	 * @param CursorRead   $read            What the read saw.
	 *
	 * @return array<string, mixed> The read as a pending entry.
	 */
	public function propose(ObjectEntity $synchronization, string $runUuid, CursorRead $read): array {
		$this->proposals[] = ['run' => $runUuid, 'read' => $read];

		return ['watermark' => $read->watermark, 'complete' => $read->complete, 'held' => $read->failed];
	}//end propose()
}//end class
