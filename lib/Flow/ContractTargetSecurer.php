<?php

/**
 * Integriq contract target securer.
 *
 * Contract-first for the flow synchronization steps (REQ-021): before an item
 * reaches `object-write`, the uuid its object will be written under is saved
 * in the item's synchronization contract. A new source object gets its
 * contract claimed under a derived uuid with a random target uuid; a contract
 * without a target uuid gets one. An item whose target cannot be recorded is
 * refused, so it never becomes an object nobody can find back, which the next
 * run would then create again.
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

use DateTime;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Service\Flow\FlowRunMode;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * Saves each item's target uuid in its contract before the write.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
 */
class ContractTargetSecurer {

	/**
	 * The targetLastAction of a contract claimed before its object is written.
	 *
	 * The same marker SynchronizationService uses, so both read each other's claims.
	 *
	 * @var string
	 */
	private const TARGET_CLAIMED = 'claimed';

	/**
	 * After this long another run's claim is taken over rather than waited for.
	 *
	 * Matches SynchronizationService::CONTRACT_CLAIM_STALE_SECONDS.
	 *
	 * @var int
	 */
	private const CLAIM_STALE_SECONDS = 3600;

	/**
	 * The synchronization reference of the page being secured.
	 *
	 * @var string
	 */
	private string $reference = '';

	/**
	 * The step id of the page being secured, for the log.
	 *
	 * @var string
	 */
	private string $stepId = '';

	/**
	 * How many items of the page being secured were left out although they have an origin id.
	 *
	 * @var int
	 */
	private int $leftOut = 0;

	/**
	 * Whether the page being secured is matched in a dry run.
	 *
	 * @var boolean
	 */
	private bool $dryRun = false;

