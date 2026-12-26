<?php

/**
 * Integriq Apply Mapping flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `openconnector.apply-mapping` — applies one configured Mapping to EVERY
 * item's record inside ONE step execution, through the existing
 * `MappingService`. This is the "[Map the page]" step of the decomposed
 * synchronization flow: nodes carry a page of objects and loop internally, so
 * the engine's fixed per-item overhead is paid once per page, never once per
 * object.
 *
 * WHY A MAPPING REFERENCE AND NOT AN INLINE DEFINITION
 * ----------------------------------------------------
 * A step names an already-configured Mapping (uuid, slug or reference), and an
 * inline mapping array is refused — the same rule `synchronization-run`
 * applies to synchronizations. A mapping edited through its own surface is
 * versioned, reviewable and shared between flows; one buried in a flow
 * document is none of those, and the flow-native-synchronization design opens
 * the REAL mapping editor from this step's dialog rather than growing a
 * second, worse one.
 *
 * WHY THE LOOP IS PLAIN
 * ---------------------
 * Mapping is CPU-bound: no network waits, so a concurrency pool would add
 * dispatch overhead and reorder failures for zero wall-clock gain. The page
 * loop is deliberately serial and in input order.
 *
 * ON `onError: dead_letter`
 * -------------------------
 * A per-item mapping failure under `dead_letter` is treated exactly like
 * `continue` here — the item carries explicit `__error` state and the run goes
 * on. The dead-letter capture itself is engine-side wiring: the engine reads
 * the step's own `onError` and routes what this node raises or marks; this
 * node's job is only to never let a failed item masquerade as a mapped one.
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
 * Applies a configured Mapping to every item in the page, in one execution.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/tasks.md#1-engine-steps-each-a-thin-adapter-over-a-kept-service
 */
class ApplyMappingNode implements ICallFlowNode, IFlowNodeConfigKeys, IFlowNodeConfigForm, ApplyMappingNodeInterface, IFlowReadOnly {
	use FlowNodePaletteDefaults;

	/**
	 * Palette icon: app and image path.
	 */
	private const PALETTE_ICON = ['integriq', 'flow-synchronization-run.svg'];

	/**
	 * Templated mapping lookups made so far in the current run, by rendered name: the mapping, or the
	 * failure of an item whose name resolves to none. Reset at the start of every run, so one node
	 * instance is not re-entrant: it must not run a second flow while a first is still running.
	 *
	 * @var array<string, ObjectEntity|FlowNodeException>
	 */
	private array $resolvedMappings = [];

	/**
	 * Constructor.
	 *
	 * @param MappingServiceInterface $mappingService The existing transformation engine.
	 * @param FlowOwner $flowOwner Fail-closed run-owner resolution.
	 * @param IL10N $l10n Translations.
	 * @param IURLGenerator $urlGenerator For the palette icon.
	 * @param LoggerInterface $logger Run diagnostics.
	 */
	public function __construct(
		private readonly MappingServiceInterface $mappingService,
		private readonly FlowOwner $flowOwner,
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Palette name.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Apply a mapping');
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
			'Apply a configured mapping to every item in the page, in one step execution.'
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
			'mapping',
			'input',
			'output',
			'onError',
			'ownership',
			'exists',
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
		return [
			$this->mappingField(),
			...$this->mappingFields(),
			FlowNodeSupport::onErrorField(l10n: $this->l10n),
			...$this->ownershipFields(),
		];
	}//end configForm()

	/**
	 * The mapping's input path and output key.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 */
	private function mappingFields(): array {
		return [
			[
				'key' => 'input',
				'label' => $this->l10n->t('Input path'),
				'type' => 'text',
				'help' => $this->l10n->t(
					'Dot-path within the item to feed the mapping. Leave empty to map the whole item.'
				),
			],
			[
				'key' => 'output',
				'label' => $this->l10n->t('Output key'),
				'type' => 'text',
				'help' => $this->l10n->t(
					'Item key the mapped result is written under. Leave empty to replace the item with the result.'
				),
			],
		];
	}//end mappingFields()

