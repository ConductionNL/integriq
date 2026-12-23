<?php

/**
 * Integriq ContractMergeNode flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `integriq.contract-merge`: the two-way step of a synchronization. Per item it
 * compares the configured fields of the source record and the target record
 * with the contract's `fieldHashes` (the hashes of the values both sides agreed
 * on at the last sync) and decides per field which side's value wins
 * (FieldMerge). The item gets `_merge`: the values to write to the target, the
 * values to write back to the source, the conflicts, the new field hashes for
 * contract-commit to store, and an outcome. A conflict also goes on the target
 * object's audit trail as `sync.conflict`.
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
 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-three-way-field-merge-decides-which-side-wins-req-fss-006
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\Integriq\Service\Synchronization\FieldMerge;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\ObjectActivityAuditInterface;
use OCA\OpenRegister\Service\Flow\FlowItems;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\ICallFlowNode;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigForm;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigKeys;
use OCA\OpenRegister\Service\Flow\IFlowWriteSimulation;
use OCP\IL10N;
use OCP\WorkflowEngine\IManager;
use Override;
use Psr\Log\LoggerInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Merges the configured fields of a source record and its target, field by field.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) FlowTemplate, FlowItems, FlowNodeSupport, FlowConfigGuard and FieldMerge::hash are pure helpers.
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) A flow node implements the engine's interfaces and uses the shared flow helpers.
 *
 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-three-way-field-merge-decides-which-side-wins-req-fss-006
 */
class ContractMergeNode implements ICallFlowNode, IFlowNodeConfigKeys, IFlowNodeConfigForm, IFlowWriteSimulation {

	/**
	 * The step type.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::CONTRACT_MERGE;

	/**
	 * The defaults of the item paths the step reads and writes.
	 *
	 * @var array<string, string>
	 */
	private const DEFAULT_PATHS = [
		'sourcePath' => 'source',
		'targetPath' => 'target',
		'contractPath' => 'contract',
		'auditObjectPath' => 'contract.targetId',
		'output' => '_merge',
	];

