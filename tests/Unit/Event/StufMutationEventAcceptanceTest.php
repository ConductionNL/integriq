<?php

/**
 * Unit tests for the StufMutationEvent contract, through StufCaseMutationEvent.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Event;

use OCA\Integriq\Event\StufCaseMutationEvent;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Integriq\Event\StufMutationEvent
 */
class StufMutationEventAcceptanceTest extends TestCase {

	public function testCarriesTheKennisgevingItWasBuiltFrom(): void {
		$operation = ['action' => 'create'];
		$event     = new StufCaseMutationEvent('src-1', 'REF-9', 'T', ['zaakidentificatie' => 'Z-1'], $operation);

		$this->assertSame('src-1', $event->getSourceId());
		$this->assertSame('REF-9', $event->getReferentienummer());
		$this->assertSame('T', $event->getMutatiesoort());
		$this->assertSame(['zaakidentificatie' => 'Z-1'], $event->getFields());
		$this->assertSame($operation, $event->getOperation());
	}//end testCarriesTheKennisgevingItWasBuiltFrom()

	public function testOperationDefaultsToEmpty(): void {
		$event = new StufCaseMutationEvent('src-1', 'REF-9', '', []);

		$this->assertSame('', $event->getMutatiesoort());
		$this->assertSame([], $event->getOperation());
	}//end testOperationDefaultsToEmpty()

	public function testAcceptRecordsTheAnsweringAppAndIdentification(): void {
		$event = new StufCaseMutationEvent('src-1', 'REF-9', 'W', []);
		$this->assertFalse($event->isAnswered());

		$event->accept('pipelinq', 'Z-42');

		$this->assertTrue($event->isAnswered());
		$this->assertSame('pipelinq', $event->getAnsweredBy());
		$this->assertSame(['identification' => 'Z-42'], $event->getAnswer());
		$this->assertTrue($event->isPropagationStopped());
	}//end testAcceptRecordsTheAnsweringAppAndIdentification()

	public function testTheFirstAcceptWins(): void {
		$event = new StufCaseMutationEvent('src-1', 'REF-9', 'W', []);

		$event->accept('pipelinq', 'Z-1');
		$event->accept('dossiq', 'Z-2');

		$this->assertSame('pipelinq', $event->getAnsweredBy());
		$this->assertSame(['identification' => 'Z-1'], $event->getAnswer());
	}//end testTheFirstAcceptWins()

	public function testAnAppOtherThanTheOwningAppCannotAccept(): void {
		$event = new StufCaseMutationEvent('src-1', 'REF-9', 'E', []);
		$event->restrictToApp('dossiq');

		$event->accept('pipelinq', 'Z-1');
		$this->assertFalse($event->isAnswered());

		$event->accept('dossiq', 'Z-2');
		$this->assertSame('dossiq', $event->getAnsweredBy());
	}//end testAnAppOtherThanTheOwningAppCannotAccept()
}//end class
