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
class ContractMatchNode implements ICallFlowNode, IFlowNodeConfigKeys, IFlowNodeConfigForm, ContractMatchNodeInterface {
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
	 * Constructor.
	 *
	 * @param SynchronizationContractServiceInterface $synchronizationContractService The contract store.
	 * @param FlowOwner $flowOwner Fail-closed run-owner resolution.
	 * @param IL10N $l10n Translations.
	 * @param IURLGenerator $urlGenerator For the palette icon.
	 * @param LoggerInterface $logger Run diagnostics.
	 * @param MappingServiceInterface|null $mappingService Runs a `hashMapping` before the hash.
	 */
	public function __construct(
		private readonly SynchronizationContractServiceInterface $synchronizationContractService,
		private readonly FlowOwner $flowOwner,
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
		private readonly LoggerInterface $logger,
		?MappingServiceInterface $mappingService=null,
	) {
		$this->mappings = new ContractMappings(mappingService: $mappingService, l10n: $l10n, logger: $logger);
		$this->targets = new ContractTargetSecurer(contracts: $synchronizationContractService, l10n: $l10n, logger: $logger);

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
		return array_merge(
			$this->identityFields(),
			$this->mappingFields(),
			[FlowNodeSupport::onErrorField(l10n: $this->l10n)]
		);
	}//end configForm()

	/**
	 * The synchronization and id path fields of the configuration form.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 */
	private function identityFields(): array {
		return [
			$this->synchronizationField(),
			$this->textField([
				'key' => 'idPosition',
				'label' => $this->l10n->t('Origin id path'),
				'help' => $this->l10n->t('Dot-path to the origin id on each item. Defaults to "id".')
			]),
			$this->textField([
				'key' => 'hashPosition',
				'label' => $this->l10n->t('Hash path'),
				'help' => $this->l10n->t(
					'Dot-path to the value the change hash is computed over. Leave empty to hash the whole item.'
				)
			]),
		];
	}//end identityFields()

	/**
	 * The select field naming the synchronization that scopes the page.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function synchronizationField(): array {
		return [
			'key' => 'synchronization',
			'label' => $this->l10n->t('Synchronization'),
			'type' => 'select',
			'help' => $this->l10n->t('The synchronization whose contracts scope this page.'),
			'required' => true,
			'optionsFrom' => '/apps/openregister/api/objects/integriq/synchronization',
		];
	}//end synchronizationField()

	/**
	 * A plain text field of the configuration form.
	 *
	 * @param array<string, string> $spec The key, label and help of the field.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function textField(array $spec): array {
		return array_merge($spec, ['type' => 'text']);
	}//end textField()

	/**
	 * A select field that lists the mappings of the register.
	 *
	 * @param array<string, string> $spec The key, label and help of the field.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function mappingSelectField(array $spec): array {
		return array_merge(
			$spec,
			['type' => 'select', 'optionsFrom' => '/apps/openregister/api/objects/integriq/mapping']
		);
	}//end mappingSelectField()

	/**
	 * The hash, mapping and output fields of the configuration form.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 */
	private function mappingFields(): array {
		return [
			$this->mappingSelectField([
				'key' => 'hashMapping',
				'label' => $this->l10n->t('Hash mapping'),
				'help' => $this->l10n->t(
					'Optional. A mapping applied before the hash, such as the synchronization\'s hash mapping. Leave empty to hash the value as it is.'
				)
			]),
			$this->mappingSelectField([
				'key' => 'mapping',
				'label' => $this->l10n->t('Target mapping'),
				'help' => $this->l10n->t(
					'Optional. The mapping that writes the target. When it was edited after a contract was last checked, that object is mapped again.'
				)
			]),
			$this->matchByOriginIdOnlyField(),
			$this->textField([
				'key' => 'output',
				'label' => $this->l10n->t('Output key'),
				'help' => $this->l10n->t('Item key the decision block is written under. Defaults to "contract".')
			]),
		];
	}//end mappingFields()

