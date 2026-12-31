<?php

/**
 * Unit tests for RecordWrite.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Objecten
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/specs/objecten-api-facade/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Objecten;

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

use Error;
use OCA\Integriq\Service\Objecten\RecordWrite;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A RecordWrite carries one write of the Objecten facade exactly as it was given and cannot be changed.
 */
#[CoversClass(RecordWrite::class)]
class RecordWriteTest extends TestCase {

	/**
	 * Every value passed in is read back unchanged.
	 *
	 * @return void
	 */
	public function testItCarriesTheWriteItWasGiven(): void {
		$write = new RecordWrite(
			type: 'melding',
			uuid: 'u-1',
			body: ['record' => ['data' => ['title' => 'Kapotte lamp']]],
			principal: 'alice',
			baseUrl: 'https://example.test/objects',
			action: 'update',
		);

		$this->assertSame('melding', $write->type);
		$this->assertSame('u-1', $write->uuid);
		$this->assertSame(['record' => ['data' => ['title' => 'Kapotte lamp']]], $write->body);
		$this->assertSame('alice', $write->principal);
		$this->assertSame('https://example.test/objects', $write->baseUrl);
		$this->assertSame('update', $write->action);
	}//end testItCarriesTheWriteItWasGiven()

	/**
	 * A create has no uuid yet, and that stays null.
	 *
	 * @return void
	 */
	public function testACreateKeepsItsUuidNull(): void {
		$write = new RecordWrite(type: 'melding', uuid: null, body: [], principal: 'alice', baseUrl: '/objects', action: 'create');

		$this->assertNull($write->uuid);
		$this->assertSame('create', $write->action);
		$this->assertSame([], $write->body);
	}//end testACreateKeepsItsUuidNull()

	/**
	 * The write is read-only once built.
	 *
	 * @return void
	 */
	public function testTheWriteCannotBeChangedAfterConstruction(): void {
		$write = new RecordWrite(type: 'melding', uuid: null, body: [], principal: 'alice', baseUrl: '/objects', action: 'create');

		$this->expectException(Error::class);
		$write->action = 'delete';
	}//end testTheWriteCannotBeChangedAfterConstruction()
}//end class
