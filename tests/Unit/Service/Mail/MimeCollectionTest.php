<?php

/**
 * A mime collection starts empty and holds the parts collected from one message.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Mail
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/mail-intake/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Mail;

use OCA\Integriq\Service\Mail\MimeCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The starting state of the parts collected from one message.
 */
#[CoversClass(MimeCollection::class)]
final class MimeCollectionTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	public function testItStartsWithNoBodiesAndNoAttachments(): void {
		$collection = new MimeCollection();

		$this->assertSame(expected: '', actual: $collection->text);
		$this->assertSame(expected: '', actual: $collection->html);
		$this->assertSame(expected: [], actual: $collection->attachments);
	}//end testItStartsWithNoBodiesAndNoAttachments()

	public function testTwoCollectionsDoNotShareTheirParts(): void {
		$first = new MimeCollection();
		$second = new MimeCollection();
		$first->attachments[] = ['name' => 'a.pdf', 'mime' => 'application/pdf', 'size' => 3, 'content' => 'abc'];
		$first->text .= 'hello';

		$this->assertSame(expected: [], actual: $second->attachments);
		$this->assertSame(expected: '', actual: $second->text);
		$this->assertCount(expectedCount: 1, haystack: $first->attachments);
	}//end testTwoCollectionsDoNotShareTheirParts()
}//end class
