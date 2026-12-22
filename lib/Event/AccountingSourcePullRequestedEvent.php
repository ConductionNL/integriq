<?php

/**
 * Accounting Source Pull Requested Event
 *
 * Typed cross-app command (ADR-041): a sibling app, such as shillinq, reads one
 * page of an accounting source through a connection it declared. integriq
 * answers in the event with the staged structure or a structured refusal.
 *
 * @category Event
 * @package  OCA\Integriq\Event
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
 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Event;

use OCP\EventDispatcher\Event;

/**
 * Command: "give me the next page of my accounting source".
 *
 * The result carries ledgerAccounts, relations, mutations, nextCursor,
 * complete, findings and, when a period was asked, balances. A handled event
 * is never left empty and never carries a credential.
 *
 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
 */
class AccountingSourcePullRequestedEvent extends Event {

	use CommandAnswer;

	/**
	 * The page reads the ledgers, the relations and the mutations.
	 *
	 * @var string
	 */
	public const READS_ALL = 'all';

	/**
	 * The page reads the mutations only: the caller already holds the ledgers and relations.
	 *
	 * @var string
	 */
	public const READS_MUTATIONS = 'mutations';

	/**
	 * Constructor.
	 *
	 * @param string $sourceApp     The calling app id, for example `shillinq`.
	 * @param string $connectionKey The app's declared connection key, for example `bookkeeping`.
	 * @param int    $cursor        The highest remote mutation id the app already holds; 0 for none.
	 * @param string $periodFrom    First day of the period to read balances for, Y-m-d; empty for none.
	 * @param string $periodTo      Last day, inclusive, Y-m-d; empty for none.
	 * @param string $correlationId Caller-generated id, for the caller's own bookkeeping.
	 * @param int    $pageLimit     The most mutations the page holds; 0 for the source's own page size.
	 * @param string $reads         What the page reads: READS_ALL, or READS_MUTATIONS for a later page of a
	 *                              batch that already holds the ledgers and relations.
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
	 */
	public function __construct(
		private readonly string $sourceApp,
		private readonly string $connectionKey,
		private readonly int $cursor=0,
		private readonly string $periodFrom='',
		private readonly string $periodTo='',
		private readonly string $correlationId='',
		private readonly int $pageLimit=0,
		private readonly string $reads=self::READS_ALL,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The calling app id.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
	 */
	public function getSourceApp(): string {
		return $this->sourceApp;
	}//end getSourceApp()

	/**
	 * The declared connection key.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
	 */
	public function getConnectionKey(): string {
		return $this->connectionKey;
	}//end getConnectionKey()

	/**
	 * The highest remote mutation id the app already holds.
	 *
	 * @return int
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
	 */
	public function getCursor(): int {
		return $this->cursor;
	}//end getCursor()

	/**
	 * First day of the balance period, or empty.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
	 */
	public function getPeriodFrom(): string {
		return $this->periodFrom;
	}//end getPeriodFrom()

	/**
	 * Last day of the balance period, or empty.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
	 */
	public function getPeriodTo(): string {
		return $this->periodTo;
	}//end getPeriodTo()

	/**
	 * The caller's correlation id.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
	 */
	public function getCorrelationId(): string {
		return $this->correlationId;
	}//end getCorrelationId()

	/**
	 * The most mutations the page holds, or 0 for the source's own page size.
	 *
	 * @return int
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
	 */
	public function getPageLimit(): int {
		return max(0, $this->pageLimit);
	}//end getPageLimit()

	/**
	 * Whether the page also reads the ledgers and relations: false only for READS_MUTATIONS.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
	 */
	public function readsMasterData(): bool {
		return $this->reads !== self::READS_MUTATIONS;
	}//end readsMasterData()

	/**
	 * The page asked for, as AccountingSourcePullService::pull() takes it.
	 *
	 * @return array{connection: string, cursor: int, periodFrom: string, periodTo: string, pageLimit: int, masterData: bool}
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
	 */
	public function page(): array {
		return [
			'connection' => $this->connectionKey,
			'cursor'     => $this->cursor,
			'periodFrom' => $this->periodFrom,
			'periodTo'   => $this->periodTo,
			'pageLimit'  => $this->getPageLimit(),
			'masterData' => $this->readsMasterData(),
		];
	}//end page()

	/**
	 * Record the pulled page and mark the request handled.
	 *
	 * @param array<string,mixed> $page ledgerAccounts, relations, mutations, nextCursor, complete, findings, balances.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
	 */
	public function setPage(array $page): void {
		$this->answer(result: $page);
	}//end setPage()
}//end class
