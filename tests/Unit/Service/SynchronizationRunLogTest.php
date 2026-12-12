<?php

/**
 * The synchronization run log value object.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use DateTime;
use OCA\Integriq\Service\SynchronizationRunLog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Hydration, persistence marking and serialisation.
 */
#[CoversClass(SynchronizationRunLog::class)]
final class SynchronizationRunLogTest extends TestCase {

	/**
	 * An `id` alone is mirrored onto `uuid`; dates are parsed, a bad one becomes null.
	 *
	 * @return void
	 */
	public function testHydrateMirrorsTheIdAndParsesDates(): void {
		$created = new DateTime('2026-12-01T10:00:00+00:00');
		$log = (new SynchronizationRunLog())->hydrate(
			[
				'id' => 'abc-1',
				'userId' => '',
				'message' => 'done',
				'result' => ['objects' => 2],
				'size' => 10,
				'created' => $created,
				'expires' => 'not a date at all',
			]
		);

		$this->assertSame('abc-1', $log->getId());
		$this->assertSame('abc-1', $log->getUuid());
		$this->assertSame(10, $log->getSize());

		$serialised = $log->jsonSerialize();
		$this->assertNull($serialised['userId']);
		$this->assertSame($created->format('c'), $serialised['created']);
		$this->assertNull($serialised['expires']);
		$this->assertSame(['objects' => 2], $serialised['result']);
	}//end testHydrateMirrorsTheIdAndParsesDates()

	/**
	 * A date string parses, and a non-string non-date value becomes null.
	 *
	 * @return void
	 */
	public function testHydrateParsesADateString(): void {
		$log = (new SynchronizationRunLog())->hydrate(['created' => '2026-12-01T10:00:00+00:00', 'expires' => 12345]);

		$serialised = $log->jsonSerialize();
		$this->assertSame('2026-12-01T10:00:00+00:00', $serialised['created']);
		$this->assertNull($serialised['expires']);
	}//end testHydrateParsesADateString()

	/**
	 * markPersisted() adopts the stored identifiers and flags the log.
	 *
	 * @return void
	 */
	public function testMarkPersistedAdoptsTheStoredIdentifiers(): void {
		$log = new SynchronizationRunLog();
		$this->assertFalse($log->isPersisted());

		$log->markPersisted(['id' => 7, 'uuid' => 'u-7']);

		$this->assertTrue($log->isPersisted());
		$this->assertSame('7', $log->getId());
		$this->assertSame('u-7', $log->getUuid());

		$log->setExpires(new DateTime('2027-01-01T00:00:00+00:00'));
		$this->assertSame('2027-01-01T00:00:00+00:00', $log->jsonSerialize()['expires']);
	}//end testMarkPersistedAdoptsTheStoredIdentifiers()
}//end class
