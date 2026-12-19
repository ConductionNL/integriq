<?php

/**
 * Accounting Source Pull Log
 *
 * Keeps an accounting source's cursor and its latest pulls on the source
 * itself, under `configuration.pullState`: the highest mutation id read, and
 * the last ten pulls with their outcome. The connection settings screen reads
 * it. Bookkeeping only: a failure to write never fails the pull.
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

use DateTimeImmutable;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes the cursor and the latest pulls onto the accounting source.
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-a-sibling-app-reads-an-accounting-source-through-a-typed-command-req-acs-006
 */
class AccountingSourcePullLog {

	/**
	 * How many pulls the source keeps.
	 *
	 * @var int
	 */
	public const KEEP = 10;

	/**
	 * Constructor.
	 *
	 * @param ObjectService   $objectService Saves the source.
	 * @param LoggerInterface $logger        Records a write that failed.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The source's fields with one pull added to its pull state.
	 *
	 * @param array<string,mixed> $data  The source's fields.
	 * @param array<string,mixed> $entry The pull: app, cursor, nextCursor, mutations, findings, outcome, code.
	 * @param DateTimeImmutable   $now   The time of the pull.
	 *
	 * @return array<string,mixed>
	 *
	* @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-a-sibling-app-reads-an-accounting-source-through-a-typed-command-req-acs-006
	 */
	public static function withPull(array $data, array $entry, DateTimeImmutable $now): array {
		$configuration = (array) ($data['configuration'] ?? []);
		$state         = (array) ($configuration['pullState'] ?? []);
		$cursor        = (int) ($state['cursor'] ?? 0);
		if (($entry['outcome'] ?? '') === 'ok' && ($entry['nextCursor'] ?? null) !== null) {
			$cursor = max($cursor, (int) ($entry['nextCursor'] ?? 0));
		}

		$history = array_values((array) ($state['history'] ?? []));
		array_unshift($history, array_merge(['at' => $now->format('c')], $entry));

		$configuration['pullState'] = [
			'cursor'     => $cursor,
			'lastPullAt' => $now->format('c'),
			'history'    => array_slice($history, 0, self::KEEP),
		];
		$data['configuration'] = $configuration;

		return $data;
	}//end withPull()

	/**
	 * Record one pull on the source.
	 *
	 * @param ObjectEntity        $source The source.
	 * @param array<string,mixed> $data   The source's fields as read for this pull.
	 * @param array<string,mixed> $entry  The pull.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess)
	 *
	* @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-a-sibling-app-reads-an-accounting-source-through-a-typed-command-req-acs-006
	 */
	public function record(ObjectEntity $source, array $data, array $entry): void {
		try {
			// System write, unscoped: bookkeeping on a source the calling app already reached through its declared connection.
			$this->objectService->saveObject(
				object: self::withPull(data: $data, entry: $entry, now: new DateTimeImmutable()),
				options: RegisterSave::options(register: 'integriq', schema: 'source', uuid: $source->getUuid()),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			$this->logger->warning('Integriq: the accounting-source pull could not be recorded', ['exception' => $e::class]);
		}
	}//end record()
}//end class
