<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Migration;

use OCA\Integriq\Migration\MigrationRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * MigrationRecord is one record read from a foreign system, with its provenance and match key.
 */
#[CoversClass(\OCA\Integriq\Migration\MigrationRecord::class)]
final class MigrationRecordTest extends TestCase {

	/**
	 * The getters return what the record was built with.
	 *
	 * @return void
	 */
	public function testGettersReturnTheConstructorValues(): void {
		$record = new MigrationRecord('contact', ['name' => 'Ada'], 'crm', 'F-1', 1700000000);

		$this->assertSame('contact', $record->getKind());
		$this->assertSame(['name' => 'Ada'], $record->getData());
		$this->assertSame('F-1', $record->getForeignId());
	}//end testGettersReturnTheConstructorValues()

	/**
	 * A record is matchable only when it has a non-empty foreign id.
	 *
	 * @return void
	 */
	public function testMatchableNeedsANonEmptyForeignId(): void {
		$this->assertTrue((new MigrationRecord('k', [], 's', 'F-1'))->isMatchable());
		$this->assertFalse((new MigrationRecord('k', [], 's', null))->isMatchable());
		$this->assertFalse((new MigrationRecord('k', [], 's', ''))->isMatchable());
	}//end testMatchableNeedsANonEmptyForeignId()

	/**
	 * The array form carries the data, a live source provenance block and the match key.
	 *
	 * @return void
	 */
	public function testToArrayCarriesProvenanceAndMatchKey(): void {
		$record = new MigrationRecord('contact', ['name' => 'Ada'], 'crm', 'F-1', 1700000000);

		$this->assertSame(
			[
				'kind'       => 'contact',
				'data'       => ['name' => 'Ada'],
				'provenance' => [
					'origin'           => 'source',
					'provider'         => 'crm',
					'sourceIdentifier' => 'F-1',
					'readAt'           => 1700000000,
					'cacheAgeSeconds'  => null,
					'unreachable'      => false,
					'live'             => true,
				],
				'match'      => [
					'matchable' => true,
					'on'        => ['provider' => 'crm', 'sourceIdentifier' => 'F-1'],
				],
			],
			$record->toArray()
		);
	}//end testToArrayCarriesProvenanceAndMatchKey()

	/**
	 * A record without a foreign id is reported as not matchable and has no read time by default.
	 *
	 * @return void
	 */
	public function testARecordWithoutForeignIdIsNotMatchableInItsArray(): void {
		$array = (new MigrationRecord('contact', [], 'crm', null))->toArray();

		$this->assertFalse($array['match']['matchable']);
		$this->assertNull($array['match']['on']['sourceIdentifier']);
		$this->assertNull($array['provenance']['readAt']);
	}//end testARecordWithoutForeignIdIsNotMatchableInItsArray()
}//end class
