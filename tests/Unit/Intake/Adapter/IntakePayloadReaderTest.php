<?php

/**
 * The shared reading of intake payloads.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Intake\Adapter
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Intake\Adapter;

use OCA\Integriq\Intake\Adapter\IntakeFileNaming;
use OCA\Integriq\Intake\Adapter\IntakePayloadReader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * mapOrEmpty() and decodeFiles().
 */
#[CoversClass(IntakePayloadReader::class)]
#[UsesClass(IntakeFileNaming::class)]
class IntakePayloadReaderTest extends TestCase {

	/**
	 * A map passes through; anything else is an empty map.
	 *
	 * @return void
	 */
	public function testMapOrEmpty(): void {
		$this->assertSame(['a' => 1], IntakePayloadReader::mapOrEmpty(['a' => 1]));
		$this->assertSame([], IntakePayloadReader::mapOrEmpty('text'));
		$this->assertSame([], IntakePayloadReader::mapOrEmpty(null));
	}//end testMapOrEmpty()

	/**
	 * Files are decoded with defaults for a missing name and type, and entries that are not maps are skipped.
	 *
	 * @return void
	 */
	public function testDecodeFilesSkipsEntriesThatAreNotMaps(): void {
		$files = IntakePayloadReader::decodeFiles(
			[
				'not-a-file',
				['contentBase64' => base64_encode('hello')],
				['name' => 'brief.pdf', 'mime' => 'application/pdf', 'contentBase64' => base64_encode('%PDF')],
			],
			new IntakeFileNaming(nameFormat: 'bijlage-%d.bin', mime: 'application/octet-stream')
		);

		$this->assertSame(
			[
				['name' => 'bijlage-2.bin', 'mime' => 'application/octet-stream', 'size' => 5, 'content' => 'hello'],
				['name' => 'brief.pdf', 'mime' => 'application/pdf', 'size' => 4, 'content' => '%PDF'],
			],
			$files
		);
		$this->assertSame([], IntakePayloadReader::decodeFiles(null, new IntakeFileNaming(nameFormat: 'x-%d', mime: 'text/plain')));
	}//end testDecodeFilesSkipsEntriesThatAreNotMaps()
}//end class
