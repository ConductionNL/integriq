<?php

/**
 * Integriq Extend External Input flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `openconnector.extend-external-input`: runs one configured
 * `extend_external_input` Rule against every item in a page, through the same
 * `RuleService::extendExternalUrl()` the endpoint rule pipeline uses. Each
 * property the rule names holds a URL (or a list of URLs); the object behind it
 * is fetched, optionally validated against a schema, and added to the item under
 * `extendedParameters` and `body._extendedInput`.
 *
 * The step carries a rule reference, as `fetch-file` does, so the configuration
 * lives in one place: fixing the rule fixes every flow and endpoint using it.
 *
 * A referenced object that cannot be fetched or does not validate fails the
 * item. The endpoint answers that with a 400; a flow step never passes the item
 * on as if it were extended.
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

use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\Integriq\Service\ExternalUrlExtenderInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\Flow\FlowItems;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\ICallFlowNode;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigForm;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigKeys;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Runs one `extend_external_input` rule over a page of items.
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
class ExtendExternalInputNode implements ICallFlowNode, IFlowNodeConfigKeys, IFlowNodeConfigForm {
	use FlowNodePaletteDefaults;

	/**
	 * The step type. Frozen on `openconnector.*`, like every Integriq node id.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::EXTEND_EXTERNAL_INPUT;

	/**
	 * The rule type this step runs.
	 *
	 * @var string
	 */
	private const RULE_TYPE = 'extend_external_input';

	/**
	 * Constructor.
	 *
	 * @param ExternalUrlExtenderInterface $ruleService The rule engine that fetches and validates.
	 * @param ORObjectService $objects Loads the referenced rule.
	 * @param IL10N $l10n Translations.
	 * @param IURLGenerator $urlGenerator For the palette icon.
	 * @param LoggerInterface $logger Diagnostics.
	 */
	public function __construct(
		private readonly ExternalUrlExtenderInterface $ruleService,
		private readonly ORObjectService $objects,
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * The palette name.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Extend with external objects');
	}//end getDisplayName()

	/**
	 * What the step does, in the palette.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function getDescription(): string {
		return $this->l10n->t(
			'Runs a configured extend-external-input rule against every record: the objects behind the URLs it '
			. 'names are fetched, checked and added to the record.'
		);

	}//end getDescription()

	/**
	 * The palette icon.
	 *
	 * @return string The icon.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function getIcon(): string {
		return 'link-variant';
	}//end getIcon()

	/**
	 * The config vocabulary of the step.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function configKeys(): array {
		return ['rule', 'onError'];
	}//end configKeys()

	/**
	 * The fields this node is edited through.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function configForm(): array {
		return [
			[
				'key' => 'rule',
				'label' => $this->l10n->t('Extend-external-input rule'),
				'type' => 'select',
				'help' => $this->l10n->t('The configured rule naming which fields hold URLs, and the schema to check each object against.'),
				'required' => true,
				'optionsFrom' => '/apps/openregister/api/objects/integriq/rule',
			],
		];

	}//end configForm()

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
				$this->l10n->t('An extend-external-input step needs a rule to run: set "rule" to a configured extend-external-input rule.')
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

		$ruleRef = trim((string)$call->config['rule']);
		// A missing or wrongly-typed rule is a configuration error: it fails the
		// step whatever onError says, rather than marking every item.
		$rule = $this->resolveRule(ruleRef: $ruleRef);

		$onError = FlowNodeSupport::onErrorPolicy(config: $call->config, context: $call->context);
		$stepId = FlowNodeSupport::stepId(config: $call->config, context: $call->context, nodeId: self::NODE_ID);

		$outputList = [];
		foreach (array_values($call->items) as $index => $item) {
			$json = (array)($item['json'] ?? []);

			try {
				$json = $this->extendOne(rule: $rule, ruleRef: $ruleRef, json: $json);
			} catch (Throwable $exception) {
				$failure = $this->asNodeFailure(exception: $exception, ruleRef: $ruleRef);

				$this->logger->error(
					'[openconnector.extend-external-input] ' . $failure->getMessage(),
					['step' => $stepId, 'rule' => $ruleRef, 'item' => $index]
				);

				if ($onError === 'stop') {
					throw $failure;
				}

				$json[FlowNodeSupport::ERROR_KEY] = [
					'step' => $stepId,
					'node' => self::NODE_ID,
					'kind' => 'extend-external-input',
					'message' => $failure->getMessage(),
					'rule' => $ruleRef,
				];
			}//end try

			$outputList[] = FlowItems::item(
				json: $json,
				binary: (array)($item['binary'] ?? []),
				fromItemIndex: $index
			);
		}//end foreach

		return $outputList;

	}//end execute()

	/**
	 * Load the rule the step names and check it is the right type.
	 *
	 * @param string $ruleRef The rule's uuid or slug.
	 *
	 * @return ObjectEntity The rule.
	 *
	 * @throws FlowNodeException When it is missing or not an extend-external-input rule.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function resolveRule(string $ruleRef): ObjectEntity {
		try {
			$rule = $this->objects->find(
				id: $ruleRef,
				options: new ObjectFindOptions(register: 'integriq', schema: 'rule')
			);
		} catch (Throwable $exception) {
			$rule = null;
		}

		if ($rule === null) {
			throw new FlowNodeException(
				message: $this->l10n->t('Extend-external-input rule "%1$s" was not found.', [$ruleRef]),
				details: ['kind' => 'extend-external-input', 'rule' => $ruleRef]
			);
		}

		$type = trim((string)($rule->getObject()['type'] ?? ''));
		if ($type !== self::RULE_TYPE) {
			throw new FlowNodeException(
				message: $this->l10n->t('Rule "%1$s" is of type "%2$s", not extend_external_input.', [$ruleRef, $type]),
				details: ['kind' => 'extend-external-input', 'rule' => $ruleRef]
			);
		}

		return $rule;

	}//end resolveRule()

	/**
	 * Extend one record.
	 *
	 * The rule answers a field it cannot use with the endpoint's 400 response;
	 * here that becomes a failure naming the field, never a record passed on
	 * unextended.
	 *
	 * @param ObjectEntity $rule The rule.
	 * @param string $ruleRef The rule's reference, for the message.
	 * @param array $json The record.
	 *
	 * @return array The extended record.
	 *
	 * @throws FlowNodeException When a referenced object cannot be fetched or does not validate.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function extendOne(ObjectEntity $rule, string $ruleRef, array $json): array {
		$result = $this->ruleService->extendExternalUrl(rule: $rule, data: $json);
		if ($result instanceof JSONResponse === false) {
			return $result;
		}

		$data = (array)$result->getData();
		$field = (string)($data['errors'][0]['name'] ?? '');

		throw new FlowNodeException(
			message: $this->l10n->t(
				'Extend-external-input rule "%1$s" failed: %2$s',
				[$ruleRef, (string)($data['error'] ?? $data['message'] ?? 'invalid input')]
			),
			details: ['kind' => 'extend-external-input', 'rule' => $ruleRef, 'field' => $field]
		);

	}//end extendOne()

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
			message: $this->l10n->t(
				'Extend-external-input rule "%1$s" failed: %2$s',
				[$ruleRef, $exception->getMessage()]
			),
			details: ['kind' => 'extend-external-input', 'rule' => $ruleRef],
			previous: $exception
		);

	}//end asNodeFailure()
}//end class