	/**
	 * The boolean field that widens contract matching to every synchronization.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function matchByOriginIdOnlyField(): array {
		return [
			'key' => 'matchByOriginIdOnly',
			'label' => $this->l10n->t('Match on origin id only'),
			'type' => 'boolean',
			'help' => $this->l10n->t(
				'Find a contract by its origin id across every synchronization, not only this one. '
				. 'The legacy option findContractByOriginIdOnly. Leave off unless several synchronizations share one target.'
			),
		];
	}//end matchByOriginIdOnlyField()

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

		$this->assertOptionalPath(config: $config, key: 'idPosition');
		$this->assertOptionalPath(config: $config, key: 'hashPosition');
		$this->assertOptionalPath(config: $config, key: 'hashMapping');
		$this->assertOptionalPath(config: $config, key: 'mapping');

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
		$items = $call->items;
		$config = $call->config;
		$context = $call->context;

		if ($items === []) {
			return [];
		}

		$this->validateConfig(config: $config);

		$owner = $this->flowOwner->resolve(context: $context, nodeId: self::NODE_ID);

		return $this->flowOwner->runAs(
			user: $owner,
			callback: function () use ($call) {
				return $this->matchPage(call: $call);
			}
		);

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
		$items = $call->items;
		$config = $call->config;
		$context = $call->context;
		$reference = trim((string)$config['synchronization']);
		$idPosition = $this->pathOrDefault(config: $config, key: 'idPosition', default: self::DEFAULT_ID_POSITION);
		$hashPosition = trim((string)($config['hashPosition'] ?? ''));
		$outputKey = $this->pathOrDefault(config: $config, key: 'output', default: self::DEFAULT_OUTPUT_KEY);
		$stepId = FlowNodeSupport::stepId(config: $config, context: $context, nodeId: self::NODE_ID);
		$hashMapping = $this->mappings->resolve(config: $config, key: 'hashMapping', stepId: $stepId);
		$targetMapping = $this->mappings->resolve(config: $config, key: 'mapping', stepId: $stepId);
		$indexed = array_values($items);

		// PASS 1 — read every item's origin id. An item without one is decided
		// `invalid` and is never sent to the lookup: an empty id in an IN
		// filter matches nothing and would only widen the query.
		$originIds = [];
		foreach ($indexed as $index => $item) {
			$originIds[$index] = $this->originIdOf(item: $item, idPosition: $idPosition);
		}

		$contracts = $this->lookupContracts(
			reference: $reference,
			originIds: array_values(array_unique(array_filter($originIds))),
			stepId: $stepId,
			acrossSynchronizations: (($config['matchByOriginIdOnly'] ?? false) === true)
		);

		$decided = $this->decideItems(
			indexed: $indexed,
			originIds: $originIds,
			contracts: $contracts,
			settings: [
				'reference' => $reference,
				'stepId' => $stepId,
				'hashPosition' => $hashPosition,
				'hashMapping' => $hashMapping,
				'targetMapping' => $targetMapping,
				'outputKey' => $outputKey,
			]
		);

		FlowNodeSupport::report(
			context: $context,
			key: 'contract',
			report: array_map(static fn (int $count): array => ['count' => $count], $decided['outcomeCounts'])
		);

		return $decided['outputList'];
	}//end matchPage()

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
			$json = (array)($item['json'] ?? []);
			$originId = $originIds[$index];

			$contract = null;
			if ($originId !== '') {
				$contract = ($contracts[$originId] ?? null);
			}

			$decision = $this->decideItem(json: $json, originId: $originId, contract: $contract, settings: $settings);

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

			if ($secured === null) {
				continue;
			}

			$outputList[] = FlowItems::item(
				json: FlowTemplate::write(json: $json, path: $settings['outputKey'], value: $secured),
				binary: (array)($item['binary'] ?? []),
				fromItemIndex: $index
			);
		}

		return ['outputList' => $outputList, 'outcomeCounts' => $outcomeCounts];
	}//end decideItems()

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

		try {
			$matches = $this->synchronizationContractService->findAllObjects($filters);
		} catch (Throwable $exception) {
			$this->logger->error(
				'[openconnector.contract] The bulk contract lookup failed.',
				[
					'file' => __FILE__,
					'line' => __LINE__,
					'step' => $stepId,
					'synchronization' => $reference,
				]
			);

			throw new FlowNodeException(
				message: $this->l10n->t(
					'The contract lookup for synchronization "%1$s" failed: %2$s. No decisions were stamped.',
					[$reference, $exception->getMessage()]
				),
				details: ['kind' => 'contract', 'synchronization' => $reference],
				previous: $exception
			);
		}//end try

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
	 */
	private function decisionFor(
		array $json,
		string $originId,
		?array $contract,
		string $hashPosition,
		?ObjectEntity $hashMapping=null,
		?ObjectEntity $targetMapping=null
	): array {
		$hashInput = $json;
		if ($hashPosition !== '') {
			$hashInput = FlowTemplate::lookup(path: $hashPosition, json: $json);
		}

		$hashInput = $this->mappings->hashInput(value: $hashInput, hashMapping: $hashMapping);
		$originHash = md5(serialize($this->sortNested(value: $hashInput)));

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

		$contractUuid = (string)($contract['uuid'] ?? ($contract['id'] ?? ''));
		if ($contractUuid !== '') {
			$decision['contractUuid'] = $contractUuid;
		}

		if ((string)($contract['targetId'] ?? '') !== '') {
			$decision['targetId'] = $contract['targetId'];
		}

		return $decision;
	}//end decisionFor()

	/**
	 * Whether a contract proves its object unchanged AND completed.
	 *
	 * An equal hash alone is not enough: a contract missing its targetId or
	 * targetHash never completed on the target side, and skipping it would
	 * silently perpetuate a half-synced object (class docblock).
	 *
	 * @param array $contract The contract payload.
	 * @param string $originHash The item's freshly computed origin hash.
	 *
	 * @return boolean Whether the item may be skipped.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function isUnchanged(array $contract, string $originHash): bool {
		$targetId = (string)($contract['targetId'] ?? '');
		$targetHash = (string)($contract['targetHash'] ?? '');

		return (($contract['originHash'] ?? null) === $originHash && $targetId !== '' && $targetHash !== '');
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

	/**
	 * Read an optional dot-path config value, falling back to its default.
	 *
	 * @param array $config The step's authored configuration.
	 * @param string $key The config key.
	 * @param string $default The default path.
	 *
	 * @return string The path to use.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function pathOrDefault(array $config, string $key, string $default): string {
		$value = trim((string)($config[$key] ?? ''));
		if ($value === '') {
			return $default;
		}

		return $value;
	}//end pathOrDefault()

	/**
	 * Reject an optional config key that is set but not a usable dot-path.
	 *
	 * @param array $config The step's authored configuration.
	 * @param string $key The config key.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the value is set but unusable.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function assertOptionalPath(array $config, string $key): void {
		if (array_key_exists($key, $config) === false) {
			return;
		}

		if (is_string($config[$key]) === false || trim($config[$key]) === '') {
			throw new UnexpectedValueException(
				$this->l10n->t('The "%1$s" field must be a non-empty dot-path when set.', [$key])
			);
		}

	}//end assertOptionalPath()
}//end class
