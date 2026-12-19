<?php

/**
 * Integriq AccountingSourceInterface.
 *
 * The read-only accounting-source contract: an accounting package's book in the normalised import exchange shape.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Adapter\Saas\Accounting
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

namespace OCA\Integriq\Service\Adapter\Saas\Accounting;

/**
 * A read-only accounting package (REQ-ACS-001).
 *
 * Every record carries `sourceRef` = "<source>:<administration>:<kind>:<remote id>".
 * A package that cannot deliver a part throws UnsupportedBySource.
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-delivers-the-import-exchange-shape-req-acs-001
 */
interface AccountingSourceInterface {

	/**
	 * The ledger accounts: code, name, rgsCode, type (B balance / P profit and loss), sourceRef.
	 *
	 * @return array<int,array<string,string>>
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-delivers-the-import-exchange-shape-req-acs-001
	 */
	public function ledgerAccounts(): array;

	/**
	 * The relations: code, name, kvk, vat, email, phone, type, sourceRef.
	 *
	 * @return array<int,array<string,string>>
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-delivers-the-import-exchange-shape-req-acs-001
	 */
	public function relations(): array;

	/**
	 * One page of mutations after the cursor.
	 *
	 * @param Cursor $cursor Where the previous page ended.
	 *
	 * @return MutationPage
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-pulls-are-incremental-and-idempotent-req-acs-003
	 */
	public function mutationsAfter(Cursor $cursor): MutationPage;

	/**
	 * Ledger balances over a period, keyed by ledger code.
	 *
	 * @param string $from First day, Y-m-d.
	 * @param string $to   Last day, Y-m-d, inclusive.
	 *
	 * @return array<string,float>
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-a-reconciliation-report-compares-trial-balances-per-period-req-acs-005
	 */
	public function balances(string $from, string $to): array;
}//end interface
