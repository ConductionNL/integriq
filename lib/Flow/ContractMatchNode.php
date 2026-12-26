<?php

/**
 * Integriq Contract Match flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `openconnector.contract` — the "[Contract the page]" step of the decomposed
 * synchronization flow: ONE bulk contract lookup for the whole page, a hash
 * compare per item, and a stamped decision (`create` / `update` / `skip` /
 * `invalid`) on every item, in input order.
 *
 * WHY ONE LOOKUP PER PAGE
 * -----------------------
 * The database round-trip is the sync's real cost. A per-item contract read
 * costs one query per source record; this node collects the page's origin ids
 * first and issues a single `IN (originIds…)` filter through
 * `SynchronizationContractService::findAllObjects()` — the same mechanism
 * `SynchronizationService::indexContractsByOrigin()` proved out. The page is
 * the batching knob, so the IN list stays bounded and planable.
 *
 * WHY THE HASH COMPARE HAPPENS HERE
 * ---------------------------------
 * Idempotency stays contract-based, BEFORE the write path: an unchanged object
 * costs this lookup and nothing else, so a downstream filter can drop `skip`
 * decisions and a re-run of 2000 unchanged objects performs zero writes. The
 * hash is `md5(serialize(...))` over a recursively key-sorted copy — the exact
 * recipe `SynchronizationService::hashObject()` uses, so a contract written by
 * the legacy engine compares equal here.
 *
 * WHY `skip` NEEDS MORE THAN AN EQUAL HASH
 * ----------------------------------------
 * An equal origin hash on a contract whose `targetId` or `targetHash` is
 * missing means the source is unchanged but the TARGET side never completed —
 * skipping it would silently perpetuate a half-synced object. Such contracts
 * decide `update`.
 *
 * WHY `hashMapping` EXISTS
 * ------------------------
 * A synchronization with a `sourceHashMapping` hashes the OUTPUT of that
 * mapping, not the raw record: TenderNed's drops a field that changes every
 * day, so an unchanged notice still hashes equal. `hashMapping` runs the same
 * mapping through `MappingService` before the hash, exactly as the legacy
 * `mapHashObject()` does, so a contract written by either engine compares
 * equal in the other.
 *
 * WHY `mapping` EXISTS
 * --------------------
 * An edited target mapping must re-map objects whose source did not change,
 * so a contract last checked before the mapping's `updated` decides `update`,
 * as the legacy `contractIsCurrent()` does. The legacy test also compares the
 * synchronization's own `updated`; that one is left out on purpose: fetching a
 * page saves the synchronization's cursor, so it would be newer than every
 * contract on every run and nothing could ever skip.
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
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowItems;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\ICallFlowNode;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigForm;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigKeys;
use OCA\OpenRegister\Service\Flow\IFlowReadOnly;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Stamps every item in the page with a contract decision, from one bulk lookup.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/tasks.md#1-engine-steps-each-a-thin-adapter-over-a-kept-service
 */
class ContractMatchNode implements ICallFlowNode, IFlowNodeConfigKeys, IFlowNodeConfigForm, ContractMatchNodeInterface, IFlowReadOnly {
	use FlowNodePaletteDefaults;

	/**
	 * Palette icon: app and image path.
	 */
	private const PALETTE_ICON = ['integriq', 'flow-synchronization-run.svg'];

	/**
	 * The item key an unset `output` writes the decision block under.
	 *
	 * @var string
	 */
	private const DEFAULT_OUTPUT_KEY = 'contract';

	/**
	 * The dot-path an unset `idPosition` reads the origin id from.
	 *
	 * @var string
	 */
	private const DEFAULT_ID_POSITION = 'id';

	/**
	 * The step's `hashMapping` and `mapping` helpers.
	 *
	 * @var ContractMappings
	 */
	private readonly ContractMappings $mappings;

	/**
	 * Records each item's target uuid in a contract before the write.
	 *
	 * @var ContractTargetSecurer
	 */
	private readonly ContractTargetSecurer $targets;

