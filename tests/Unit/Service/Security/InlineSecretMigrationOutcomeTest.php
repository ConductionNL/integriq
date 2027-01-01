<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Security;

use OCA\Integriq\Service\Security\InlineSecretMigrationOutcome;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The bookkeeping of the inline secret migration: counts, refusals and field records.
 */
#[CoversClass(InlineSecretMigrationOutcome::class)]
final class InlineSecretMigrationOutcomeTest extends TestCase {

	public function testCountsAreAddedPerBucketAndOnlyForTheBucketsOfTheTotals(): void {
		$totals = ['migrated' => 1, 'skipped' => 2];

		$added = InlineSecretMigrationOutcome::addCounts($totals, ['migrated' => 3, 'skipped' => 0, 'ignored' => 9]);

		$this->assertSame(['migrated' => 4, 'skipped' => 2], $added);
	}//end testCountsAreAddedPerBucketAndOnlyForTheBucketsOfTheTotals()

	public function testASecretAlreadyMigratedOrNeedingReviewIsRefusedWithItsState(): void {
		$this->assertSame('already-migrated', InlineSecretMigrationOutcome::classificationRefusal(['state' => 'already-migrated', 'provider' => 'x']));
		$this->assertSame('needs-manual-review', InlineSecretMigrationOutcome::classificationRefusal(['state' => 'needs-manual-review']));
	}//end testASecretAlreadyMigratedOrNeedingReviewIsRefusedWithItsState()

	public function testAnythingElseWithoutAProviderHasNothingToDo(): void {
		$this->assertSame('nothing-to-do', InlineSecretMigrationOutcome::classificationRefusal(['state' => 'unknown']));
		$this->assertSame('nothing-to-do', InlineSecretMigrationOutcome::classificationRefusal(['state' => 'would-migrate']));
		$this->assertSame('nothing-to-do', InlineSecretMigrationOutcome::classificationRefusal(['state' => 'would-migrate', 'provider' => null]));
	}//end testAnythingElseWithoutAProviderHasNothingToDo()

	public function testASecretThatWouldMigrateWithAProviderIsNotRefused(): void {
		$this->assertNull(InlineSecretMigrationOutcome::classificationRefusal(['state' => 'would-migrate', 'provider' => 'github']));
	}//end testASecretThatWouldMigrateWithAProviderIsNotRefused()

	public function testAFieldRecordPairsTheRecordWithItsBucket(): void {
		$withId = InlineSecretMigrationOutcome::fieldRecord('token', 'github', 'migrated', 'moved', 'migrated', 'cred-1');
		$without = InlineSecretMigrationOutcome::fieldRecord('token', null, 'skipped', 'no provider', 'skipped');

		$this->assertSame(
			['record' => ['field' => 'token', 'provider' => 'github', 'outcome' => 'migrated', 'reason' => 'moved', 'credentialId' => 'cred-1'], 'bucket' => 'migrated'],
			$withId
		);
		$this->assertNull($without['record']['credentialId']);
		$this->assertNull($without['record']['provider']);
		$this->assertSame('skipped', $without['bucket']);
	}//end testAFieldRecordPairsTheRecordWithItsBucket()
}//end class
