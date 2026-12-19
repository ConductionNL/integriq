<?php

/**
 * Accounting Source Pull Service
 *
 * Serves AccountingSourcePullRequestedEvent: resolves the calling app's
 * declared connection to its linked source, checks that it is an enabled
 * accounting source, opens it through the credential broker and reads one
 * page. Every outcome is a page or a structured refusal; the API token never
 * leaves the adapter.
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
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-a-sibling-app-reads-an-accounting-source-through-a-typed-command-req-acs-006
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Adapter\Saas\Accounting;

use OCA\Integriq\EventListener\ConnectionCallService;
use OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden\EBoekhoudenClient;
use OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden\EBoekhoudenSourceFactory;

/**
 * Reads one page of an app's accounting source.
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-a-sibling-app-reads-an-accounting-source-through-a-typed-command-req-acs-006
 */
class AccountingSourcePullService {

	/**
	 * The `auth` of a source the e-Boekhouden adapter reads.
	 *
	 * @var string
	 */
	public const EBOEKHOUDEN_AUTH = 'eboekhouden-session';

	/**
	 * The linked source is not an accounting source.
	 *
	 * @var string
	 */
	public const NOT_AN_ACCOUNTING_SOURCE = 'not-an-accounting-source';

	/**
	 * The linked source is disabled.
	 *
	 * @var string
	 */
	public const SOURCE_DISABLED = 'source-disabled';

	/**
	 * The source cannot deliver a part that was asked.
	 *
	 * @var string
	 */
	public const UNSUPPORTED = 'unsupported';

	/**
	 * Constructor.
	 *
	 * @param ConnectionCallService        $connections Resolves an app's declared connection to its linked source.
	 * @param EBoekhoudenSourceFactory     $eBoekhouden Opens an e-Boekhouden source through the credential broker.
	 * @param AccountingSourcePullLog|null $pullLog     Keeps the cursor and the latest pulls on the source.
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-a-sibling-app-reads-an-accounting-source-through-a-typed-command-req-acs-006
	 */
	public function __construct(
		private readonly ConnectionCallService $connections,
		private readonly EBoekhoudenSourceFactory $eBoekhouden,
		private readonly ?AccountingSourcePullLog $pullLog=null,
	) {
	}//end __construct()

	/**
	 * One page of the app's accounting source, or the refusal.
	 *
	 * @param string $app           The calling app id.
	 * @param string $connectionKey The declared connection key.
	 * @param int    $cursor        The highest remote mutation id the app holds.
	 * @param string $periodFrom    First day of the balance period, or empty.
	 * @param string $periodTo      Last day of the balance period, or empty.
	 *
	 * @return array<string,mixed> The page, or array{refusal:array{code:string,reason:string}}.
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-a-sibling-app-reads-an-accounting-source-through-a-typed-command-req-acs-006
	 */
	public function pull(string $app, string $connectionKey, int $cursor=0, string $periodFrom='', string $periodTo=''): array {
		$linked = $this->connections->linkedSource(app: $app, connectionKey: $connectionKey);
		if (isset($linked['refusal']) === true) {
			return $linked;
		}

		$data    = $linked['source']->getObject();
		$refusal = self::sourceRefusal(data: $data, title: (string) $linked['title']);
		if ($refusal !== null) {
			return $refusal;
		}

		try {
			$answer = $this->read(data: $data, cursor: max(0, $cursor), periodFrom: $periodFrom, periodTo: $periodTo);
		} catch (AccountingSourceException $e) {
			$answer = self::refusal(code: $e->reason, reason: $e->getMessage());
		} catch (UnsupportedBySource $e) {
			$answer = self::refusal(code: self::UNSUPPORTED, reason: $e->getMessage());
		}

		$this->pullLog?->record(source: $linked['source'], data: $data, entry: self::logEntry(app: $app, cursor: $cursor, answer: $answer));

		return $answer;
	}//end pull()

