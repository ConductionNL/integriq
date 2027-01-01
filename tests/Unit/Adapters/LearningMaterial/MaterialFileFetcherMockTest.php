<?php

/**
 * MaterialFileFetcherMock: the recorded bytes, typed as the record names the file.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

namespace OCA\Integriq\Tests\Unit\Adapters\LearningMaterial;

use OCA\Integriq\Adapters\LearningMaterial\MaterialFileFetcher;
use OCA\Integriq\Adapters\LearningMaterial\MaterialFileFetcherMock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The recorded fetcher stands in for the HTTP one in the demo and the tests.
 *
 * @spec openspec/specs/edurep-source/spec.md#requirement-an-open-file-of-a-record-is-fetched-for-a-copy
 */
#[CoversClass(MaterialFileFetcherMock::class)]
final class MaterialFileFetcherMockTest extends TestCase {

	/**
	 * It is a file fetcher, so it can be bound where the HTTP fetcher is.
	 *
	 * @return void
	 */
	public function testItIsAMaterialFileFetcher(): void {
		$this->assertInstanceOf(MaterialFileFetcher::class, new MaterialFileFetcherMock());
	}//end testItIsAMaterialFileFetcher()

	/**
	 * Every address answers the same recorded bytes, typed as the record names the file.
	 *
	 * @return void
	 */
	public function testItAnswersTheRecordedBytesInTheNamedFormat(): void {
		$fetcher = new MaterialFileFetcherMock();

		$this->assertSame(
			['content' => MaterialFileFetcherMock::CONTENT, 'mimeType' => 'text/html'],
			$fetcher->fetch('https://example.org/les.html', 'text/html')
		);
		$this->assertSame(
			['content' => MaterialFileFetcherMock::CONTENT, 'mimeType' => 'application/vnd.ms-powerpoint'],
			$fetcher->fetch('https://other.example/slides.ppt', 'application/vnd.ms-powerpoint')
		);
	}//end testItAnswersTheRecordedBytesInTheNamedFormat()

	/**
	 * A record that names no format gets a PDF, which the recorded bytes are.
	 *
	 * @return void
	 */
	public function testAFileWithoutAFormatIsAPdf(): void {
		$file = (new MaterialFileFetcherMock())->fetch('https://example.org/les', '');

		$this->assertSame('application/pdf', $file['mimeType']);
		$this->assertStringStartsWith('%PDF-1.4', $file['content']);
		$this->assertStringEndsWith("%%EOF\n", $file['content']);
	}//end testAFileWithoutAFormatIsAPdf()
}//end class
