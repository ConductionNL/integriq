<?php

/**
 * Unit tests for LetterFields: the fields of one Berichtenbox letter.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Adapters\Berichtenbox
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Adapters\Berichtenbox;

use OCA\Integriq\Adapters\Berichtenbox\LetterFields;
use PHPUnit\Framework\TestCase;

/**
 * The sender and type are set at construction; the rest starts empty.
 */
class LetterFieldsTest extends TestCase {

	public function testSenderAndTypeAreKeptAndTheRestIsEmpty(): void {
		$fields = new LetterFields(senderOin: '00000001234567890000', berichtType: 'aanslag');
		$this->assertSame('00000001234567890000', $fields->senderOin);
		$this->assertSame('aanslag', $fields->berichtType);
		foreach (['batchId', 'berichtId', 'created', 'bsn', 'subject', 'text', 'reference'] as $field) {
			$this->assertSame('', $fields->{$field}, $field);
		}

	}//end testSenderAndTypeAreKeptAndTheRestIsEmpty()
}//end class
