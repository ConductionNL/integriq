<?php

/**
 * The retour reader turns one retour envelope into a plain status update and refuses an envelope it cannot tie to a message.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Stuf
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/rod-adapter/spec.md#requirement-req-003-duo-acknowledgement-and-signaalcode-translation-to-a-typed-event
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Stuf;

use OCA\Integriq\Service\Stuf\RetourAcknowledgementReader;
use OCA\Integriq\Service\Stuf\RetourEnvelopeRefusedException;
use OCA\Integriq\Service\Stuf\StufXmlParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(RetourAcknowledgementReader::class)]
class RetourAcknowledgementReaderTest extends TestCase {

	/**
	 * The reader under test, on the real XXE-hardened parser.
	 *
	 * @return RetourAcknowledgementReader
	 */
	private function reader(): RetourAcknowledgementReader {
		return new RetourAcknowledgementReader(xmlParser: new StufXmlParser());
	}//end reader()

	/**
	 * Signaalcode 0 is accepted, and the kenmerk and omschrijving are trimmed.
	 *
	 * @return void
	 */
	public function testAnAcceptedRetourIsReadWithItsDescription(): void {
		$xml = '<retour><stuurgegevens><kenmerk>  MSG-1 </kenmerk><signaalcode> 0 </signaalcode></stuurgegevens>'
			.'<body><omschrijving>  Verwerkt  </omschrijving></body></retour>';

		self::assertSame(
			expected: ['kenmerk' => 'MSG-1', 'signaalcode' => '0', 'signaalOmschrijving' => 'Verwerkt', 'accepted' => true],
			actual: $this->reader()->read(xml: $xml)
		);
	}//end testAnAcceptedRetourIsReadWithItsDescription()

	/**
	 * Any other signaalcode is not accepted; a missing body or blank omschrijving gives null.
	 *
	 * @return void
	 */
	public function testARejectedRetourWithoutBodyHasNoDescription(): void {
		$rejected = $this->reader()->read(xml: '<retour><stuurgegevens><kenmerk>MSG-2</kenmerk><signaalcode>12</signaalcode></stuurgegevens></retour>');
		self::assertSame(expected: '12', actual: $rejected['signaalcode']);
		self::assertFalse(condition: $rejected['accepted']);
		self::assertNull(actual: $rejected['signaalOmschrijving']);

		$blank = $this->reader()->read(
			xml: '<retour><stuurgegevens><kenmerk>MSG-3</kenmerk></stuurgegevens><body><omschrijving>   </omschrijving></body></retour>'
		);
		self::assertSame(expected: '', actual: $blank['signaalcode']);
		self::assertFalse(condition: $blank['accepted']);
		self::assertNull(actual: $blank['signaalOmschrijving']);
	}//end testARejectedRetourWithoutBodyHasNoDescription()

	/**
	 * Envelopes the reader must refuse, with the reason it gives.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function refusedEnvelopes(): array {
		$missing = 'Retour envelope is missing stuurgegevens.kenmerk — refusing to resolve an unrelated message.';

		return [
			'empty'         => ['   ', 'Retour envelope is empty.'],
			'malformed'     => ['<retour><stuurgegevens>', 'Retour envelope is not well-formed XML.'],
			'no kenmerk'    => ['<retour><stuurgegevens><signaalcode>0</signaalcode></stuurgegevens></retour>', $missing],
			'blank kenmerk' => ['<retour><stuurgegevens><kenmerk>  </kenmerk></stuurgegevens></retour>', $missing],
		];
	}//end refusedEnvelopes()

	/**
	 * An empty, malformed or unreferenced envelope is refused with its own reason.
	 *
	 * @param string $xml     The envelope.
	 * @param string $message The expected reason.
	 *
	 * @return void
	 */
	#[DataProvider('refusedEnvelopes')]
	public function testAnEnvelopeItCannotTieToAMessageIsRefused(string $xml, string $message): void {
		$this->expectException(exception: RetourEnvelopeRefusedException::class);
		$this->expectExceptionMessage(message: $message);

		$this->reader()->read(xml: $xml);
	}//end testAnEnvelopeItCannotTieToAMessageIsRefused()
}//end class