	/**
	 * The fields the step is configured through.
	 *
	 * @var ContractMatchForm
	 */
	private readonly ContractMatchForm $form;

	/**
	 * Constructor.
	 *
	 * @param SynchronizationContractServiceInterface $synchronizationContractService The contract store.
	 * @param FlowOwner $flowOwner Fail-closed run-owner resolution.
	 * @param IL10N $l10n Translations.
	 * @param IURLGenerator $urlGenerator For the palette icon.
	 * @param LoggerInterface $logger Run diagnostics.
	 * @param MappingServiceInterface|null $mappingService Runs a `hashMapping` before the hash.
	 * @param ContractCursorHold|null $cursorHold Holds the run's cursor when an item is left out.
	 */
	public function __construct(
		private readonly SynchronizationContractServiceInterface $synchronizationContractService,
		private readonly FlowOwner $flowOwner,
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
		private readonly LoggerInterface $logger,
		?MappingServiceInterface $mappingService=null,
		private readonly ?ContractCursorHold $cursorHold=null,
	) {
		$this->mappings = new ContractMappings(mappingService: $mappingService, l10n: $l10n, logger: $logger);
		$this->targets = new ContractTargetSecurer(contracts: $synchronizationContractService, l10n: $l10n, logger: $logger);
		$this->form = new ContractMatchForm(l10n: $l10n);
	}//end __construct()

	/**
	 * Palette name.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Check contract');
	}//end getDisplayName()

	/**
	 * Palette description.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function getDescription(): string {
		return $this->l10n->t(
			'Look up the page\'s synchronization contracts in one query and stamp every item create, update or skip.'
		);

	}//end getDescription()

	/**
	 * The node's whole config vocabulary.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function configKeys(): array {
		return [
			'synchronization',
			'idPosition',
			'hashPosition',
			'hashMapping',
			'mapping',
			'matchByOriginIdOnly',
			'output',
			'onError',
		];
	}//end configKeys()

	/**
	 * The fields this node's configuration is edited through.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function configForm(): array {
		return array_merge($this->form->fields(), [FlowNodeSupport::onErrorField(l10n: $this->l10n)]);
	}//end configForm()

	/**
	 * Reject a configuration the author cannot have meant, at flow-save time.
	 *
	 * @param array $config The step's authored configuration.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the configuration is unusable.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function validateConfig(array $config): void {
		FlowConfigGuard::assertNoForbiddenFields(config: $config, l10n: $this->l10n);
		FlowNodeSupport::assertReference(config: $config, key: 'synchronization', l10n: $this->l10n);

		$optionalPaths = array_intersect_key($config, array_flip(['idPosition', 'hashPosition', 'hashMapping', 'mapping']));
		FlowConfigPaths::assertOptionalPaths(paths: $optionalPaths, l10n: $this->l10n);

		if (array_key_exists('output', $config) === true) {
			FlowConfigGuard::assertOutputKeyAllowed(outputKey: (string)$config['output'], l10n: $this->l10n);
		}

		if (array_key_exists('matchByOriginIdOnly', $config) === true && is_bool($config['matchByOriginIdOnly']) === false) {
			throw new UnexpectedValueException($this->l10n->t('The "matchByOriginIdOnly" field must be true or false.'));
		}

		FlowNodeSupport::assertOnError(config: $config, l10n: $this->l10n);

	}//end validateConfig()

	/**
	 * Stamp every item with its contract decision.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items, one per input item, in input order.
	 *
	 * @throws FlowNodeException On an unattributed run or a failed bulk lookup.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function execute(FlowNodeCall $call): array {
		if ($call->items === []) {
			return [];
		}

		$this->validateConfig(config: $call->config);

		$owner = $this->flowOwner->resolve(context: $call->context, nodeId: self::NODE_ID);

		return $this->flowOwner->runAs(user: $owner, callback: function () use ($call) { return $this->matchPage(call: $call); });

	}//end execute()

	/**
	 * Collect the page's origin ids, look them all up ONCE, decide per item.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items.
	 *
	 * @throws FlowNodeException When the bulk lookup fails.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function matchPage(FlowNodeCall $call): array {
		$config = $call->config;
		$context = $call->context;
		$stepId = FlowNodeSupport::stepId(config: $config, context: $context, nodeId: self::NODE_ID);
		$settings = $this->pageSettings(config: $config, stepId: $stepId);
		$indexed = array_values($call->items);
		$originIds = $this->originIdsOf(indexed: $indexed, idPosition: $settings['idPosition']);

		$contracts = $this->lookupContracts(
			reference: $settings['reference'],
			originIds: array_values(array_unique(array_filter($originIds))),
			stepId: $stepId,
			acrossSynchronizations: (($config['matchByOriginIdOnly'] ?? false) === true)
		);

		$this->targets->followRun(context: $context);
		$decided = $this->decideItems(indexed: $indexed, originIds: $originIds, contracts: $contracts, settings: $settings);

		FlowNodeSupport::report(
			context: $context,
			key: 'contract',
			report: array_map(static fn (int $count): array => ['count' => $count], $decided['outcomeCounts'])
		);

		$this->cursorHold?->holdFor(targets: $this->targets, context: $context);

		return $decided['outputList'];
	}//end matchPage()

	/**
	 * Read the page settings from the step's configuration.
	 *
	 * @param array  $config The step configuration.
	 * @param string $stepId The step id.
	 *
	 * @return array The settings: reference, stepId, idPosition, hashPosition, hashMapping, targetMapping, outputKey.
	 */
	private function pageSettings(array $config, string $stepId): array {
		return [
			'reference' => trim((string)$config['synchronization']),
			'stepId' => $stepId,
			'idPosition' => FlowConfigPaths::pathOrDefault(value: ($config['idPosition'] ?? null), default: self::DEFAULT_ID_POSITION),
			'hashPosition' => trim((string)($config['hashPosition'] ?? '')),
			'hashMapping' => $this->mappings->resolve(config: $config, key: 'hashMapping', stepId: $stepId),
			'targetMapping' => $this->mappings->resolve(config: $config, key: 'mapping', stepId: $stepId),
			'outputKey' => FlowConfigPaths::pathOrDefault(value: ($config['output'] ?? null), default: self::DEFAULT_OUTPUT_KEY),
		];
	}//end pageSettings()