	/**
	 * The mapping select field.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function mappingField(): array {
		return [
			'key' => 'mapping',
			'label' => $this->l10n->t('Mapping'),
			'type' => 'select',
			'help' => $this->l10n->t(
				'The configured mapping applied to every item in the page. '
				. 'A template such as jobboard-{{ json.channel }} picks the mapping per item.'
			),
			'required' => true,
			'optionsFrom' => '/apps/openregister/api/objects/integriq/mapping',
		];
	}//end mappingField()

	/**
	 * The field ownership and the existing-record path.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 */
	private function ownershipFields(): array {
		return [
			[
				'key' => 'ownership',
				'label' => $this->l10n->t('Field ownership'),
				'type' => 'text',
				'help' => $this->l10n->t(
					'inbound or outbound: on an update, keep only the fields the sending side owns. Leave empty to keep every field.'
				),
			],
			[
				'key' => 'exists',
				'label' => $this->l10n->t('Existing record path'),
				'type' => 'text',
				'help' => $this->l10n->t(
					'Dot-path within the item that holds the record id on the writing side. Empty there means a create, which keeps every field.'
				),
			],
		];
	}//end ownershipFields()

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
		FlowNodeSupport::assertReference(config: $config, key: 'mapping', l10n: $this->l10n);

		// An empty input maps the whole item, as the form says and execute() does.
		if (array_key_exists('input', $config) === true && is_string($config['input']) === false) {
			throw new UnexpectedValueException(
				$this->l10n->t('The "input" field must be a dot-path, or empty to map the whole item.')
			);
		}

		if (array_key_exists('output', $config) === true) {
			FlowConfigGuard::assertOutputKeyAllowed(outputKey: (string)$config['output'], l10n: $this->l10n);
		}

