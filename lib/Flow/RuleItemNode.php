<?php

/**
 * Integriq RuleItemNode.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The per-item loop of a flow step that runs one configured Rule against every
 * item: resolve the rule once (a missing or wrongly-typed rule fails the step
 * whatever `onError` says), run it per item, and on a failure either end the run
 * (`stop`) or mark the item with `__error` naming the rule (`continue`). Never
 * passes an item on as if the rule had done its work.
 *
 * @category Service
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://Integriq.app
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use Exception;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowItems;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\ICallFlowNode;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigForm;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigKeys;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\WorkflowEngine\IManager;
use Psr\Log\LoggerInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Base of a step that runs one rule per item.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The count is the engine
 * vocabulary itself — the three node interfaces plus FlowItems and the
 * shared guards — the same fan-in every sibling node carries (they sit in
 * phpmd.baseline.xml for the identical reason).
 * @SuppressWarnings(PHPMD.StaticAccess) FlowConfigGuard, FlowNodeSupport
 * and FlowTemplate are the shared static helpers every Integriq node
 * validates and templates through, and FlowItems is OpenRegister's static
 * item reader with no instance API; instantiating them would add state to
 * say the same thing.
 */
abstract class RuleItemNode implements ICallFlowNode, IFlowNodeConfigKeys, IFlowNodeConfigForm {

	/**
	 * The step type; every concrete node overrides it with its FlowNodeIds value.
	 */
	public const NODE_ID = '';

	/**
	 * The rule of the page being run, for rule classes that take the entity.
	 *
	 * @var ObjectEntity|null
	 */
	protected ?ObjectEntity $rule = null;