	/**
	 * PASS 1: read every item's origin id.
	 *
	 * An item without one is decided `invalid` and never sent to the lookup:
	 * an empty id in an IN filter matches nothing and would only widen the query.
	 *
	 * @param array  $indexed    The page's items, re-indexed.
	 * @param string $idPosition The path of the origin id inside an item.
	 *
	 * @return array The origin id per item index.
	 */
	private function originIdsOf(array $indexed, string $idPosition): array {
		$originIds = [];
		foreach ($indexed as $index => $item) {
			$originIds[$index] = $this->originIdOf(item: $item, idPosition: $idPosition);
		}

		return $originIds;
	}//end originIdsOf()

	/**
	 * PASS 2 of a page match: decide per item, in input order, and secure every target.
	 *
	 * @param array $indexed The page's items, re-indexed.
	 * @param array $originIds The origin id per item index.
	 * @param array $contracts The existing contracts by origin id.
	 * @param array $settings The page settings: reference, stepId, hashPosition, hashMapping, targetMapping, outputKey.
	 *
	 * @return array{outputList: array, outcomeCounts: array} The output items and the outcome tally.
	 */
	private function decideItems(array $indexed, array $originIds, array $contracts, array $settings): array {
		// PASS 2: decide per item, in input order, and secure every target
		// BEFORE anything downstream writes it (contract-first, REQ-021).
		$outputList = [];
		$outcomeCounts = ['create' => 0, 'update' => 0, 'skip' => 0, 'invalid' => 0];
		$this->targets->startPage(reference: $settings['reference'], stepId: $settings['stepId']);
		foreach ($indexed as $index => $item) {
			$originId = $originIds[$index];
			$contract = null;
			if ($originId !== '') {
				$contract = ($contracts[$originId] ?? null);
			}

			$decision = $this->decideItem(json: (array)($item['json'] ?? []), originId: $originId, contract: $contract, settings: $settings);

			// An item whose target could not be recorded in a contract never
			// reaches the write: written without one, it would become a new
			// object on every run. The securer logs it with its reason instead,
			// and the run goes on with the next item.
			$secured = $this->targets->secureOrRecord(decision: $decision, contract: $contract, index: $index);

			// Tallied AFTER securing: a new object another run claimed first is
			// an `update` or `skip` of that run's target, not a `create`.
			$outcome = (string)(($secured ?? $decision)['outcome'] ?? 'invalid');
			if (isset($outcomeCounts[$outcome]) === true) {
				$outcomeCounts[$outcome]++;
			}

			if ($secured !== null) {
				$outputList[] = $this->outputItem(item: $item, placed: ['index' => $index, 'secured' => $secured, 'outputKey' => $settings['outputKey']]);
			}
		}

		return ['outputList' => $outputList, 'outcomeCounts' => $outcomeCounts];
	}//end decideItems()

