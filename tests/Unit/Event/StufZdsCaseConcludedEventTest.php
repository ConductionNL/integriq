<?php

/**
 * Unit tests for StufZdsCaseConcludedEvent: the terminal outcome of a StUF-ZDS
 * case message reaches the asking app with every field it was raised with.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-messages-are-a-cross-app-command
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Event;

use OCA\Integriq\Event\StufZdsCaseConcludedEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Each getter returns its own constructor argument.
 */
#[CoversClass(StufZdsCaseConcludedEvent::class)]
final class StufZdsCaseConcludedEventTest extends TestCase {

	/**
	 * A successful creeerZaak reports its app, correlation id, attempts and result.
	 *
	 * @return void
	 */
	public function testASuccessfulOutcomeCarriesEveryField(): void {
		$result = [
			'success'            => true,
			'referentienummer'   => 'REF-42',
			'messageId'          => 'msg-7',
			'caseIdentification' => 'ZAAK-2026-0001',
			'fout'               => null,
		];
		$event  = new StufZdsCaseConcludedEvent(
			sourceApp: 'dossiq',
			correlationId: 'corr-123',
			operation: 'creeerZaak',
			attempts: 2,
			result: $result,
		);

		self::assertInstanceOf(expected: Event::class, actual: $event);
		self::assertSame(expected: 'dossiq', actual: $event->getSourceApp());
		self::assertSame(expected: 'corr-123', actual: $event->getCorrelationId());
		self::assertSame(expected: 'creeerZaak', actual: $event->getOperation());
		self::assertSame(expected: 2, actual: $event->getAttempts());
		self::assertSame(expected: $result, actual: $event->getResult());
	}//end testASuccessfulOutcomeCarriesEveryField()

	/**
	 * A failed vrijBericht keeps its error in the result and its own operation.
	 *
	 * @return void
	 */
	public function testAFailedOutcomeKeepsItsError(): void {
		$event = new StufZdsCaseConcludedEvent(
			sourceApp: 'pipelinq',
			correlationId: 'corr-9',
			operation: 'vrijBericht',
			attempts: 5,
			result: ['success' => false, 'fout' => 'StUF058: zaak onbekend'],
		);

		self::assertSame(expected: 'pipelinq', actual: $event->getSourceApp());
		self::assertSame(expected: 'corr-9', actual: $event->getCorrelationId());
		self::assertSame(expected: 'vrijBericht', actual: $event->getOperation());
		self::assertSame(expected: 5, actual: $event->getAttempts());
		self::assertFalse(condition: $event->getResult()['success']);
		self::assertSame(expected: 'StUF058: zaak onbekend', actual: $event->getResult()['fout']);
	}//end testAFailedOutcomeKeepsItsError()
}//end class
