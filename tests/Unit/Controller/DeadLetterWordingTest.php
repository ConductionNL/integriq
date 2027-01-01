<?php

/**
 * Tests for DeadLetterWording, the translated sentences of a dead-letter controller.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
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

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\DeadLetterWording;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-bulk-replay-and-discard-for-sync-item-dead-letters-req-dlr-011
 */
class DeadLetterWordingTest extends TestCase {

	/**
	 * Both sentences are kept as given, each in its own field.
	 *
	 * @return void
	 */
	public function testKeepsEachSentenceInItsOwnField(): void {
		$wording = new DeadLetterWording(notFound: 'No such dead letter', idsNotAList: 'ids must be a list');

		$this->assertSame(expected: 'No such dead letter', actual: $wording->notFound);
		$this->assertSame(expected: 'ids must be a list', actual: $wording->idsNotAList);
	}//end testKeepsEachSentenceInItsOwnField()

	/**
	 * The sentences cannot be replaced once the wording is built.
	 *
	 * @return void
	 */
	public function testSentencesAreReadonly(): void {
		$wording = new DeadLetterWording(notFound: 'a', idsNotAList: 'b');

		$this->expectException(exception: \Error::class);
		$wording->notFound = 'changed';
	}//end testSentencesAreReadonly()
}//end class