	/**
	 * Build the output item carrying the secured decision.
	 *
	 * @param array $item   The input item.
	 * @param array $placed The item's `index` in the page, the `secured` decision block and the `outputKey`
	 *                      path the decision is written to.
	 *
	 * @return array The output item.
	 */
	private function outputItem(array $item, array $placed): array {
		return FlowItems::item(
			json: FlowTemplate::write(json: (array)($item['json'] ?? []), path: $placed['outputKey'], value: $placed['secured']),
			binary: (array)($item['binary'] ?? []),
			fromItemIndex: $placed['index']
		);
	}//end outputItem()

	/**
	 * Decide one item: `invalid` without an origin id, else by its contract and hash.
	 *
	 * @param array $json The item's json.
	 * @param string $originId The item's origin id.
	 * @param array|null $contract The existing contract, or null.
	 * @param array $settings The page settings.
	 *
	 * @return array The decision.
	 */
	private function decideItem(array $json, string $originId, ?array $contract, array $settings): array {
		// An item without an origin id is decided `invalid` outright.
		if ($originId === '') {
			return ['outcome' => 'invalid'];
		}

		return $this->decisionFor(
			json: $json,
			originId: $originId,
			contract: $contract,
			hashPosition: $settings['hashPosition'],
			hashMapping: $settings['hashMapping'],
			targetMapping: $settings['targetMapping']
		);
	}//end decideItem()

	/**
	 * Read one item's origin id, as a trimmed string.
	 *
	 * A non-scalar value (an object standing where an id should be) reads as
	 * missing, so it lands in the `invalid` decision rather than serialising
	 * into a nonsense filter value.
	 *
	 * @param array $item The input item.
	 * @param string $idPosition The dot-path to the origin id.
	 *
	 * @return string The origin id, or the empty string when there is none.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function originIdOf(array $item, string $idPosition): string {
		$raw = FlowTemplate::lookup(path: $idPosition, json: (array)($item['json'] ?? []));
		if (is_scalar($raw) === false) {
			return '';
		}

		return trim((string)$raw);
	}//end originIdOf()

	/**
	 * ONE bulk contract lookup for the whole page, indexed by origin id.
	 *
	 * The `originId` filter carries the page's ids as an array — the IN-style
	 * filter `SynchronizationService::indexContractsByOrigin()` already relies
	 * on. The first contract per origin id wins; the page decision does not
	 * need the duplicate-detection the engine's own indexer feeds.
	 *
	 * @param string $reference The authored synchronization reference.
	 * @param array<int, string> $originIds The page's origin ids, deduplicated.
	 * @param string $stepId The step id, for the failure message.
	 * @param bool $acrossSynchronizations Match on origin id alone, across every
	 *                                     synchronization (`matchByOriginIdOnly`,
	 *                                     the legacy `findContractByOriginIdOnly`).
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) Mirrors the legacy indexer's own flag.
	 *
	 * @return array<string, array> Origin id => contract payload.
	 *
	 * @throws FlowNodeException When the lookup fails — a page decided against
	 *                           a HALF-READ contract set would stamp `create`
	 *                           on rows that have contracts.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function lookupContracts(string $reference, array $originIds, string $stepId, bool $acrossSynchronizations=false): array {
		if ($originIds === []) {
			return [];
		}

		$filters = ['synchronizationId' => $reference, 'originId' => $originIds];
		if ($acrossSynchronizations === true) {
			unset($filters['synchronizationId']);
		}

		$matches = $this->findContracts(filters: $filters, step: ['reference' => $reference, 'stepId' => $stepId]);

		$index = [];
		foreach ($matches as $match) {
			$payload = $match->jsonSerialize();
			$key = (string)($payload['originId'] ?? '');
			if ($key === '' || array_key_exists($key, $index) === true) {
				continue;
			}

			$index[$key] = $payload;
		}

		return $index;
	}//end lookupContracts()

	/**
	 * Run the bulk contract query, turning any failure into a node exception.
	 *
	 * @param array $filters The contract filters.
	 * @param array $step    The authored synchronization `reference` and the `stepId`, for the failure log.
	 *
	 * @return array The matching contract objects.
	 *
	 * @throws FlowNodeException When the lookup fails.
	 */
	private function findContracts(array $filters, array $step): array {
		try {
			return $this->synchronizationContractService->findAllObjects($filters);
		} catch (Throwable $exception) {
			throw $this->lookupFailure(exception: $exception, step: $step);
		}
	}//end findContracts()

