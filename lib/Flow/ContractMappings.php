<?php

/**
 * Integriq contract-step mapping helpers.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The two mappings `openconnector.contract` can name: `hashMapping`, run on
 * the value before it is hashed (the legacy `mapHashObject()`), and `mapping`,
 * the target mapping whose edit re-maps unchanged objects (the legacy
 * `mappingUnchangedSince()`). Kept apart from the node so the node stays a
 * page loop.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Service\MappingServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Resolves and applies the contract step's mappings.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */
final class ContractMappings {

	/**
	 * Constructor.
	 *
	 * @param MappingServiceInterface|null $mappingService The mapping engine, null when not wired.
	 * @param IL10N $l10n Translations.
	 * @param LoggerInterface $logger Run diagnostics.
	 */
	public function __construct(
		private readonly ?MappingServiceInterface $mappingService,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Resolve one of the step's mapping references, or null when unset.
	 *
	 * A mapping that does not resolve fails the step: hashing the raw record
	 * instead would stamp `update` on every unchanged row.
	 *
	 * @param array $config The step's authored configuration.
	 * @param string $key The config key: `hashMapping` or `mapping`.
	 * @param string $stepId The step id, for the failure message.
	 *
	 * @return ObjectEntity|null The mapping.
	 *
	 * @throws FlowNodeException When the mapping cannot be resolved.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function resolve(array $config, string $key, string $stepId): ?ObjectEntity {
		$reference = trim((string)($config[$key] ?? ''));
		if ($reference === '') {
			return null;
		}

		$mapping = null;
		try {
			$mapping = $this->mappingService?->findMapping(reference: $reference);
		} catch (Throwable $exception) {
			$this->logger->warning(
				'[openconnector.contract] The mapping lookup failed.',
				['step' => $stepId, 'mapping' => $reference, 'exception' => $exception->getMessage()]
			);
		}

		if ($mapping === null) {
			throw new FlowNodeException(
				message: $this->l10n->t(
					'The mapping "%1$s" of step "%2$s" could not be found. No decisions were stamped.',
					[$reference, $stepId]
				),
				details: ['kind' => 'contract', 'mapping' => $reference]
			);
		}

		return $mapping;
	}//end resolve()

	/**
	 * The value to hash: the hash mapping's output, or the value itself.
	 *
	 * @param mixed $value The value at `hashPosition`.
	 * @param ObjectEntity|null $hashMapping The hash mapping, or null.
	 *
	 * @return mixed The value the hash is computed over.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function hashInput(mixed $value, ?ObjectEntity $hashMapping): mixed {
		if ($hashMapping === null || $this->mappingService === null) {
			return $value;
		}

		return $this->mappingService->executeMapping(mapping: $hashMapping, input: (array)$value);
	}//end hashInput()

	/**
	 * Whether the target mapping was not edited after the contract was last checked.
	 *
	 * A mapping or contract without a readable moment counts as unchanged, as in
	 * the legacy `mappingUnchangedSince()`: nothing says it changed, and it must
	 * not pin the object to the update path forever.
	 *
	 * @param ObjectEntity|null $mapping The target mapping, or null.
	 * @param array $contract The contract payload.
	 *
	 * @return boolean Whether the mapping is unchanged since the last check.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function unchangedSince(?ObjectEntity $mapping, array $contract): bool {
		$updated = $mapping?->getUpdated();
		$lastChecked = strtotime((string)($contract['sourceLastChecked'] ?? ''));
		if ($updated === null || $lastChecked === false) {
			return true;
		}

		return $updated->getTimestamp() < $lastChecked;
	}//end unchangedSince()
}//end class