		FlowNodeSupport::assertOnError(config: $config, l10n: $this->l10n);
		MappingOwnership::assertConfig(config: $config, l10n: $this->l10n);

	}//end validateConfig()

	/**
	 * Apply the mapping to every item, in the run owner's identity context.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items, one per input item, in input order.
	 *
	 * @throws FlowNodeException On a failure the `onError` policy does not absorb.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function execute(FlowNodeCall $call): array {
		// An empty page maps nothing and produces no items — the filter
		// contract, not a failure.
		if ($call->items === []) {
			return [];
		}

		$this->validateConfig(config: $call->config);

		$owner = $this->flowOwner->resolve(context: $call->context, nodeId: self::NODE_ID);

		return $this->flowOwner->runAs(user: $owner, callback: function () use ($call) { return $this->mapEachItem(call: $call); });

	}//end execute()

	/**
	 * Log one failed mapping and return the error state the item carries.
	 *
	 * `dead_letter` is treated like `continue`: the item carries explicit
	 * error state and the dead-letter capture is engine-side wiring.
	 *
	 * @param Throwable $exception The failure.
	 * @param string    $reference The mapping reference.
	 * @param array     $where     The step id (`step`), item index (`item`) and error policy (`onError`).
	 *
	 * @return array The error state.
	 *
	 * @throws FlowNodeException When the policy is `stop`.
	 */
	private function failureState(Throwable $exception, string $reference, array $where): array {
		$stepId = (string)$where['step'];
		$failure = $this->asNodeFailure(exception: $exception, reference: $reference);
		$this->logFailure(failure: $failure, where: $where + ['mapping' => $reference]);

		if ((string)$where['onError'] === 'stop') {
			throw $failure;
		}

		return [
			'step' => $stepId,
			'node' => self::NODE_ID,
			'kind' => 'mapping',
			'message' => $failure->getMessage(),
			'mapping' => $reference,
		];
	}//end failureState()

	/**
	 * Log one failed item.
	 *
	 * @param FlowNodeException $failure The wrapped failure.
	 * @param array             $where   The step id (`step`), item index (`item`) and mapping reference (`mapping`).
	 *
	 * @return void
	 */
	private function logFailure(FlowNodeException $failure, array $where): void {
		$this->logger->error(
			'[openconnector.apply-mapping] ' . $failure->getMessage(),
			[
				'file' => __FILE__,
				'line' => __LINE__,
				'step' => (string)$where['step'],
				'mapping' => (string)$where['mapping'],
				'item' => (int)$where['item'],
			]
		);
	}//end logFailure()

	/**
	 * Map every item in the page, serially and in input order.
	 *
	 * The loop is plain on purpose — mapping is CPU-bound, so a concurrency
	 * pool would buy nothing and cost failure ordering (see class docblock).
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items.
	 *
	 * @throws FlowNodeException When a mapping fails and the policy is `stop`.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function mapEachItem(FlowNodeCall $call): array {
		$config = $call->config;
		$reference = trim((string)$config['mapping']);
		$settings = [
			'reference' => $reference,
			'templated' => FlowTemplate::hasPlaceholder(value: $reference),
			'step' => [
				'input' => trim((string)($config['input'] ?? '')),
				'ownership' => trim((string)($config['ownership'] ?? '')),
				'exists' => trim((string)($config['exists'] ?? '')),
			],
			'outputKey' => trim((string)($config['output'] ?? '')),
			'onError' => FlowNodeSupport::onErrorPolicy(config: $config, context: $call->context),
			'stepId' => FlowNodeSupport::stepId(config: $config, context: $call->context, nodeId: self::NODE_ID),
		];

		$this->resolvedMappings = [];
		$outputList = [];
		foreach (array_values($call->items) as $index => $item) {
			$outputList[] = $this->mapItem(item: $item, settings: ['index' => $index] + $settings);
		}

		return $outputList;
	}//end mapEachItem()

	/**
	 * Map one item, recording a failure on the item instead of aborting the page.
	 *
	 * @param array $item     The input item.
	 * @param array $settings The step settings: index (the item's index in the page), reference, templated,
	 *                        step, outputKey, onError, stepId.
	 *
	 * @return array The output item.
	 *
	 * @throws FlowNodeException When the mapping fails and the policy is `stop`.
	 */
	private function mapItem(array $item, array $settings): array {
		$json = (array)($item['json'] ?? []);
		$itemReference = $settings['reference'];

		try {
			$itemReference = $this->itemReference(json: $json, settings: $settings);
			$json = $this->mappedJson(json: $json, settings: ['reference' => $itemReference] + $settings);
		} catch (Throwable $exception) {
			$json[FlowNodeSupport::ERROR_KEY] = $this->failureState(
				exception: $exception,
				reference: $itemReference,
				where: ['step' => $settings['stepId'], 'item' => $settings['index'], 'onError' => $settings['onError']]
			);
		}

		return FlowItems::item(json: $json, binary: (array)($item['binary'] ?? []), fromItemIndex: $settings['index']);
	}//end mapItem()

	/**
	 * The mapping reference for one item: the authored one, or a templated one rendered against the item.
	 *
	 * @param array $json     The item's record.
	 * @param array $settings The step settings: reference, templated.
	 *
	 * @return string The item's mapping reference.
	 */
	private function itemReference(array $json, array $settings): string {
		if ($settings['templated'] !== true) {
			return $settings['reference'];
		}

		return FlowTemplate::renderReference(template: $settings['reference'], json: $json);
	}//end itemReference()

	/**
	 * Map one item's record and place the result on it.
	 *
	 * @param array $json     The item's record.
	 * @param array $settings The step settings, with `reference` already rendered for this item.
	 *
	 * @return array The resulting record.
	 *
	 * @throws FlowNodeException When the mapping fails.
	 */
	private function mappedJson(array $json, array $settings): array {
		$mapping = null;
		if ($settings['templated'] === true) {
			$mapping = $this->templatedMapping(name: $settings['reference']);
		}

		$mapped = $this->mapOne(json: $json, reference: $settings['reference'], step: $settings['step'], resolved: $mapping);

		return $this->applyResult(
			json: $json,
			mapped: $mapped,
			outputKey: $settings['outputKey'],
			where: ['mapping' => $settings['reference'], 'step' => $settings['stepId']]
		);
	}//end mappedJson()

	/**
	 * Place a mapped result onto its item's record.
	 *
	 * No output key means the mapped result REPLACES the record — the shape
	 * the downstream write step expects; a key routes it beside the original.
	 * A result that refuses the item is not placed: the record keeps what it
	 * had and carries the refusal under `_rejected`.
	 *
	 * @param array $json The item's record.
	 * @param array $mapped The mapped result.
	 * @param string $outputKey The author-named output key, or empty.
	 * @param array{mapping: string, step: string} $where The mapping and the step, recorded on a refusal.
	 *
	 * @return array The resulting record.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-a-refused-item-reaches-the-contracts-last-error-req-fng-004
	 */
	private function applyResult(array $json, array $mapped, string $outputKey, array $where): array {
		$rejection = FlowNodeSupport::rejectionOf(mapped: $mapped);
		if ($rejection !== null) {
			$json[FlowNodeSupport::REJECTED_KEY] = $rejection + $where;
			return $json;
		}

		if ($outputKey === '') {
			return $mapped;
		}

		return FlowTemplate::write(json: $json, path: $outputKey, value: $mapped);
	}//end applyResult()

	/**
	 * Map one item's input through the configured mapping.
	 *
	 * With an `ownership` mode the mapping object is read first, so its
	 * field owners travel with the very definition that is executed, and the
	 * result is narrowed to the writing side's fields when the item names an
	 * existing record (see {@see MappingOwnership}).
	 *
	 * @param array $json The item's record.
	 * @param string $reference The authored mapping reference.
	 * @param array{input: string, ownership: string, exists: string} $step The step's trimmed `input`
	 *        (dot-path to the input, or empty for the whole record), `ownership` (`inbound`, `outbound`,
	 *        or empty for no ownership rule) and `exists` (dot-path to the writing side's record id).
	 * @param ObjectEntity|null $resolved The mapping already resolved for a templated reference, or null.
	 *
	 * @return array The mapped result.
	 *
	 * @throws FlowNodeException When the input path resolves to no object, or
	 *                           the mapping does not declare an owner for
	 *                           every field.
	 *
	 * @spec openspec/changes/archive/2026-11-12-connectors-service-desk-templates/specs/service-desk-connectors/spec.md#requirement-every-mapped-field-has-an-owner-and-an-update-never-overwrites-the-other-sides-fields-req-sdc-002
	 */
	private function mapOne(
		array $json,
		string $reference,
		array $step,
		?ObjectEntity $resolved=null
	): array {
		$ownershipMode = $step['ownership'];
		$input = $this->inputOf(json: $json, source: ['input' => $step['input'], 'mapping' => $reference]);

		if ($ownershipMode === '') {
			return $this->mappingService->executeMapping(mapping: ($resolved ?? $reference), input: $input);
		}

		return $this->mapOwned(json: $json, owned: ['input' => $input, 'reference' => $reference, 'step' => $step, 'resolved' => $resolved]);
	}//end mapOne()

	/**
	 * Map with an ownership mode: narrow the result to the writing side's fields for an existing record.
	 *
	 * @param array $json  The item's record.
	 * @param array $owned The mapping `input`, the authored mapping `reference`, the `step`'s trimmed
	 *                     `ownership` and `exists`, and the mapping already `resolved` for a templated
	 *                     reference (an ObjectEntity, or null).
	 *
	 * @return array The mapped result.
	 *
	 * @throws FlowNodeException When the mapping is missing or declares no owner for a field.
	 */
	private function mapOwned(array $json, array $owned): array {
		$reference = $owned['reference'];
		$mappingObject = $this->ownedMapping(reference: $reference, resolved: $owned['resolved']);
		$definition = (array)$mappingObject->getObject();
		$ownership = MappingOwnership::ownersOf(definition: $definition, reference: $reference, l10n: $this->l10n);
		$mapped = $this->mappingService->executeMapping(mapping: $mappingObject, input: $owned['input']);

		$existing = '';
		if ($owned['step']['exists'] !== '') {
			$existing = FlowTemplate::lookup(path: $owned['step']['exists'], json: $json);
		}

		if (MappingOwnership::isEmpty(value: $existing) === true) {
			return $mapped;
		}

		return MappingOwnership::keepWriterFields(mapped: $mapped, ownership: $ownership, mode: $owned['step']['ownership']);
	}//end mapOwned()

	/**
	 * The mapping object an ownership mode reads: the one already resolved, else the one the reference names.
	 *
	 * @param string            $reference The authored mapping reference.
	 * @param ObjectEntity|null $resolved  The mapping already resolved for a templated reference, or null.
	 *
	 * @return ObjectEntity The mapping.
	 *
	 * @throws FlowNodeException When the mapping cannot be found.
	 */
	private function ownedMapping(string $reference, ?ObjectEntity $resolved): ObjectEntity {
		$mappingObject = ($resolved ?? $this->mappingService->findMapping(reference: $reference));
		if ($mappingObject === null) {
			throw new FlowNodeException(
				message: $this->l10n->t('The mapping "%1$s" could not be found.', [$reference]),
				details: ['kind' => 'mapping', 'mapping' => $reference]
			);
		}

		return $mappingObject;
	}//end ownedMapping()

	/**
	 * The part of the record the mapping reads.
	 *
	 * @param array $json   The item's record.
	 * @param array $source The dot-path to the `input` (empty for the whole record) and the authored `mapping`
	 *                      reference, for the failure details.
	 *
	 * @return array The mapping input.
	 *
	 * @throws FlowNodeException When the input path resolves to no object.
	 */
	private function inputOf(array $json, array $source): array {
		if ($source['input'] === '') {
			return $json;
		}

		$value = FlowTemplate::lookup(path: $source['input'], json: $json);
		if (is_array($value) === false) {
			throw $this->noInputObject(source: $source);
		}

		return $value;
	}//end inputOf()

	/**
	 * The failure for an input path that resolves to no object on the item.
	 *
	 * @param array $source The dot-path to the `input` and the authored `mapping` reference.
	 *
	 * @return FlowNodeException The failure.
	 */
	private function noInputObject(array $source): FlowNodeException {
		return new FlowNodeException(
			message: $this->l10n->t(
				'The "input" path "%1$s" did not resolve to an object on this item; nothing was mapped.',
				[$source['input']]
			),
			details: ['kind' => 'mapping', 'input' => $source['input'], 'mapping' => $source['mapping']]
		);
	}//end noInputObject()

	/**
	 * The mapping a templated reference names for one item, looked up once
	 * per distinct name in the run.
	 *
	 * Lookups made so far in this run are kept in `resolvedMappings`, by name.
	 *
	 * @param string $name The rendered mapping name.
	 *
	 * @return ObjectEntity The mapping.
	 *
	 * @throws FlowNodeException When the name resolves to no mapping.
	 *
	 * @spec openspec/specs/job-board-connectors/spec.md#requirement-a-flow-step-can-pick-its-source-and-mapping-per-item-req-jbc-001
	 */
	private function templatedMapping(string $name): ObjectEntity {
		if (array_key_exists($name, $this->resolvedMappings) === false) {
			$this->resolvedMappings[$name] = $this->resolveItemMapping(name: $name);
		}

		if ($this->resolvedMappings[$name] instanceof FlowNodeException) {
			throw $this->resolvedMappings[$name];
		}

		return $this->resolvedMappings[$name];
	}//end templatedMapping()

	/**
	 * Resolve one item's rendered mapping name, or say why there is none.
	 *
	 * A templated reference (for example `jobboard-{{ json.channel }}`) is
	 * rendered per item; each distinct name is looked up once per run by the
	 * caller, and an item whose name does not resolve fails on its own under
	 * the step's error policy.
	 *
	 * @param string $name The rendered mapping name.
	 *
	 * @return ObjectEntity|FlowNodeException The mapping, or the item's failure.
	 *
	 * @spec openspec/specs/job-board-connectors/spec.md#requirement-a-flow-step-can-pick-its-source-and-mapping-per-item-req-jbc-001
	 */
	private function resolveItemMapping(string $name): ObjectEntity|FlowNodeException {
		$mapping = null;
		if ($name !== '') {
			$mapping = $this->mappingService->findMapping(reference: $name);
		}

		if ($mapping !== null) {
			return $mapping;
		}

		return new FlowNodeException(
			message: $this->l10n->t('No mapping configured: "%1$s". This item is not mapped.', [$name]),
			details: ['kind' => 'mapping', 'mapping' => $name]
		);
	}//end resolveItemMapping()

	/**
	 * Normalise any failure into a raised node failure.
	 *
	 * @param Throwable $exception The underlying failure.
	 * @param string $reference The authored mapping reference.
	 *
	 * @return FlowNodeException The node failure to raise or record.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function asNodeFailure(Throwable $exception, string $reference): FlowNodeException {
		if ($exception instanceof FlowNodeException) {
			return $exception;
		}

		return new FlowNodeException(
			message: $this->l10n->t(
				'The mapping "%1$s" failed: %2$s',
				[$reference, $exception->getMessage()]
			),
			details: ['kind' => 'mapping', 'mapping' => $reference],
			previous: $exception
		);
	}//end asNodeFailure()
}//end class