	/**
	 * Log a failed bulk contract lookup and build the node exception that stops the page.
	 *
	 * @param Throwable $exception The lookup failure.
	 * @param array     $step      The authored synchronization `reference` and the `stepId`.
	 *
	 * @return FlowNodeException The exception to throw.
	 */
	private function lookupFailure(Throwable $exception, array $step): FlowNodeException {
		$reference = $step['reference'];
		$this->logger->error(
			'[openconnector.contract] The bulk contract lookup failed.',
			['file' => __FILE__, 'line' => __LINE__, 'step' => $step['stepId'], 'synchronization' => $reference]
		);

		return new FlowNodeException(
			message: $this->l10n->t(
				'The contract lookup for synchronization "%1$s" failed: %2$s. No decisions were stamped.',
				[$reference, $exception->getMessage()]
			),
			details: ['kind' => 'contract', 'synchronization' => $reference],
			previous: $exception
		);
	}//end lookupFailure()

	/**
	 * Decide one item against its contract, and build the decision block.
	 *
	 * @param array $json The item's record.
	 * @param string $originId The item's origin id.
	 * @param array|null $contract The contract payload, or null when there is none.
	 * @param string $hashPosition Dot-path feeding the hash, or empty for the whole record.
	 * @param ObjectEntity|null $hashMapping The mapping run before the hash, or null.
	 * @param ObjectEntity|null $targetMapping The mapping that writes the target, or null.
	 *
	 * @return array<string, mixed> The decision block.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 * @spec openspec/changes/source-sync-generics/specs/flow-sync-steps/spec.md#requirement-a-contract-records-the-last-error-and-a-field-merge-base-req-fss-005
	 */
	private function decisionFor(
		array $json,
		string $originId,
		?array $contract,
		string $hashPosition,
		?ObjectEntity $hashMapping=null,
		?ObjectEntity $targetMapping=null
	): array {
		$originHash = $this->originHashOf(json: $json, hashing: ['position' => $hashPosition, 'mapping' => $hashMapping]);

		$decision = [
			'outcome' => 'create',
			'originId' => $originId,
			'originHash' => $originHash,
		];

		if ($contract === null) {
			return $decision;
		}

		$decision['outcome'] = 'update';
		if ($this->isUnchanged(contract: $contract, originHash: $originHash) === true
			&& $this->mappings->unchangedSince(mapping: $targetMapping, contract: $contract) === true
		) {
			$decision['outcome'] = 'skip';
		}

		return $decision + $this->contractFields(contract: $contract);
	}//end decisionFor()

