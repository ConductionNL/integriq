<?php

/**
 * Unit tests for SettlementMapper.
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
 * @link https://www.conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Payment;

use OCA\Integriq\Exception\PaymentProviderException;
use OCA\Integriq\Service\Payment\SettlementMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A provider settlement is reported once, with its transactions and the fees that remain.
 *
 * @spec openspec/specs/live-payment-providers/spec.md#requirement-every-provider-settlement-is-reported-once-with-its-transactions-req-lpp-008
 */
final class SettlementMapperTest extends TestCase {

	/**
	 * Gross, refunds, chargebacks and net are reported, and the fees are what is left over.
	 *
	 * @return void
	 */
	public function testMapReportsTotalsAndDerivesTheFees(): void {
		$report = (new SettlementMapper())->map(
			settlement: ['id' => 'stl_1', 'reference' => 'REF-1', 'settledAt' => '2026-12-01', 'amount' => ['value' => '585.49', 'currency' => 'EUR']],
			payments: [['id' => 'tr_1', 'amount' => ['value' => '500.00']], ['id' => 'tr_2', 'amount' => ['value' => '112.40']]],
			refunds: [['id' => 're_1', 'paymentId' => 'tr_1', 'amount' => ['value' => '-4.00']]],
			chargebacks: [['id' => 'cb_1', 'paymentId' => 'tr_2', 'amount' => ['value' => '-22.85']]]
		);

		$this->assertSame(expected: 'REF-1', actual: $report['settlementReference']);
		$this->assertSame(expected: '2026-12-01', actual: $report['settledAt']);
		$this->assertSame(expected: 'EUR', actual: $report['currency']);
		$this->assertSame(expected: '612.40', actual: $report['amountGross']);
		$this->assertSame(expected: '4.00', actual: $report['amountRefunds']);
		$this->assertSame(expected: '22.85', actual: $report['amountChargebacks']);
		$this->assertSame(expected: '585.49', actual: $report['amountNet']);
		// 612.40 - 4.00 - 22.85 - 585.49 = 0.06 left for the provider.
		$this->assertSame(expected: '0.06', actual: $report['amountFees']);
	}//end testMapReportsTotalsAndDerivesTheFees()

	/**
	 * Every row becomes one signed line that names its payment.
	 *
	 * @return void
	 */
	public function testMapListsOneSignedLinePerRow(): void {
		$report = (new SettlementMapper())->map(
			settlement: ['id' => 'stl_2', 'amount' => ['value' => '90.00', 'currency' => 'EUR']],
			payments: [['id' => 'tr_1', 'amount' => ['value' => '100.00']]],
			refunds: [['id' => 're_1', 'paymentId' => 'tr_1', 'amount' => ['value' => '5.00']]],
			chargebacks: [['id' => 'cb_1', 'paymentId' => 'tr_1', 'amount' => ['value' => '-5.00']]]
		);

		$this->assertSame(
			expected: [
				['providerPaymentId' => 'tr_1', 'type' => 'payment', 'amount' => '100.00', 'fee' => '0.00'],
				['providerPaymentId' => 'tr_1', 'type' => 'refund', 'amount' => '-5.00', 'fee' => '0.00'],
				['providerPaymentId' => 'tr_1', 'type' => 'chargeback', 'amount' => '-5.00', 'fee' => '0.00'],
			],
			actual: $report['transactions']
		);
		// Without a reference the settlement id is the reference; the sign of a provider amount never matters.
		$this->assertSame(expected: 'stl_2', actual: $report['settlementReference']);
		$this->assertSame(expected: '5.00', actual: $report['amountRefunds']);
		$this->assertSame(expected: '0.00', actual: $report['amountFees']);
	}//end testMapListsOneSignedLinePerRow()

	/**
	 * An empty settlement reports zeros and no transactions.
	 *
	 * @return void
	 */
	public function testMapOfAnEmptySettlementIsAllZero(): void {
		$report = (new SettlementMapper())->map(settlement: [], payments: [], refunds: [], chargebacks: []);

		$this->assertSame(expected: '', actual: $report['settlementReference']);
		$this->assertSame(expected: '', actual: $report['currency']);
		$this->assertSame(expected: '0.00', actual: $report['amountGross']);
		$this->assertSame(expected: '0.00', actual: $report['amountFees']);
		$this->assertSame(expected: '0.00', actual: $report['amountNet']);
		$this->assertSame(expected: [], actual: $report['transactions']);
	}//end testMapOfAnEmptySettlementIsAllZero()

	/**
	 * A provider amount that is not a decimal number is refused.
	 *
	 * @return void
	 */
	public function testMapRefusesAnAmountThatIsNotADecimal(): void {
		$this->expectException(exception: PaymentProviderException::class);
		$this->expectExceptionMessage(message: '"12,50"');

		(new SettlementMapper())->map(
			settlement: ['amount' => ['value' => '0']],
			payments: [['id' => 'tr_1', 'amount' => ['value' => '12,50']]],
			refunds: [],
			chargebacks: []
		);
	}//end testMapRefusesAnAmountThatIsNotADecimal()

	/**
	 * Decimal strings convert to integer cents, with one, two or no decimals.
	 *
	 * @param string $text  The decimal string.
	 * @param int    $cents The expected cents.
	 *
	 * @return void
	 */
	#[DataProvider('amounts')]
	public function testToCentsReadsDecimalStrings(string $text, int $cents): void {
		$this->assertSame(expected: $cents, actual: (new SettlementMapper())->toCents(value: $text));
	}//end testToCentsReadsDecimalStrings()

	/**
	 * Amounts and their cents.
	 *
	 * @return array<string, array{string, int}>
	 */
	public static function amounts(): array {
		return [
			'whole'        => ['12', 1200],
			'one decimal'  => ['612.4', 61240],
			'two decimals' => ['612.40', 61240],
			'negative'     => ['-22.85', -2285],
			'padded'       => ['  7.05 ', 705],
			'zero'         => ['0', 0],
		];
	}//end amounts()

	/**
	 * Text that is not a decimal with at most two decimals is refused.
	 *
	 * @param string $text The bad value.
	 *
	 * @return void
	 */
	#[DataProvider('badAmounts')]
	public function testToCentsRefusesWhatIsNotADecimal(string $text): void {
		$this->expectException(exception: PaymentProviderException::class);

		(new SettlementMapper())->toCents(value: $text);
	}//end testToCentsRefusesWhatIsNotADecimal()

	/**
	 * Values that are no decimal amount.
	 *
	 * @return array<string, array{string}>
	 */
	public static function badAmounts(): array {
		return [
			'three decimals' => ['1.234'],
			'comma'          => ['1,5'],
			'empty'          => [''],
			'text'           => ['abc'],
			'plus sign'      => ['+5.00'],
		];
	}//end badAmounts()

	/**
	 * Cents convert back to a two-decimal string, with the sign kept.
	 *
	 * @return void
	 */
	public function testToDecimalWritesTwoDecimals(): void {
		$mapper = new SettlementMapper();

		$this->assertSame(expected: '585.49', actual: $mapper->toDecimal(cents: 58549));
		$this->assertSame(expected: '-22.85', actual: $mapper->toDecimal(cents: -2285));
		$this->assertSame(expected: '0.05', actual: $mapper->toDecimal(cents: 5));
		$this->assertSame(expected: '0.00', actual: $mapper->toDecimal(cents: 0));
		$this->assertSame(expected: '-0.07', actual: $mapper->toDecimal(cents: -7));
	}//end testToDecimalWritesTwoDecimals()
}//end class
