<?php

/**
 * PaymentBatchRequest unit tests
 *
 * A batch is refused for a missing field and normalised otherwise; the IBAN
 * check is the ISO 13616 mod-97 check.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Payment
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/live-payment-providers/spec.md#requirement-a-sibling-app-submits-a-payment-batch-through-a-typed-command-req-lpp-011
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Payment;

use InvalidArgumentException;
use OCA\Integriq\Service\Payment\IbanCheck;
use OCA\Integriq\Service\Payment\PaymentBatchRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the batch request.
 */
class PaymentBatchRequestTest extends TestCase {

	/**
	 * A complete envelope.
	 *
	 * @return array<string, mixed>
	 */
	private static function envelope(): array {
		return [
			'batchRef' => ' run-1 ',
			'debtorIban' => 'nl02 abna 0123 4567 89',
			'executionDate' => '2026-12-01',
			'lines' => [
				[
					'lineRef' => 'L1',
					'amount' => ['value' => '12.5', 'currency' => 'eur'],
					'creditorName' => ' Buurthuis ',
					'creditorIban' => 'NL91 ABNA 0417 1643 00',
				],
			],
		];
	}//end envelope()

	/**
	 * A complete envelope is normalised: trimmed, IBANs compacted, amounts with two decimals.
	 *
	 * @return void
	 */
	public function testACompleteBatchIsNormalised(): void {
		$batch = PaymentBatchRequest::fromArray(payload: self::envelope())->toArray();

		$this->assertSame(expected: 'run-1', actual: $batch['batchRef']);
		$this->assertSame(expected: 'NL02ABNA0123456789', actual: $batch['debtorIban']);
		$this->assertSame(
			expected: [
				'lineRef' => 'L1',
				'amount' => ['value' => '12.50', 'currency' => 'EUR'],
				'creditorName' => 'Buurthuis',
				'creditorIban' => 'NL91ABNA0417164300',
				'creditorBic' => '',
				'remittanceInformation' => '',
				'endToEndId' => '',
			],
			actual: $batch['lines'][0]
		);
	}//end testACompleteBatchIsNormalised()

	/**
	 * Every incomplete envelope the batch refuses.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function incompleteBatches(): array {
		$base  = self::envelope();
		$cases = [];

		$cases['no lines']          = [array_merge($base, ['lines' => []])];
		$cases['no batch ref']      = [array_merge($base, ['batchRef' => ''])];
		$cases['no debtor']         = [array_merge($base, ['debtorIban' => ''])];
		$cases['bad date']          = [array_merge($base, ['executionDate' => '01-12-2026'])];
		$line = $base['lines'][0];
		$cases['zero amount']       = [array_merge($base, ['lines' => [array_merge($line, ['amount' => ['value' => '0', 'currency' => 'EUR']])]])];
		$cases['negative amount']   = [array_merge($base, ['lines' => [array_merge($line, ['amount' => ['value' => '-5', 'currency' => 'EUR']])]])];
		$cases['three decimals']    = [array_merge($base, ['lines' => [array_merge($line, ['amount' => ['value' => '1.005', 'currency' => 'EUR']])]])];
		$cases['no creditor']       = [array_merge($base, ['lines' => [array_merge($base['lines'][0], ['creditorName' => ''])]])];
		$cases['no creditor iban']  = [array_merge($base, ['lines' => [array_merge($base['lines'][0], ['creditorIban' => ''])]])];
		$cases['repeated line ref'] = [array_merge($base, ['lines' => [$base['lines'][0], $base['lines'][0]]])];
		$cases['line not object']   = [array_merge($base, ['lines' => ['L1']])];

		return $cases;
	}//end incompleteBatches()

	/**
	 * An incomplete batch is refused before it reaches a provider.
	 *
	 * @param array<string, mixed> $payload The envelope.
	 *
	 * @return void
	 */
	#[DataProvider('incompleteBatches')]
	public function testAnIncompleteBatchIsRefused(array $payload): void {
		$this->expectException(exception: InvalidArgumentException::class);
		PaymentBatchRequest::fromArray(payload: $payload);
	}//end testAnIncompleteBatchIsRefused()

	/**
	 * The IBAN check accepts valid IBANs and refuses a wrong check digit or shape.
	 *
	 * @return void
	 */
	public function testTheIbanCheckIsMod97(): void {
		$check = new IbanCheck();
		$this->assertTrue(condition: $check->passes(iban: 'NL91ABNA0417164300'));
		$this->assertTrue(condition: $check->passes(iban: 'de89 3704 0044 0532 0130 00'));
		$this->assertTrue(condition: $check->passes(iban: 'GB82WEST12345698765432'));
		$this->assertFalse(condition: $check->passes(iban: 'NL91ABNA0417164301'));
		$this->assertFalse(condition: $check->passes(iban: 'NL91'));
		$this->assertFalse(condition: $check->passes(iban: ''));
	}//end testTheIbanCheckIsMod97()

	/**
	 * Lines that are not a list count as no lines at all.
	 *
	 * @return void
	 */
	public function testLinesThatAreNotAListCountAsNoLines(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage('A payment batch needs at least one line.');
		PaymentBatchRequest::fromArray(payload: array_merge(self::envelope(), ['lines' => 'L1']));
	}//end testLinesThatAreNotAListCountAsNoLines()

	/**
	 * A batch reference that is not a scalar reads as empty and is refused.
	 *
	 * @return void
	 */
	public function testANonScalarBatchRefReadsAsEmpty(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage('A payment batch needs `batchRef` and `debtorIban`.');
		PaymentBatchRequest::fromArray(payload: array_merge(self::envelope(), ['batchRef' => ['B1']]));
	}//end testANonScalarBatchRefReadsAsEmpty()
}//end class
