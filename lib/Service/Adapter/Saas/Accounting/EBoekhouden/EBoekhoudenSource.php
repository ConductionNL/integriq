<?php

/**
 * Integriq EBoekhoudenSource.
 *
 * An e-Boekhouden.nl administration as a read-only accounting source, mapped
 * to the normalised import exchange shape shillinq's auditfile parser uses.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden;

use OCA\Integriq\Service\Adapter\Saas\Accounting\AccountingSourceInterface;
use OCA\Integriq\Service\Adapter\Saas\Accounting\Cursor;
use OCA\Integriq\Service\Adapter\Saas\Accounting\MutationPage;

/**
 * e-Boekhouden ledgers, relations, mutations and balances (REQ-ACS-001, REQ-ACS-003, REQ-ACS-005).
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-delivers-the-import-exchange-shape-req-acs-001
 */
class EBoekhoudenSource implements AccountingSourceInterface {

	public const SOURCE = 'e-boekhouden';

	/**
	 * Ledger categories that are profit and loss; every other category is a balance account.
	 */
	private const PROFIT_AND_LOSS = ['VW'];

	/**
	 * Mutation types whose `ledgerId` is the counter-ledger, with the side that ledger takes:
	 * +1 debit (invoice sent, payment received, money received), -1 credit (invoice received,
	 * payment sent, money sent). Type 7, a general journal entry, has signed rows and no counter-ledger.
	 */
	private const COUNTER_LEDGER_SIDE = ['1' => -1, '2' => 1, '3' => 1, '4' => -1, '5' => 1, '6' => -1];

	/**
	 * Ledger code by remote ledger id, filled on first use.
	 *
	 * @var array<int,string>|null
	 */
	private ?array $ledgerCodes = null;

	/**
	 * Constructor.
	 *
	 * @param EBoekhoudenClient $client         The read-only client.
	 * @param string            $administration A stable name for the administration, used in sourceRef.
	 */
	public function __construct(
		private readonly EBoekhoudenClient $client,
		private readonly string $administration,
	) {
	}//end __construct()

	/**
	 * {@inheritDoc}
	 *
	 * @return array<int,array<string,string>>
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-delivers-the-import-exchange-shape-req-acs-001
	 */
	public function ledgerAccounts(): array {
		$accounts = [];
		foreach ($this->client->all(path: '/v1/ledger') as $ledger) {
			$type = 'B';
			if (in_array(($ledger['category'] ?? ''), self::PROFIT_AND_LOSS, true) === true) {
				$type = 'P';
			}

			$accounts[] = $this->withRef(
				kind: 'ledger',
				id: (string) ($ledger['id'] ?? ''),
				record: [
					'code' => (string) ($ledger['code'] ?? ''),
					'name' => (string) ($ledger['description'] ?? ''),
					'rgsCode' => '',
					'type' => $type,
				]
			);
		}

		return $accounts;
	}//end ledgerAccounts()

	/**
	 * {@inheritDoc}
	 *
	 * The list answers only id, type and code, so each relation's detail is read.
	 * e-Boekhouden's type is Business/Private, not customer/supplier, so `type` stays empty.
	 *
	 * @return array<int,array<string,string>>
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-delivers-the-import-exchange-shape-req-acs-001
	 */
	public function relations(): array {
		$relations = [];
		foreach ($this->client->all(path: '/v1/relation') as $item) {
			$id     = (string) ($item['id'] ?? '');
			$detail = $this->client->get(path: '/v1/relation/'.rawurlencode($id));
			$relations[] = $this->withRef(
				kind: 'relation',
				id: $id,
				record: [
					'code' => (string) ($detail['code'] ?? ($item['code'] ?? '')),
					'name' => (string) ($detail['name'] ?? ''),
					'kvk' => (string) ($detail['companyRegistrationNumber'] ?? ''),
					'vat' => (string) ($detail['vatNumber'] ?? ''),
					'email' => (string) ($detail['emailAddress'] ?? ''),
					'phone' => (string) ($detail['phoneNumber'] ?? ''),
					'type' => '',
				]
			);
		}

		return $relations;
	}//end relations()

	/**
	 * {@inheritDoc}
	 *
	 * Reads every mutation with an id above the cursor (`id[gt]`), in id order, and
	 * maps each detail to one balanced transaction. The sign rules of types 1..6, and
	 * keeping VAT on the row's ledger instead of a VAT ledger, are provisional until recorded from a test administration (design D6), so every
	 * such mutation carries a `sign-rule-unverified` warning.
	 *
	 * @param Cursor $cursor Where the previous pull ended.
	 *
	 * @return MutationPage
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-pulls-are-incremental-and-idempotent-req-acs-003
	 */
	public function mutationsAfter(Cursor $cursor): MutationPage {
		$items = $this->client->all(path: '/v1/mutation', query: ['id[gt]' => $cursor->lastId]);
		usort($items, static fn (array $a, array $b): int => ((int) $a['id']) <=> ((int) $b['id']));

		$mutations = [];
		$findings  = [];
		$lastId    = $cursor->lastId;
		foreach ($items as $item) {
			$id     = (int) ($item['id'] ?? 0);
			$detail = $this->client->get(path: '/v1/mutation/'.$id);
			$mapped = $this->transaction(mutation: $detail);
			$mutations[] = $mapped['transaction'];
			$findings    = array_merge($findings, $mapped['findings']);
			$lastId      = max($lastId, $id);
		}

		return new MutationPage(mutations: $mutations, next: new Cursor(lastId: $lastId), complete: true, findings: $findings);
	}//end mutationsAfter()