	/**
	 * Constructor.
	 *
	 * @param FlowRuleLookup $rules Resolves the named rule.
	 * @param IL10N $l10n Translations.
	 * @param IURLGenerator $urlGenerator For the palette icon.
	 * @param LoggerInterface $logger Diagnostics.
	 */
	public function __construct(
		protected readonly FlowRuleLookup $rules,
		protected readonly IL10N $l10n,
		protected readonly IURLGenerator $urlGenerator,
		protected readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * The step type: the subclass's own NODE_ID.
	 *
	 * @return string The type identifier.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function getId(): string {
		return static::NODE_ID;
	}//end getId()

	/**
	 * The rule type this step runs.
	 *
	 * @return string The rule type.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	abstract protected function ruleType(): string;

	/**
	 * Run the rule for one record.
	 *
	 * @param array $json The record.
	 * @param array $ruleConfig The rule's configuration for its type.
	 * @param array $config The step's configuration.
	 *
	 * @return array The record after the rule.
	 *
	 * @throws Exception When the rule cannot do its work for this record.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	abstract protected function runOne(array $json, array $ruleConfig, array $config): array;

	/**
	 * Whether the node is offered in the given scope: admin and user.
	 *
	 * @param int $scope The scope constant.
	 *
	 * @return boolean Whether it is available.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function isAvailableForScope(int $scope): bool {
		return in_array($scope, [IManager::SCOPE_ADMIN, IManager::SCOPE_USER], true);
	}//end isAvailableForScope()

	/**
	 * Refuse a configuration this node cannot honour.
	 *
	 * @param array $config The step's authored configuration.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the rule reference is missing.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function validateConfig(array $config): void {
		if (trim((string)($config['rule'] ?? '')) === '') {
			throw new UnexpectedValueException(
				$this->l10n->t('This step needs a rule to run: set "rule" to a configured %1$s rule.', [$this->ruleType()])
			);
		}

	}//end validateConfig()

	/**
	 * Run the rule over every item in the page.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items.
	 *
	 * @throws FlowNodeException When the rule cannot be resolved, or an item fails under `stop`.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function execute(FlowNodeCall $call): array {
		if ($call->items === []) {
			return [];
		}

		$this->validateConfig(config: $call->config);

		$run = $this->runOf(call: $call);

		$outputList = [];
		foreach (array_values($call->items) as $index => $item) {
			$json         = $this->itemJson(json: (array)($item['json'] ?? []), index: $index, run: $run);
			$outputList[] = FlowItems::item(json: $json, binary: (array)($item['binary'] ?? []), fromItemIndex: $index);
		}

		return $outputList;

	}//end execute()

	/**
	 * What every item of this call runs with: the rule, its configuration, the error policy and the step id.
	 *
	 * @param FlowNodeCall $call The node call.
	 *
	 * @return array The run: ruleRef, ruleConfig, config, onError and stepId.
	 *
	 * @throws FlowNodeException When the rule cannot be resolved or has no required configuration.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function runOf(FlowNodeCall $call): array {
		$ruleRef = trim((string)$call->config['rule']);

		return [
			'ruleRef'    => $ruleRef,
			'ruleConfig' => $this->resolveRuleConfig(ruleRef: $ruleRef),
			'config'     => $call->config,
			'onError'    => FlowNodeSupport::onErrorPolicy(config: $call->config, context: $call->context),
			'stepId'     => FlowNodeSupport::stepId(config: $call->config, context: $call->context, nodeId: $this->getId()),
		];
	}//end runOf()

	/**
	 * Resolve the rule and return its configuration for this node's kind.
	 *
	 * @param string $ruleRef The rule reference from the node configuration.
	 *
	 * @return array The rule's configuration under this node's configuration key.
	 *
	 * @throws FlowNodeException When the rule cannot be resolved or has no required configuration.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function resolveRuleConfig(string $ruleRef): array {
		$this->rule = $this->rules->find(ruleRef: $ruleRef, type: $this->ruleType(), kind: $this->kind());
		$ruleConfig = (array)($this->rule->getObject()['configuration'][$this->configurationKey()] ?? []);
		if ($ruleConfig === [] && $this->requiresConfiguration() === true) {
			throw new FlowNodeException(
				message: $this->l10n->t('Rule "%1$s" has no %2$s configuration.', [$ruleRef, $this->configurationKey()]),
				details: ['kind' => $this->kind(), 'rule' => $ruleRef]
			);
		}

		return $ruleConfig;
	}//end resolveRuleConfig()

	/**
	 * Run the rule on one item's JSON; a failure is marked on the item unless the policy is `stop`.
	 *
	 * @param array $json  The item's JSON.
	 * @param int   $index The item's index.
	 * @param array $run   The run: ruleRef, ruleConfig, config, onError and stepId.
	 *
	 * @return array The output JSON.
	 *
	 * @throws FlowNodeException When the item fails under `stop`.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function itemJson(array $json, int $index, array $run): array {
		try {
			return $this->runOne(json: $json, ruleConfig: $run['ruleConfig'], config: $run['config']);
		} catch (Throwable $exception) {
			$failure = $this->asNodeFailure(exception: $exception, ruleRef: $run['ruleRef']);
		}

		$context = ['step' => $run['stepId'], 'rule' => $run['ruleRef'], 'item' => $index];
		$this->logger->error('[' . $this->getId() . '] ' . $failure->getMessage(), $context);

		if ($run['onError'] === 'stop') {
			throw $failure;
		}

		$json[FlowNodeSupport::ERROR_KEY] = $this->errorEntry(message: $failure->getMessage(), run: $run);

		return $json;
	}//end itemJson()

	/**
	 * The error entry a failed item carries under the error key.
	 *
	 * @param string $message The failure message.
	 * @param array  $run     The run: ruleRef and stepId are read.
	 *
	 * @return array The error entry.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function errorEntry(string $message, array $run): array {
		return [
			'step' => $run['stepId'],
			'node' => $this->getId(),
			'kind' => $this->kind(),
			'message' => $message,
			'rule' => $run['ruleRef'],
		];
	}//end errorEntry()

	/**
	 * Where the rule keeps its configuration: under its type unless the rule says otherwise.
	 *
	 * @return string The configuration key.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	protected function configurationKey(): string {
		return $this->ruleType();
	}//end configurationKey()

	/**
	 * Whether a rule without configuration is refused. Rules with usable defaults say no.
	 *
	 * @return boolean Whether configuration is required.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	protected function requiresConfiguration(): bool {
		return true;
	}//end requiresConfiguration()

	/**
	 * The object id on a record, at the step's `objectIdPath` (default `id`).
	 *
	 * @param array $json The record.
	 * @param array $config The step's configuration.
	 *
	 * @return string The object id.
	 *
	 * @throws Exception When the record carries none.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	protected function objectId(array $json, array $config): string {
		$path = trim((string)($config['objectIdPath'] ?? ''));
		if ($path === '') {
			$path = 'id';
		}

		$raw = FlowTemplate::lookup(path: $path, json: $json);
		$objectId = '';
		if (is_scalar($raw) === true) {
			$objectId = trim((string)$raw);
		}

		if ($objectId === '') {
			throw new Exception($this->l10n->t('The record has no object id at "%1$s".', [$path]));
		}

		return $objectId;

	}//end objectId()

	/**
	 * The failure kind: the node id without its app prefix.
	 *
	 * @return string The kind.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function kind(): string {
		return substr($this->getId(), (strpos($this->getId(), '.') + 1));
	}//end kind()

	/**
	 * Wrap a failure so the run log names the rule that produced it.
	 *
	 * @param Throwable $exception The original failure.
	 * @param string $ruleRef The rule reference.
	 *
	 * @return FlowNodeException The wrapped failure.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function asNodeFailure(Throwable $exception, string $ruleRef): FlowNodeException {
		if ($exception instanceof FlowNodeException) {
			return $exception;
		}

		return new FlowNodeException(
			message: $this->l10n->t('Rule "%1$s" failed: %2$s', [$ruleRef, $exception->getMessage()]),
			details: ['kind' => $this->kind(), 'rule' => $ruleRef],
			previous: $exception
		);

	}//end asNodeFailure()
}//end class
