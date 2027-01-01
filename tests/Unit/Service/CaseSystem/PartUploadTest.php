<?php

/**
 * Unit tests for PartUpload.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\\CaseSystem
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/changes/archive/2026-12-06-connectors-case-system-document-delivery/specs/case-system-document-delivery/spec.md#requirement-a-filinq-delivery-becomes-a-document-in-the-case-system-req-csd-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\CaseSystem;

use OCA\Integriq\Service\CaseSystem\DocumentFile;
use OCA\Integriq\Service\CaseSystem\PartUpload;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The file and the lock travel together while the parts are sent.
 */
#[CoversClass(PartUpload::class)]
#[UsesClass(DocumentFile::class)]
class PartUploadTest extends TestCase {

	/**
	 * The file and the lock of the create answer come back as given.
	 *
	 * @return void
	 */
	public function testItPairsTheFileWithTheLockFromTheCreateAnswer(): void {
		$file = new DocumentFile(sourceId: 's-1', content: 'abc', filename: 'a.pdf');

		$upload = new PartUpload(file: $file, lock: 'lock-9');

		$this->assertSame(expected: $file, actual: $upload->file);
		$this->assertSame(expected: 'lock-9', actual: $upload->lock);
	}//end testItPairsTheFileWithTheLockFromTheCreateAnswer()
}//end class
