<?php

/**
 * Integriq contract page writer.
 *
 * Commits a page of synchronization contracts in one bulk call and, when that
 * call fails, contract by contract, so one contract the database refuses no
 * longer costs the whole page (and with it the whole run). Retrying is safe:
 * every contract was claimed with its target uuid before the object was
 * written, so a retry can only update that same contract.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://integriq.app
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Commits a page of contracts: in bulk, else one by one.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
 */
class ContractPageWriter {

	/**
	 * Constructor.
	 *
	 * @param SynchronizationContractServiceInterface $contracts The contract store.
	 * @param IL10N                                   $l10n      Translator for the failure reasons.
	 * @param LoggerInterface                         $logger    Logs the fallback to one by one.
	 */
	public function __construct(
		private readonly SynchronizationContractServiceInterface $contracts,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Persist the page's contracts; return the ones that could not be saved.
	 *
	 * @param array<int, array> $payloads  The contract payloads; each carries its `uuid`.
	 * @param string            $reference The authored synchronization reference.
	 *
	 * @return array<string, FlowNodeException> Contract uuid => why it was not committed.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
	 */
	public function persist(array $payloads, string $reference): array {
		if ($payloads === []) {
			return [];
		}

		try {
			$this->contracts->persistBulk(contracts: $payloads);
			return [];
		} catch (Throwable $exception) {
			$this->logger->warning(
				'[openconnector.contract-commit] The bulk contract upsert failed; committing one by one.',
				['file' => __FILE__, 'line' => __LINE__, 'synchronization' => $reference, 'error' => $exception->getMessage()]
			);
		}

		$failed = [];
		foreach ($payloads as $payload) {
			try {
				$this->contracts->persistBulk(contracts: [$payload]);
			} catch (Throwable $exception) {
				$failed[(string)$payload['uuid']] = $this->failure(payload: $payload, reference: $reference, cause: $exception);
			}
		}

		return $failed;
	}//end persist()

	/**
	 * Why one contract was not committed, naming its source object.
	 *
	 * @param array     $payload   The contract payload.
	 * @param string    $reference The authored synchronization reference.
	 * @param Throwable $cause     The database's refusal.
	 *
	 * @return FlowNodeException The failure.
	 */
	private function failure(array $payload, string $reference, Throwable $cause): FlowNodeException {
		return new FlowNodeException(
			message: $this->l10n->t(
				'The contract for source object "%1$s" of synchronization "%2$s" could not be committed: %3$s',
				[(string)($payload['originId'] ?? ''), $reference, $cause->getMessage()]
			),
			details: ['kind' => 'contract', 'synchronization' => $reference, 'originId' => ($payload['originId'] ?? null)],
			previous: $cause
		);
	}//end failure()
}//end class