	/**
	 * What the source keeps of one pull. A balances-only read (cursor past every id) moves no cursor.
	 *
	 * @param string              $app    The calling app id.
	 * @param int                 $cursor The cursor asked for.
	 * @param array<string,mixed> $answer The page or the refusal.
	 *
	 * @return array<string,mixed>
	 */
	private static function logEntry(string $app, int $cursor, array $answer): array {
		if (isset($answer['refusal']) === true) {
			return ['app' => $app, 'cursor' => $cursor, 'outcome' => 'refused', 'code' => (string) $answer['refusal']['code']];
		}

		// A balances-only read asks past every id; it reads no mutations and moves no cursor.
		$asked = $cursor;
		$next  = (int) $answer['nextCursor'];
		if ($cursor === PHP_INT_MAX) {
			$asked = null;
			$next  = null;
		}

		return [
			'app'        => $app,
			'cursor'     => $asked,
			'nextCursor' => $next,
			'mutations'  => count((array) $answer['mutations']),
			'findings'   => count((array) $answer['findings']),
			'outcome'    => 'ok',
		];
	}//end logEntry()

	/**
	 * Open the source and read one page.
	 *
	 * @param array<string,mixed> $data       The linked source's fields.
	 * @param int                 $cursor     The cursor.
	 * @param string              $periodFrom First day of the balance period, or empty.
	 * @param string              $periodTo   Last day of the balance period, or empty.
	 *
	 * @return array<string,mixed>
	 *
	 * @throws AccountingSourceException When the source cannot be opened or read.
	 */
	private function read(array $data, int $cursor, string $periodFrom, string $periodTo): array {
		$configuration = (array) ($data['configuration'] ?? []);
		$location      = trim((string) ($data['location'] ?? ''));
		if ($location === '') {
			$location = EBoekhoudenClient::BASE_URL;
		}

		$source = $this->eBoekhouden->create(
			credentialId: (string) ($configuration['authentication']['credentialId'] ?? ''),
			administration: (string) ($configuration['administration'] ?? ($data['slug'] ?? '')),
			baseUrl: $location
		);

		$page     = $source->mutationsAfter(cursor: new Cursor(lastId: $cursor));
		$balances = [];
		if ($periodFrom !== '' && $periodTo !== '') {
			$balances = $source->balances(from: $periodFrom, to: $periodTo);
		}

		return [
			'sourceSlug'     => (string) ($data['slug'] ?? ''),
			'ledgerAccounts' => $source->ledgerAccounts(),
			'relations'      => $source->relations(),
			'mutations'      => $page->mutations,
			'nextCursor'     => $page->next->lastId,
			'complete'       => $page->complete,
			'findings'       => $page->findings,
			'balances'       => $balances,
		];
	}//end read()

	/**
	 * The refusal for a linked source this command cannot read, or null.
	 *
	 * @param array<string,mixed> $data  The linked source's fields.
	 * @param string              $title The connection's title.
	 *
	 * @return array{refusal:array{code:string,reason:string}}|null
	 */
	private static function sourceRefusal(array $data, string $title): ?array {
		if (($data['auth'] ?? '') !== self::EBOEKHOUDEN_AUTH) {
			return self::refusal(
				code: self::NOT_AN_ACCOUNTING_SOURCE,
				reason: sprintf('The connection "%s" is not linked to an accounting source.', $title)
			);
		}

		if (($data['isEnabled'] ?? false) !== true) {
			return self::refusal(
				code: self::SOURCE_DISABLED,
				reason: sprintf('The accounting source of the connection "%s" is disabled.', $title)
			);
		}

		return null;
	}//end sourceRefusal()

	/**
	 * A structured refusal.
	 *
	 * @param string $code   The code.
	 * @param string $reason The reason.
	 *
	 * @return array{refusal:array{code:string,reason:string}}
	 */
	private static function refusal(string $code, string $reason): array {
		return ['refusal' => ['code' => $code, 'reason' => $reason]];
	}//end refusal()
}//end class
