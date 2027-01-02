<?php

/**
 * Tests for IBabsAttachmentTarget.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\IBabsAttachmentTarget;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * The attachment target carries the source, the endpoint and the create result unchanged.
 *
 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-upload-bijlagen-linked-to-vergaderstuk
 */
class IBabsAttachmentTargetTest extends TestCase {

	/**
	 * The values given are the values read back, a missing endpoint included.
	 *
	 * @return void
	 */
	public function testItKeepsWhatItIsGiven(): void {
		$source = $this->createStub(ObjectEntity::class);
		$created = ['success' => true, 'message' => 'ok', 'vergaderstukId' => 'doc-1', 'uploaded' => []];

		$target = new IBabsAttachmentTarget($source, '/api/v1/organisations/o/documents/doc-1/attachments', $created);
		$this->assertSame($source, $target->source);
		$this->assertSame('/api/v1/organisations/o/documents/doc-1/attachments', $target->endpoint);
		$this->assertSame($created, $target->created);

		$this->assertNull((new IBabsAttachmentTarget($source, null, $created))->endpoint);

	}//end testItKeepsWhatItIsGiven()
}//end class
