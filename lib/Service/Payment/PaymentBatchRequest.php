<?php

/**
 * Integriq PaymentBatchRequest
 *
 * The validated, normalised form of a batch of outgoing credit transfers a
 * sibling app submits (a payment run): a batch reference, the debtor account,
 * the execution date and at least one line, each with its own reference, a
 * positive amount, a creditor name and a creditor IBAN. Whether an IBAN is
 * valid is the provider's verdict per line, not a reason to refuse the batch;
 * only a missing field refuses it.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Payment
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
 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Payment;

use InvalidArgumentException;

/**
 * A batch of credit transfers, refused on construction when a field is missing.
 *
 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
 */
final class PaymentBatchRequest {

	/**
	 * The fields every line must carry, as text.
	 *
	 * @var list<string>
	 */
	private const LINE_FIELDS = ['lineRef', 'creditorName', 'creditorIban'];

	/**
	 * The normalised lines.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $lines = [];

	/**
	 * Constructor: validates and normalises.
	 *
	 * @param string                      $batchRef      The caller's reference for the batch.
	 * @param string                      $debtorIban    The account the transfers are paid from.
	 * @param string                      $executionDate The requested execution date, Y-m-d.
	 * @param array<int|string, mixed>    $lines         The lines as the caller sent them.
	 *
	 * @throws InvalidArgumentException When the batch or a line misses a field.
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function __construct(
		private readonly string $batchRef,
		private readonly string $debtorIban,
		private readonly string $executionDate,
		array $lines,
	) {
		if (trim($batchRef) === '' || trim($debtorIban) === '') {
			throw new InvalidArgumentException('A payment batch needs `batchRef` and `debtorIban`.');
		}

		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $executionDate) !== 1) {
			throw new InvalidArgumentException('A payment batch needs `executionDate` as Y-m-d.');
		}

		if ($lines === []) {
			throw new InvalidArgumentException('A payment batch needs at least one line.');
		}

		$seen = [];
		foreach (array_values($lines) as $index => $line) {
			$normalised = self::normaliseLine(line: $line, index: $index);
			if (isset($seen[$normalised['lineRef']]) === true) {
				throw new InvalidArgumentException('Line ' . $index . ' repeats `lineRef` "' . $normalised['lineRef'] . '".');
			}

			$seen[$normalised['lineRef']] = true;
			$this->lines[] = $normalised;
		}
	}//end __construct()

	/**
	 * Build a request from an envelope (`batchRef`, `debtorIban`, `executionDate`, `lines`).
	 *
	 * @param array<string, mixed> $payload The envelope.
	 *
	 * @return self
	 *
	 * @throws InvalidArgumentException When the envelope misses a field.
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public static function fromArray(array $payload): self {
		$lines = ($payload['lines'] ?? []);
		if (is_array($lines) === false) {
			$lines = [];
		}

		return new self(
			batchRef: self::text(value: ($payload['batchRef'] ?? '')),
			debtorIban: self::text(value: ($payload['debtorIban'] ?? '')),
			executionDate: self::text(value: ($payload['executionDate'] ?? '')),
			lines: $lines
		);
	}//end fromArray()

	/**
	 * The normalised batch a binding receives.
	 *
	 * @return array{batchRef: string, debtorIban: string, executionDate: string, lines: list<array<string, mixed>>}
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function toArray(): array {
		return [
			'batchRef' => trim($this->batchRef),
			'debtorIban' => self::compactIban(iban: $this->debtorIban),
			'executionDate' => $this->executionDate,
			'lines' => $this->lines,
		];
	}//end toArray()

	/**
	 * Whether an IBAN passes the ISO 13616 mod-97 check.
	 *
	 * @param string $iban The IBAN, spaces allowed.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public static function isValidIban(string $iban): bool {
		$compact = self::compactIban(iban: $iban);
		if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $compact) !== 1) {
			return false;
		}

		$digits = '';
		foreach (str_split(substr($compact, 4) . substr($compact, 0, 4)) as $char) {
			$digits .= (string)(ctype_alpha($char) === true ? (ord($char) - 55) : $char);
		}

		$remainder = 0;
		foreach (str_split($digits, 7) as $chunk) {
			$remainder = (int)(((string)$remainder . $chunk)) % 97;
		}

		return $remainder === 1;
	}//end isValidIban()

	/**
	 * One line, normalised: text fields trimmed, the IBAN compacted, the amount a decimal string.
	 *
	 * @param mixed $line  The line as sent.
	 * @param int   $index Its position, for the message.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws InvalidArgumentException When a field is missing or the amount is not a positive decimal.
	 */
	private static function normaliseLine(mixed $line, int $index): array {
		if (is_array($line) === false) {
			throw new InvalidArgumentException('Line ' . $index . ' is not an object.');
		}

		foreach (self::LINE_FIELDS as $field) {
			if (self::text(value: ($line[$field] ?? '')) === '') {
				throw new InvalidArgumentException('Line ' . $index . ' needs `' . $field . '`.');
			}
		}

		$amount   = ($line['amount'] ?? []);
		$value    = '';
		$currency = '';
		if (is_array($amount) === true) {
			$value    = self::text(value: ($amount['value'] ?? ''));
			$currency = strtoupper(self::text(value: ($amount['currency'] ?? '')));
		}

		if (preg_match('/^\d+(\.\d{1,2})?$/', $value) !== 1 || (float)$value <= 0.0 || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
			throw new InvalidArgumentException('Line ' . $index . ' needs `amount.value` as a positive decimal and `amount.currency`.');
		}

		return [
			'lineRef' => self::text(value: $line['lineRef']),
			'amount' => ['value' => number_format((float)$value, 2, '.', ''), 'currency' => $currency],
			'creditorName' => self::text(value: $line['creditorName']),
			'creditorIban' => self::compactIban(iban: self::text(value: $line['creditorIban'])),
			'creditorBic' => self::text(value: ($line['creditorBic'] ?? '')),
			'remittanceInformation' => self::text(value: ($line['remittanceInformation'] ?? '')),
			'endToEndId' => self::text(value: ($line['endToEndId'] ?? '')),
		];
	}//end normaliseLine()

	/**
	 * A scalar as trimmed text; anything else as ''.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string
	 */
	private static function text(mixed $value): string {
		if (is_scalar($value) === false) {
			return '';
		}

		return trim((string)$value);
	}//end text()

	/**
	 * An IBAN without spaces, upper case.
	 *
	 * @param string $iban The IBAN.
	 *
	 * @return string
	 */
	private static function compactIban(string $iban): string {
		return strtoupper(str_replace(' ', '', trim($iban)));
	}//end compactIban()
}//end class