	/**
	 * Constructor.
	 *
	 * @param SynchronizationContractServiceInterface $contracts Reads a contract's field hashes when the item's stamp lacks them.
	 * @param ObjectActivityAuditInterface            $audit     The target object's audit trail.
	 * @param IL10N                                   $l10n      Translations.
	 * @param LoggerInterface                         $logger    Where a failed item is logged.
	 */
	public function __construct(
		private readonly SynchronizationContractServiceInterface $contracts,
		private readonly ObjectActivityAuditInterface $audit,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The step type.
	 *
	 * @return string The type identifier.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-three-way-field-merge-decides-which-side-wins-req-fss-006
	 */
	public function getId(): string {
		return self::NODE_ID;
	}//end getId()

	/**
	 * The palette name.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-three-way-field-merge-decides-which-side-wins-req-fss-006
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Merge changes from both sides');
	}//end getDisplayName()

	/**
	 * What the step does, in the palette.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-three-way-field-merge-decides-which-side-wins-req-fss-006
	 */
	public function getDescription(): string {
		return $this->l10n->t(
			'Compares each field of the source and the target with the last synced value. The side that changed wins; '
			. 'when both changed, the later change wins and the conflict is recorded.'
		);
	}//end getDescription()

	/**
	 * The palette icon.
	 *
	 * @return string The icon.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-three-way-field-merge-decides-which-side-wins-req-fss-006
	 */
	public function getIcon(): string {
		return 'call-merge';
	}//end getIcon()

	/**
	 * Available to admin and user flows.
	 *
	 * @param int $scope The workflow scope.
	 *
	 * @return bool Whether the step may be used there.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-three-way-field-merge-decides-which-side-wins-req-fss-006
	 */
	public function isAvailableForScope(int $scope): bool {
		return in_array($scope, [IManager::SCOPE_ADMIN, IManager::SCOPE_USER], true);
	}//end isAvailableForScope()

	/**
	 * The config vocabulary of the step.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-three-way-field-merge-decides-which-side-wins-req-fss-006
	 */
	public function configKeys(): array {
		return ['fields', 'direction', 'sourceTimePath', 'targetTimePath', 'onError', ...array_keys(self::DEFAULT_PATHS)];
	}//end configKeys()

	/**
	 * The fields this node is edited through.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-three-way-field-merge-decides-which-side-wins-req-fss-006
	 */
	public function configForm(): array {
		return [
			[
				'key' => 'fields',
				'label' => $this->l10n->t('Fields'),
				'type' => 'list',
				'help' => $this->l10n->t('The fields to merge, as dot paths within the source and the target record.'),
				'required' => true,
			],
			[
				'key' => 'direction',
				'label' => $this->l10n->t('Direction'),
				'type' => 'select',
				'help' => $this->l10n->t('Both ways, or only one side is written.'),
				'options' => [
					['value' => 'both', 'label' => $this->l10n->t('Both ways')],
					['value' => FieldMerge::TO_TARGET, 'label' => $this->l10n->t('Source to target only')],
					['value' => FieldMerge::TO_SOURCE, 'label' => $this->l10n->t('Target to source only')],
				],
			],
			[
				'key' => 'sourceTimePath',
				'label' => $this->l10n->t('Source change time'),
				'type' => 'text',
				'help' => $this->l10n->t('The item path of the time the source record last changed.'),
			],
			[
				'key' => 'targetTimePath',
				'label' => $this->l10n->t('Target change time'),
				'type' => 'text',
				'help' => $this->l10n->t('The item path of the time the target record last changed.'),
			],
			FlowNodeSupport::onErrorField(l10n: $this->l10n),
		];
	}//end configForm()

	/**
	 * Refuse a configuration this node cannot honour.
	 *
	 * @param array $config The step's configuration.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the fields or direction are invalid.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-three-way-field-merge-decides-which-side-wins-req-fss-006
	 */
	public function validateConfig(array $config): void {
		if (FlowConfigPaths::isPathList(value: ($config['fields'] ?? null)) === false) {
			throw new UnexpectedValueException($this->l10n->t('A merge step needs "fields": a list of field paths.'));
		}

		if (in_array(($config['direction'] ?? 'both'), FieldMerge::DIRECTIONS, true) === false) {
			throw new UnexpectedValueException($this->l10n->t('The "direction" of a merge step must be "both", "toTarget" or "toSource".'));
		}

		if (isset($config['output']) === true) {
			FlowConfigGuard::assertOutputKeyAllowed(outputKey: (string)$config['output'], l10n: $this->l10n);
		}

		FlowNodeSupport::assertOnError(config: $config, l10n: $this->l10n);
	}//end validateConfig()

	/**
	 * Merge every item.
	 *
	 * @param FlowNodeCall $call The items, the step configuration and the run context.
	 *
	 * @return array The items, each with its merge result.
	 *
	 * @throws UnexpectedValueException When the configuration is invalid.
	 * @throws FlowNodeException        When an item fails and the step stops on error.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-three-way-field-merge-decides-which-side-wins-req-fss-006
	 */
	public function execute(FlowNodeCall $call): array {
		if ($call->items === []) {
			return [];
		}

		$this->validateConfig(config: $call->config);
		$step = $this->settings(config: $call->config);
		$step['stepId']  = FlowNodeSupport::stepId(config: $call->config, context: $call->context, nodeId: self::NODE_ID);
		$step['onError'] = FlowNodeSupport::onErrorPolicy(config: $call->config, context: $call->context);
		$step['audit']   = FlowNodeSupport::isDryRun(context: $call->context) === false;

		$out      = [];
		$outcomes = [];
		foreach (array_values($call->items) as $index => $item) {
			$json = $this->mergeOne(json: (array)($item['json'] ?? []), step: $step, index: $index);
			$outcome = (string)(FlowTemplate::lookup(path: $step['output'] . '.outcome', json: $json) ?? 'failed');
			$outcomes[$outcome] = (($outcomes[$outcome] ?? 0) + 1);
			$out[] = FlowItems::item(json: $json, binary: (array)($item['binary'] ?? []), fromItemIndex: $index);
		}

		FlowNodeSupport::report(
			context: $call->context,
			key: 'merge',
			report: array_map(static fn (int $count): array => ['count' => $count], $outcomes)
		);

		return $out;
	}//end execute()

	/**
	 * A dry run merges every item like a run, and writes no conflict on any audit trail.
	 *
	 * The merge itself only computes; the conflicts are the step's one write, and
	 * a dry-run context switches them off.
	 *
	 * @param FlowNodeCall $call The items, the step configuration and the dry run's context.
	 *
	 * @return array The items, each with its merge result.
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-dry-run-performs-the-reading-steps-and-simulates-the-writing-steps-req-fng-003
	 */
	#[Override]
	public function simulate(FlowNodeCall $call): array {
		return $this->execute(call: $call);
	}//end simulate()

	/**
	 * The step's paths and options, defaults filled in.
	 *
	 * @param array<string, mixed> $config The step configuration.
	 *
	 * @return array<string, mixed> The settings.
	 */
	private function settings(array $config): array {
		$step = [
			'fields' => array_values(array_map('trim', $config['fields'])),
			'direction' => (string)($config['direction'] ?? 'both'),
			'sourceTimePath' => trim((string)($config['sourceTimePath'] ?? '')),
			'targetTimePath' => trim((string)($config['targetTimePath'] ?? '')),
		];
		foreach (self::DEFAULT_PATHS as $key => $default) {
			$step[$key] = trim((string)($config[$key] ?? ''));
			if ($step[$key] === '') {
				$step[$key] = $default;
			}
		}

		return $step;
	}//end settings()

	/**
	 * Merge one item, or carry its failure as error state when the step continues on error.
	 *
	 * @param array<string, mixed> $json  The item.
	 * @param array<string, mixed> $step  The settings.
	 * @param int                  $index The item's index, for the log line.
	 *
	 * @return array<string, mixed> The item with its merge result.
	 *
	 * @throws FlowNodeException When the item fails and the step stops on error.
	 */
	private function mergeOne(array $json, array $step, int $index): array {
		try {
			return FlowTemplate::write(json: $json, path: $step['output'], value: $this->result(json: $json, step: $step));
		} catch (Throwable $exception) {
			$failure = new FlowNodeException(
				message: $this->l10n->t('The merge failed: %1$s', [$exception->getMessage()]),
				details: ['kind' => 'contract-merge', 'step' => $step['stepId'], 'item' => $index],
				previous: $exception
			);
			$this->logger->error('[' . self::NODE_ID . '] ' . $failure->getMessage(), ['step' => $step['stepId'], 'item' => $index]);
			if ($step['onError'] === 'stop') {
				throw $failure;
			}

			$json[FlowNodeSupport::ERROR_KEY] = ['step' => $step['stepId'], 'node' => self::NODE_ID, 'message' => $failure->getMessage()];
			return $json;
		}//end try
	}//end mergeOne()

	/**
	 * The merge result of one item; conflicts go on the target's audit trail.
	 *
	 * @param array<string, mixed> $json The item.
	 * @param array<string, mixed> $step The settings.
	 *
	 * @return array<string, mixed> outcome, toTarget, toSource, conflicts and fieldHashes.
	 */
	private function result(array $json, array $step): array {
		$values = ['source' => [], 'target' => []];
		foreach (['source', 'target'] as $side) {
			$record = (array)(FlowTemplate::lookup(path: $step[$side . 'Path'], json: $json) ?? []);
			foreach ($step['fields'] as $field) {
				$values[$side][$field] = FlowTemplate::lookup(path: $field, json: $record);
			}
		}

		$times = [
			'source' => self::timeAt(path: $step['sourceTimePath'], json: $json),
			'target' => self::timeAt(path: $step['targetTimePath'], json: $json),
		];
		$decisions = (new FieldMerge())->merge(
			synced: $this->fieldHashes(stamp: (array)(FlowTemplate::lookup(path: $step['contractPath'], json: $json) ?? [])),
			values: $values,
			times: $times,
			direction: $step['direction']
		);

		$result = ['outcome' => FieldMerge::UNCHANGED, 'toTarget' => [], 'toSource' => [], 'conflicts' => [], 'fieldHashes' => []];
		foreach ($decisions as $field => $decision) {
			$result['fieldHashes'][$field] = FieldMerge::hash(value: $decision['value']);
			if ($decision['action'] !== FieldMerge::UNCHANGED) {
				$result[$decision['action']][$field] = $decision['value'];
			}

			if ($decision['conflict'] !== null) {
				$result['conflicts'][] = $decision['conflict'];
			}
		}

		$result['outcome'] = self::outcome(result: $result);
		if ($step['audit'] === true) {
			$this->auditConflicts(conflicts: $result['conflicts'], objectUuid: FlowTemplate::lookup(path: $step['auditObjectPath'], json: $json));
		}

		return $result;
	}//end result()

	/**
	 * The field hashes of the item's contract: from the stamp, else read by the contract's uuid.
	 *
	 * A contract without field hashes (never merged before) gives none, so every
	 * field with a value counts as changed on its side.
	 *
	 * @param array<string, mixed> $stamp The contract stamp contract-match put on the item.
	 *
	 * @return array<string, string> The hash per field.
	 */
	private function fieldHashes(array $stamp): array {
		if (is_array($stamp['fieldHashes'] ?? null) === true) {
			return array_filter($stamp['fieldHashes'], 'is_string');
		}

		$uuid = (string)($stamp['contractUuid'] ?? '');
		if ($uuid === '') {
			return [];
		}

		return array_filter((array)($this->contracts->find(id: $uuid)['fieldHashes'] ?? []), 'is_string');
	}//end fieldHashes()

	/**
	 * Write each conflict on the target object's audit trail.
	 *
	 * @param list<array<string, mixed>> $conflicts  The conflicts.
	 * @param mixed                      $objectUuid The target object's uuid; nothing is written without one.
	 *
	 * @return void
	 */
	private function auditConflicts(array $conflicts, mixed $objectUuid): void {
		if (is_string($objectUuid) === false || trim($objectUuid) === '') {
			return;
		}

		foreach ($conflicts as $conflict) {
			$this->audit->record(objectUuid: $objectUuid, action: FieldMerge::CONFLICT_ACTION, context: $conflict);
		}
	}//end auditConflicts()

	/**
	 * The item outcome: unchanged, toTarget, toSource, or both when both sides get a write.
	 *
	 * @param array<string, mixed> $result The merge result.
	 *
	 * @return string The outcome.
	 */
	private static function outcome(array $result): string {
		if ($result['toTarget'] !== [] && $result['toSource'] !== []) {
			return 'both';
		}

		if ($result['toTarget'] !== []) {
			return FieldMerge::TO_TARGET;
		}

		if ($result['toSource'] !== []) {
			return FieldMerge::TO_SOURCE;
		}

		return FieldMerge::UNCHANGED;
	}//end outcome()

	/**
	 * A side's change time from the item, or null without a path.
	 *
	 * @param string               $path The item path.
	 * @param array<string, mixed> $json The item.
	 *
	 * @return mixed The time.
	 */
	private static function timeAt(string $path, array $json): mixed {
		if ($path === '') {
			return null;
		}

		return FlowTemplate::lookup(path: $path, json: $json);
	}//end timeAt()
}//end class
