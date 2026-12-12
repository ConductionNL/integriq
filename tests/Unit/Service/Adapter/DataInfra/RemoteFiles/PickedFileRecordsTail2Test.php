<?php

/**
 * Tail coverage tests for PickedFileRecords.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\PickedFileRecords;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A CSV file without a header row is refused.
 */
#[CoversClass(PickedFileRecords::class)]
final class PickedFileRecordsTail2Test extends TestCase {

	/**
	 * An empty CSV, or one whose first line is blank, has no header row.
	 *
	 * @return void
	 */
	public function testCsvWithoutHeaderRowIsRefused(): void {
		foreach (['', "\xEF\xBB\xBF", "\nname,age\n"] as $content) {
			try {
				(new PickedFileRecords())->read('people.csv', $content, []);
				$this->fail('Expected a RemoteFileException.');
			} catch (RemoteFileException $e) {
				$this->assertSame('"people.csv" has no header row.', $e->getMessage());
			}
		}
	}//end testCsvWithoutHeaderRowIsRefused()
}//end class
