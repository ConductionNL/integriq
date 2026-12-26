<?php

/**
 * InlineSecretMigrationOutcome: bucket totals, refusals and field records.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Security;

use OCA\Integriq\Service\Security\InlineSecretMigrationOutcome;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Each rule is checked on every branch it has.
 */
#[CoversClass(InlineSecretMigrationOutcome::class)]
class InlineSecretMigrationOutcomeTest extends TestCase {

	/**
	 * A result adds to each bucket of the totals, and only to those.
	 *
	 * @return void
	 */
	public function testAddCountsSumsEveryBucket(): void {
		$totals = ['migrated' => 1, 'refused' => 2];

		$this->assertSame(
			['migrated' => 4, 'refused' => 2],
			InlineSecretMigrationOutcome::addCounts($totals, ['migrated' => 3, 'refused' => 0, 'ignored' => 9])
		);
	}//end testAddCountsSumsEveryBucket()

	/**
	 * Already-migrated and manual-review fields are refused under their own state.
	 *
	 * @return void
	 */
	public function testStatesThatAreAnAnswerComeBackAsTheRefusal(): void {
		$this->assertSame('already-migrated', InlineSecretMigrationOutcome::classificationRefusal(['state' => 'already-migrated']));
		$this->assertSame('needs-manual-review', InlineSecretMigrationOutcome::classificationRefusal(['state' => 'needs-manual-review']));
	}//end testStatesThatAreAnAnswerComeBackAsTheRefusal()

	/**
	 * Anything else that cannot be migrated is a no-op; a field with a provider that would migrate is not refused.
	 *
	 * @return void
	 */
	public function testOnlyAMappableWouldMigrateFieldPasses(): void {
		$this->assertSame('nothing-to-do', InlineSecretMigrationOutcome::classificationRefusal(['state' => 'empty']));
		$this->assertSame('nothing-to-do', InlineSecretMigrationOutcome::classificationRefusal(['state' => 'would-migrate', 'provider' => null]));
		$this->assertSame('nothing-to-do', InlineSecretMigrationOutcome::classificationRefusal(['state' => 'would-migrate']));
		$this->assertNull(InlineSecretMigrationOutcome::classificationRefusal(['state' => 'would-migrate', 'provider' => 'vault']));
	}//end testOnlyAMappableWouldMigrateFieldPasses()

	/**
	 * The field record carries the outcome, and its bucket beside it.
	 *
	 * @return void
	 */
	public function testFieldRecordCarriesTheOutcomeAndItsBucket(): void {
		$this->assertSame(
			[
				'record' => ['field' => 'token', 'provider' => 'vault', 'outcome' => 'migrated', 'reason' => 'ok', 'credentialId' => 'c1'],
				'bucket' => 'migrated',
			],
			InlineSecretMigrationOutcome::fieldRecord('token', 'vault', 'migrated', 'ok', 'migrated', 'c1')
		);

		$plain = InlineSecretMigrationOutcome::fieldRecord('x', null, 'skipped', 'why', 'refused');
		$this->assertNull($plain['record']['credentialId']);
		$this->assertNull($plain['record']['provider']);
		$this->assertSame('refused', $plain['bucket']);
	}//end testFieldRecordCarriesTheOutcomeAndItsBucket()
}//end class
