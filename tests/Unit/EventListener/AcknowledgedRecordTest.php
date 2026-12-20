<?php

/**
 * AcknowledgedRecord: reading the job and record from a kenmerk.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-12-connectors-data-exchange-dispatch/specs/exchange-jobs/spec.md#requirement-req-013-the-authority-acknowledgement-for-a-record-is-reported-against-its-job
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\AcknowledgedRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * One acknowledged record.
 */
#[CoversClass(AcknowledgedRecord::class)]
final class AcknowledgedRecordTest extends TestCase {

	/**
	 * A kenmerk `<job>:<record>` names both, and the answer starts empty.
	 *
	 * @return void
	 */
	public function testAKenmerkNamesTheJobAndTheRecord(): void {
		$record = AcknowledgedRecord::fromKenmerk(kenmerk: 'job-1:rec-9');

		$this->assertSame('job-1', $record->jobId);
		$this->assertSame('rec-9', $record->recordId);
		$this->assertFalse($record->accepted);
		$this->assertSame('', $record->signaalcode);
		$this->assertSame('', $record->description);
		$this->assertSame('', $record->target);
		$this->assertSame('', $record->ownerApp);
	}//end testAKenmerkNamesTheJobAndTheRecord()

	/**
	 * A kenmerk without a colon names the job only.
	 *
	 * @return void
	 */
	public function testAKenmerkWithoutAColonNamesTheJobOnly(): void {
		$record = AcknowledgedRecord::fromKenmerk(kenmerk: 'job-2');

		$this->assertSame('job-2', $record->jobId);
		$this->assertSame('', $record->recordId);
	}//end testAKenmerkWithoutAColonNamesTheJobOnly()

	/**
	 * Only the first colon splits; the record keeps any further colons.
	 *
	 * @return void
	 */
	public function testOnlyTheFirstColonSplits(): void {
		$record = AcknowledgedRecord::fromKenmerk(kenmerk: 'job-3:urn:rec:4');

		$this->assertSame('job-3', $record->jobId);
		$this->assertSame('urn:rec:4', $record->recordId);
	}//end testOnlyTheFirstColonSplits()
}//end class