	/**
	 * {@inheritDoc}
	 *
	 * @param string $from First day, Y-m-d.
	 * @param string $to   Last day, Y-m-d, inclusive.
	 *
	 * @return array<string,float>
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-a-reconciliation-report-compares-trial-balances-per-period-req-acs-005
	 */
	public function balances(string $from, string $to): array {
		$answer   = $this->client->get(path: '/v1/ledger/balances', query: ['from' => $from, 'to' => $to]);
		$balances = [];
		foreach (($answer['items'] ?? []) as $row) {
			$balances[(string) ($row['code'] ?? '')] = round((float) ($row['balance'] ?? 0), 2);
		}

		return $balances;
	}//end balances()

	/**
	 * Map one mutation detail to a balanced transaction.
	 *
	 * @param array<string,mixed> $mutation The `GET /v1/mutation/{id}` answer.
	 *
	 * @return array{transaction:array<string,mixed>,findings:array<int,array<string,mixed>>}
	 */
	private function transaction(array $mutation): array {
		$id       = (string) ($mutation['id'] ?? '');
		$type     = (string) ($mutation['type'] ?? '');
		$exVat    = strtoupper((string) ($mutation['inExVat'] ?? '')) === 'EX';
		$side     = (self::COUNTER_LEDGER_SIDE[$type] ?? null);
		$lines    = [];
		$findings = [];
		$total    = 0.0;
		foreach (($mutation['rows'] ?? []) as $row) {
			$amount = (float) ($row['amount'] ?? 0);
			if ($exVat === true) {
				$amount += (float) ($row['vatAmount'] ?? 0);
			}

			$amount = round($amount, 2);
			if ($side !== null) {
				// The rows take the side opposite the counter-ledger.
				$amount = -$side * $amount;
			}

			$total  += $amount;
			$lines[] = $this->line(ledgerId: (int) ($row['ledgerId'] ?? 0), amount: $amount);
		}

		if ($side !== null) {
			$lines[]    = $this->line(ledgerId: (int) ($mutation['ledgerId'] ?? 0), amount: round(-$total, 2));
			$total      = 0.0;
			$findings[] = [
				'severity' => 'warning',
				'code' => 'sign-rule-unverified',
				'message' => 'The debit/credit side and VAT split of this mutation type are provisional until recorded from a test administration.',
				'context' => ['mutation' => $id, 'type' => $type],
			];
		}

		if (abs(round($total, 2)) >= 0.005) {
			$findings[] = [
				'severity' => 'error',
				'code' => 'unbalanced-mutation',
				'message' => 'The rows of this mutation do not balance.',
				'context' => ['mutation' => $id, 'difference' => round($total, 2)],
			];
		}

		$transaction = $this->withRef(
			kind: 'mutation',
			id: $id,
			record: [
				'transactionId' => (string) ($mutation['entryNumber'] ?? $id),
				'date' => (string) ($mutation['date'] ?? ''),
				'description' => (string) ($mutation['description'] ?? ''),
				'invoiceNumber' => (string) ($mutation['invoiceNumber'] ?? ''),
				'lines' => $lines,
			]
		);

		return ['transaction' => $transaction, 'findings' => $findings];
	}//end transaction()

	/**
	 * One journal line on a ledger: positive is debit, negative is credit.
	 *
	 * @param int   $ledgerId Remote ledger id.
	 * @param float $amount   Signed amount.
	 *
	 * @return array{accountCode:string,amount:float,amountType:string}
	 */
	private function line(int $ledgerId, float $amount): array {
		$amountType = 'D';
		if ($amount < 0) {
			$amountType = 'C';
		}

		return ['accountCode' => $this->ledgerCode(ledgerId: $ledgerId), 'amount' => abs($amount), 'amountType' => $amountType];
	}//end line()

	/**
	 * The ledger code of a remote ledger id; the id itself when the ledger is unknown.
	 *
	 * @param int $ledgerId Remote ledger id.
	 *
	 * @return string
	 */
	private function ledgerCode(int $ledgerId): string {
		if ($this->ledgerCodes === null) {
			$this->ledgerCodes = [];
			foreach ($this->client->all(path: '/v1/ledger') as $ledger) {
				$this->ledgerCodes[(int) ($ledger['id'] ?? 0)] = (string) ($ledger['code'] ?? '');
			}
		}

		return ($this->ledgerCodes[$ledgerId] ?? ('id:'.$ledgerId));
	}//end ledgerCode()

	/**
	 * Add sourceRef and a content hash of the record.
	 *
	 * @param string              $kind   ledger, relation or mutation.
	 * @param string              $id     Remote id.
	 * @param array<string,mixed> $record The mapped record.
	 *
	 * @return array<string,mixed>
	 */
	private function withRef(string $kind, string $id, array $record): array {
		$record['hash']      = hash('sha256', (string) json_encode($record));
		$record['sourceRef'] = self::SOURCE.':'.$this->administration.':'.$kind.':'.$id;

		return $record;
	}//end withRef()
}//end class