	/**
	 * Constructor.
	 *
	 * @param SynchronizationContractServiceInterface $contracts The contract store.
	 * @param IL10N                                   $l10n      Translator for the refusal reasons.
	 * @param LoggerInterface                         $logger    Logs every item left out of the write.
	 */
	public function __construct(
		private readonly SynchronizationContractServiceInterface $contracts,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Start securing a new page of the given synchronization step.
	 *
	 * @param string $reference The authored synchronization reference.
	 * @param string $stepId    The step id, for the log.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
	 */
	public function startPage(string $reference, string $stepId): void {
		$this->reference = $reference;
		$this->stepId = $stepId;
		$this->leftOut = 0;
	}//end startPage()

	/**
	 * Follow the run's mode for the pages to come: a dry run claims and saves no contract.
	 *
	 * @param array $context The run context.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-dry-run-performs-the-reading-steps-and-simulates-the-writing-steps-req-fng-003
	 */
	public function followRun(array $context): void {
		$this->dryRun = (new FlowRunMode())->isDryRun(context: $context);
	}//end followRun()

	/**
	 * The synchronization reference of the page being secured.
	 *
	 * @return string The reference.
	 */
	public function reference(): string {
		return $this->reference;
	}//end reference()

	/**
	 * How many items of the page were left out although they have an origin id, so a later run can read them again.
	 *
	 * @return int The count.
	 */
	public function leftOut(): int {
		return $this->leftOut;
	}//end leftOut()

	/**
	 * Secure one item, or log why it cannot be and return null.
	 *
	 * @param array      $decision The item's decision block.
	 * @param array|null $contract The item's contract, or null when there is none.
	 * @param int        $index    The item's position on the page.
	 *
	 * @return array|null The secured decision block, or null when the item must not be written.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
	 */
	public function secureOrRecord(array $decision, ?array $contract, int $index): ?array {
		if ($this->dryRun === true && ($decision['outcome'] ?? 'invalid') === 'invalid') {
			return null;
		}

		if ($this->dryRun === true) {
			return $decision;
		}

		try {
			return $this->secure(decision: $decision, contract: $contract, reference: $this->reference);
		} catch (FlowNodeException $exception) {
			// An item without an origin id could never be read back; only one with an id counts.
			$this->leftOut += (int)(($decision['outcome'] ?? 'invalid') !== 'invalid');
			$this->logger->warning(
				'[openconnector.contract] Item left out of the write: ' . $exception->getMessage(),
				['file' => __FILE__, 'line' => __LINE__, 'step' => $this->stepId, 'synchronization' => $this->reference, 'item' => $index]
			);
			return null;
		}
	}//end secureOrRecord()

	/**
	 * Make sure the item's target uuid is recorded in a contract before the write.
	 *
	 * - `create`: claims a new contract under its derived uuid, carrying a
	 *   random target uuid, so the write creates the object under that uuid.
	 *   When another run claimed it first, the item follows THAT contract.
	 * - `update` without a target uuid (a contract from a write that never
	 *   completed): a random target uuid is saved into the contract first.
	 * - `invalid` (no origin id): refused, nothing could find the object again.
	 *
	 * @param array      $decision  The item's decision block.
	 * @param array|null $contract  The item's contract, or null when there is none.
	 * @param string     $reference The authored synchronization reference.
	 *
	 * @return array The decision block, carrying contractUuid and targetId.
	 *
	 * @throws FlowNodeException When the target cannot be recorded in a contract.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
	 */
	public function secure(array $decision, ?array $contract, string $reference): array {
		$outcome = (string)($decision['outcome'] ?? 'invalid');
		if ($outcome === 'invalid') {
			throw new FlowNodeException(
				message: $this->l10n->t('The source object has no id at the configured id position, so no contract can be kept for it.'),
				details: ['kind' => 'contract', 'synchronization' => $reference]
			);
		}

		if (trim((string)($decision['targetId'] ?? '')) !== '') {
			return $decision;
		}

		if ($contract === null) {
			return $this->claimFor(decision: $decision, reference: $reference);
		}

		return $this->assignTargetId(decision: $decision, contract: $contract, reference: $reference);
	}//end secure()

	/**
	 * Claim the contract of a new source object, with a random target uuid.
	 *
	 * @param array  $decision  The `create` decision block.
	 * @param string $reference The authored synchronization reference.
	 *
	 * @return array The decision block, carrying contractUuid and targetId.
	 *
	 * @throws FlowNodeException When the claim fails.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) Uuid::v4() and the shared, pure contract-uuid derivation.
	 */
	private function claimFor(array $decision, string $reference): array {
		$originId = (string)$decision['originId'];
		$contract = $this->newContract(originId: $originId, reference: $reference);

		try {
			$claimed = $this->contracts->claim(contract: $contract);
			$existing = null;
			if ($claimed === null) {
				$existing = $this->contracts->findObject(id: $contract['uuid'])?->jsonSerialize();
			}
		} catch (Throwable $exception) {
			throw new FlowNodeException(
				message: $this->l10n->t(
					'The contract for source object "%1$s" could not be saved before the write: %2$s',
					[$originId, $exception->getMessage()]
				),
				details: ['kind' => 'contract', 'synchronization' => $reference, 'originId' => $originId],
				previous: $exception
			);
		}

		if ($claimed !== null) {
			return array_merge($decision, ['contractUuid' => $contract['uuid'], 'targetId' => $contract['targetId']]);
		}

		return $this->followExisting(decision: $decision, existing: $existing, reference: $reference);
	}//end claimFor()

	/**
	 * The contract of a new source object: derived uuid, random target uuid.
	 *
	 * @param string $originId  The source object's origin id.
	 * @param string $reference The authored synchronization reference.
	 *
	 * @return array The contract payload to claim.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) Uuid::v4() and the shared, pure contract-uuid derivation.
	 */
	private function newContract(string $originId, string $reference): array {
		return [
			'uuid' => SynchronizationContractService::deriveContractUuid(synchronizationId: $reference, originId: $originId),
			'synchronizationId' => $reference,
			'originId' => $originId,
			'targetId' => (string)Uuid::v4(),
			'targetLastAction' => self::TARGET_CLAIMED,
			'sourceLastChecked' => (new DateTime())->format(DateTime::ATOM),
		];
	}//end newContract()

	/**
	 * Follow the contract another run claimed for the same source object.
	 *
	 * The item takes that contract's target uuid, so it can only ever reach the
	 * same object. While the other run's claim is fresh the item is decided
	 * `skip`: that run writes and commits it.
	 *
	 * @param array      $decision  The `create` decision block.
	 * @param array|null $existing  The contract that won the claim, or null when unreadable.
	 * @param string     $reference The authored synchronization reference.
	 *
	 * @return array The decision block.
	 *
	 * @throws FlowNodeException When the winning contract cannot be read.
	 */
	private function followExisting(array $decision, ?array $existing, string $reference): array {
		if ($existing === null) {
			throw new FlowNodeException(
				message: $this->l10n->t(
					'The contract for source object "%1$s" exists but could not be read; the object is not written.',
					[(string)$decision['originId']]
				),
				details: ['kind' => 'contract', 'synchronization' => $reference]
			);
		}

		$decision['contractUuid'] = (string)($existing['uuid'] ?? ($existing['id'] ?? ''));
		if (trim((string)($existing['targetId'] ?? '')) === '') {
			return $this->assignTargetId(decision: $decision, contract: $existing, reference: $reference);
		}

		$decision['targetId'] = (string)$existing['targetId'];
		$decision['outcome'] = 'update';
		if (($existing['targetLastAction'] ?? null) === self::TARGET_CLAIMED && $this->isFreshClaim(contract: $existing) === true) {
			$decision['outcome'] = 'skip';
			$decision['heldByOtherRun'] = true;
		}

		return $decision;
	}//end followExisting()

	/**
	 * Save a random target uuid into a contract that has none, before the write.
	 *
	 * @param array  $decision  The decision block.
	 * @param array  $contract  The contract without a target uuid.
	 * @param string $reference The authored synchronization reference.
	 *
	 * @return array The decision block, carrying targetId.
	 *
	 * @throws FlowNodeException When the contract cannot be saved.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) Uuid::v4() is the uuid factory.
	 */
	private function assignTargetId(array $decision, array $contract, string $reference): array {
		$targetId = (string)Uuid::v4();
		$contract['targetId'] = $targetId;
		if (($contract['targetLastAction'] ?? null) === null) {
			$contract['targetLastAction'] = self::TARGET_CLAIMED;
		}

		try {
			$saved = $this->contracts->persist(contract: $contract);
		} catch (Throwable $exception) {
			throw new FlowNodeException(
				message: $this->l10n->t(
					'The target uuid for source object "%1$s" could not be saved in its contract before the write: %2$s',
					[(string)($decision['originId'] ?? ''), $exception->getMessage()]
				),
				details: ['kind' => 'contract', 'synchronization' => $reference],
				previous: $exception
			);
		}

		$contractUuid = (string)($saved['uuid'] ?? ($saved['id'] ?? ($decision['contractUuid'] ?? '')));
		if ($contractUuid !== '') {
			$decision['contractUuid'] = $contractUuid;
		}

		$decision['targetId'] = $targetId;
		return $decision;
	}//end assignTargetId()

	/**
	 * Whether another run's claim is recent enough that it may still be writing.
	 *
	 * @param array $contract The claimed contract.
	 *
	 * @return bool True when the claim is younger than CLAIM_STALE_SECONDS.
	 */
	private function isFreshClaim(array $contract): bool {
		$claimedAt = (string)($contract['sourceLastChecked'] ?? '');
		if ($claimedAt === '') {
			return false;
		}

		try {
			$moment = new DateTime($claimedAt);
		} catch (Throwable $exception) {
			return false;
		}

		return $moment->getTimestamp() > (time() - self::CLAIM_STALE_SECONDS);
	}//end isFreshClaim()
}//end class
