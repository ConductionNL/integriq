<?php

/**
 * Key every opt-out stored under a bare BSN as the hashed BSN a send looks up.
 *
 * An opt-out recorded without a channel kept a nine-digit address as given,
 * while a digital-post send keys a BSN as `bsn:<hmac>`. Such a row never
 * stopped a letter, and it held the BSN in the clear, as did its log entries.
 * RecipientKey now hashes it on the way in; this step fixes the rows already
 * written. When the hashed key is already taken by another row for the same
 * wish, the row changed last decides the state and the plain row goes.
 *
 * @category Migration
 * @package  OCA\Integriq\Migration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/berichtenbox-client/specs/digital-post-adapter/spec.md#requirement-opt-out-and-category-rules-run-first-and-do-not-change-req-dpa-014
 */

declare(strict_types=1);

namespace OCA\Integriq\Migration;

use Closure;
use OCA\Integriq\Db\OptOut;
use OCA\Integriq\Db\OptOutLogMapper;
use OCA\Integriq\Db\OptOutMapper;
use OCA\Integriq\Outbound\Identity\RecipientKeyInterface;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Throwable;

/**
 * Re-keys the opt-out rows and log entries stored under a bare BSN.
 *
 * Idempotent: a hashed address is never read again.
 *
 * @spec openspec/changes/berichtenbox-client/specs/digital-post-adapter/spec.md#requirement-opt-out-and-category-rules-run-first-and-do-not-change-req-dpa-014
 */
class Version2Date20261206120000 extends SimpleMigrationStep {

	/**
	 * A bare BSN: nine digits, nothing else.
	 *
	 * @var string
	 */
	private const BSN = '/^\d{9}$/';

	/**
	 * Rows read per page.
	 *
	 * @var int
	 */
	private const PAGE = 500;

	/**
	 * Constructor.
	 *
	 * @param OptOutMapper          $mapper The opt-out rows.
	 * @param OptOutLogMapper       $log    The opt-out log.
	 * @param RecipientKeyInterface $keys   Hashes a BSN as a send keys it.
	 */
	public function __construct(
		private readonly OptOutMapper $mapper,
		private readonly OptOutLogMapper $log,
		private readonly RecipientKeyInterface $keys,
	) {

	}//end __construct()

	/**
	 * Re-key the rows, then the log entries.
	 *
	 * @param IOutput $output        The output.
	 * @param Closure $schemaClosure Returns the schema.
	 * @param array   $options       The options.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) -- the signature is SimpleMigrationStep's.
	 *
	 * @spec openspec/changes/berichtenbox-client/specs/digital-post-adapter/spec.md#requirement-opt-out-and-category-rules-run-first-and-do-not-change-req-dpa-014
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$changed = 0;
		foreach ($this->bareBsnRows() as $row) {
			try {
				$this->rekey(row: $row);
				$changed++;
			} catch (Throwable $exception) {
				$output->warning('Opt-out ' . $row->getId() . ' kept its plain address: ' . $exception->getMessage());
			}
		}

		$entries = 0;
		foreach ($this->log->findPlainAddresses() as $address) {
			if (preg_match(self::BSN, trim($address)) === 1) {
				$entries += $this->log->rewriteAddress(from: $address, to: $this->keys->hashBsn(bsn: $address));
			}
		}

		$output->info('Opt-outs re-keyed from a bare BSN: ' . $changed . ', log entries: ' . $entries);

	}//end postSchemaChange()

	/**
	 * Every row whose address is a bare BSN, read in pages before any is changed.
	 *
	 * @return list<OptOut> The rows.
	 */
	private function bareBsnRows(): array {
		$rows = [];
		$offset = 0;
		do {
			$page = $this->mapper->findPage(limit: self::PAGE, offset: $offset);
			$full = (count($page) === self::PAGE);
			foreach ($page as $row) {
				if (preg_match(self::BSN, trim((string)$row->getAddress())) === 1) {
					$rows[] = $row;
				}
			}

			$offset += self::PAGE;
		} while ($full === true);

		return $rows;

	}//end bareBsnRows()

	/**
	 * Give one row the hashed BSN, or fold it into the row that already has that key.
	 *
	 * @param OptOut $row The row with a bare BSN.
	 *
	 * @return void
	 */
	private function rekey(OptOut $row): void {
		$row->setAddress($this->keys->hashBsn(bsn: trim((string)$row->getAddress())));
		$row->assignDedupeKey();

		$taken = $this->mapper->findByKey(dedupeKey: $row->getDedupeKey());
		if ($taken === null) {
			$this->mapper->update($row);
			return;
		}

		$this->keepNewer(taken: $taken, row: $row);
		$this->mapper->delete($row);

	}//end rekey()

	/**
	 * Copy a row's state onto the row that already holds its key when the row is newer.
	 *
	 * @param OptOut $taken The row that holds the dedupe key.
	 * @param OptOut $row   The row being rekeyed.
	 *
	 * @return void
	 */
	private function keepNewer(OptOut $taken, OptOut $row): void {
		if ((int)$row->getUpdatedAt() <= (int)$taken->getUpdatedAt()) {
			return;
		}

		$taken->setState((string)$row->getState());
		$taken->setWithdrawnAt($row->getWithdrawnAt());
		$taken->setUpdatedAt((int)$row->getUpdatedAt());
		$this->mapper->update($taken);

	}//end keepNewer()
}//end class
