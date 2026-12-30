<?php

/**
 * The value carriers of the StUF messages, the mail parts and the S3 locations, and two refusal exceptions.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/endpoint-runtime/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Exception\SessionLoginException;
use OCA\Integriq\Service\Adapter\DataInfra\S3Location;
use OCA\Integriq\Service\Mail\MimeCollection;
use OCA\Integriq\Service\Stuf\RetourEnvelopeRefusedException;
use OCA\Integriq\Service\StufFault;
use OCA\Integriq\Service\StufZkn\Stuurgegevens;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Each carrier hands back what it was built with, and its optional parts start empty.
 *
 * @covers \OCA\Integriq\Exception\SessionLoginException
 * @covers \OCA\Integriq\Service\Adapter\DataInfra\S3Location
 * @covers \OCA\Integriq\Service\Mail\MimeCollection
 * @covers \OCA\Integriq\Service\Stuf\RetourEnvelopeRefusedException
 * @covers \OCA\Integriq\Service\StufFault
 * @covers \OCA\Integriq\Service\StufZkn\Stuurgegevens
 */
class StufAndStorageCarriersTest extends TestCase {
	/**
	 * A StUF fault starts with no description or place.
	 *
	 * @return void
	 */
	public function testStufFaultStartsWithoutDescriptionOrPlace(): void {
		$fault = new StufFault(berichtcode: 'Fo01', code: 'StUF058');

		$this->assertSame(expected: 'Fo01', actual: $fault->berichtcode);
		$this->assertSame(expected: 'StUF058', actual: $fault->code);
		$this->assertSame(expected: '', actual: $fault->omschrijving);
		$this->assertNull(actual: $fault->plek);
	}

	/**
	 * The stuurgegevens keep the message code, reference, both parties and the tail.
	 *
	 * @return void
	 */
	public function testStuurgegevensKeepsAllParts(): void {
		$data = new Stuurgegevens(
			berichtcode: 'Lk01',
			referentienummer: 'R-1',
			zender: ['organisatie' => 'A'],
			ontvanger: ['organisatie' => 'B'],
			tail: ['tijdstip' => '2026'],
		);

		$this->assertSame(expected: 'Lk01', actual: $data->berichtcode);
		$this->assertSame(expected: 'R-1', actual: $data->referentienummer);
		$this->assertSame(expected: ['organisatie' => 'A'], actual: $data->zender);
		$this->assertSame(expected: ['organisatie' => 'B'], actual: $data->ontvanger);
		$this->assertSame(expected: ['tijdstip' => '2026'], actual: $data->tail);
	}

	/**
	 * A mime collection starts empty and collects text, html and attachments.
	 *
	 * @return void
	 */
	public function testMimeCollectionStartsEmptyAndCollects(): void {
		$parts = new MimeCollection();

		$this->assertSame(expected: '', actual: $parts->text);
		$this->assertSame(expected: '', actual: $parts->html);
		$this->assertSame(expected: [], actual: $parts->attachments);

		$parts->text          = 'hello';
		$parts->attachments[] = 'a.pdf';
		$this->assertSame(expected: 'hello', actual: $parts->text);
		$this->assertSame(expected: ['a.pdf'], actual: $parts->attachments);
	}

	/**
	 * An S3 location keeps its bucket and key.
	 *
	 * @return void
	 */
	public function testS3LocationKeepsBucketAndKey(): void {
		$location = new S3Location(bucket: 'archive', key: '2026/12/a.pdf');

		$this->assertSame(expected: 'archive', actual: $location->bucket);
		$this->assertSame(expected: '2026/12/a.pdf', actual: $location->key);
	}

	/**
	 * The two refusal exceptions are runtime exceptions that keep their message.
	 *
	 * @return void
	 */
	public function testRefusalExceptionsKeepTheirMessage(): void {
		$login  = new SessionLoginException(message: 'login refused');
		$retour = new RetourEnvelopeRefusedException(message: 'envelope refused');

		$this->assertInstanceOf(expected: RuntimeException::class, actual: $login);
		$this->assertSame(expected: 'login refused', actual: $login->getMessage());
		$this->assertInstanceOf(expected: RuntimeException::class, actual: $retour);
		$this->assertSame(expected: 'envelope refused', actual: $retour->getMessage());
	}
}