	/**
	 * Hash the part of an item that feeds the change check.
	 *
	 * @param array $json    The item's record.
	 * @param array $hashing The dot-path feeding the hash (`position`, empty for the whole record) and the
	 *                       `mapping` run before the hash (an ObjectEntity, or null).
	 *
	 * @return string The origin hash.
	 */
	private function originHashOf(array $json, array $hashing): string {
		$hashInput = $json;
		if ($hashing['position'] !== '') {
			$hashInput = FlowTemplate::lookup(path: $hashing['position'], json: $json);
		}

		$hashInput = $this->mappings->hashInput(value: $hashInput, hashMapping: $hashing['mapping']);

		return md5(serialize($this->sortNested(value: $hashInput)));
	}//end originHashOf()

	/**
	 * The parts of a contract the steps after the match step need.
	 *
	 * @param array $contract The contract payload.
	 *
	 * @return array<string, mixed> The contract uuid, target id, merge base and origin key and URL, when set.
	 *
	 * @spec openspec/changes/contract-origin-key-url/specs/flow-sync-steps/spec.md#requirement-a-contract-keeps-the-origin-records-key-and-url-req-fss-008
	 * @spec openspec/changes/source-sync-generics/specs/flow-sync-steps/spec.md#requirement-a-contract-records-the-last-error-and-a-field-merge-base-req-fss-005
	 */
	private function contractFields(array $contract): array
	{
		$fields = [];
		$contractUuid = (string)($contract['uuid'] ?? ($contract['id'] ?? ''));
		if ($contractUuid !== '') {
			$fields['contractUuid'] = $contractUuid;
		}

		if ((string)($contract['targetId'] ?? '') !== '') {
			$fields['targetId'] = $contract['targetId'];
		}

		// The merge base of a three-way field merge, handed to the steps after
		// this one; contract-commit stores what they leave here.
		$fieldHashes = (array)($contract['fieldHashes'] ?? []);
		if ($fieldHashes !== []) {
			$fields['fieldHashes'] = $fieldHashes;
		}

		// The outside record's key and address, so a commit that does not
		// read them again keeps what the contract already holds.
		return $fields + ContractRecordFields::storedOriginLink(contract: $contract);
	}//end contractFields()

	/**
	 * Whether a contract proves its object unchanged AND completed.
	 *
	 * An equal hash alone is not enough: a contract missing its targetId or
	 * targetHash never completed on the target side, and skipping it would
	 * silently perpetuate a half-synced object (class docblock). A contract
	 * carrying a `lastError` failed its last write and is never skipped.
	 *
	 * @param array $contract The contract payload.
	 * @param string $originHash The item's freshly computed origin hash.
	 *
	 * @return boolean Whether the item may be skipped.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 * @spec openspec/changes/source-sync-generics/specs/flow-sync-steps/spec.md#requirement-a-contract-records-the-last-error-and-a-field-merge-base-req-fss-005
	 */
	private function isUnchanged(array $contract, string $originHash): bool {
		$targetId = (string)($contract['targetId'] ?? '');
		$targetHash = (string)($contract['targetHash'] ?? '');

		// A record whose last write failed is retried even when the source did not change.
		$lastError = trim((string)($contract['lastError'] ?? ''));

		$checks = [($contract['originHash'] ?? null) === $originHash, $targetId !== '', $targetHash !== '', $lastError === ''];

		return in_array(false, $checks, true) === false;
	}//end isUnchanged()

	/**
	 * Recursively key-sort a value, so key order cannot influence the hash.
	 *
	 * Mirrors `SynchronizationService::sortNestedArray()` exactly — a contract
	 * hashed by the legacy engine must compare equal here — but returns the
	 * sorted copy instead of mutating by reference, which keeps the caller's
	 * record untouched.
	 *
	 * @param mixed $value The value to sort.
	 *
	 * @return mixed The sorted value; a non-array passes through unchanged.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function sortNested(mixed $value): mixed {
		if (is_array($value) === false) {
			return $value;
		}

		ksort($value);
		foreach (array_keys($value) as $key) {
			$value[$key] = $this->sortNested(value: $value[$key]);
		}

		return $value;
	}//end sortNested()

}//end class
