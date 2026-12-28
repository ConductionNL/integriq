<?php

/**
 * Integriq Download flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `openconnector.download`: runs one configured `download` Rule against every
 * item in a page. The endpoint pipeline answers that rule with the file as the
 * response; a flow step attaches the file to the item instead, under
 * `binary.<binaryProperty>` as `{data (base64), mimeType, fileName, fileSize}`,
 * so a later step (a webhook response, a write-file, a source call) can use it.
 * Which file is served is decided by {@see DownloadRuleFile}, the same class the
 * endpoint uses.
 *
 * An item without an object id, an object that is not there, or a file that
 * cannot be determined fails the item; nothing is passed on as if it were
 * downloaded.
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
use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\Integriq\Service\DownloadRuleFile;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\Flow\FlowItems;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\ICallFlowNode;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigForm;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigKeys;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Runs one `download` rule over a page of items.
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
class DownloadNode implements ICallFlowNode, IFlowNodeConfigKeys, IFlowNodeConfigForm {
	use FlowNodePaletteDefaults;

	/**
	 * The step type. Frozen on `openconnector.*`, like every Integriq node id.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::DOWNLOAD;

	/**
	 * The rule type this step runs.
	 *
	 * @var string
	 */
	private const RULE_TYPE = 'download';

	/**
	 * Where the object id sits on an item when the step does not say otherwise.
	 *
	 * @var string
	 */
	private const DEFAULT_OBJECT_ID_PATH = 'id';

	/**
	 * The binary key the file is attached under when the step does not say otherwise.
	 *
	 * @var string
	 */
	private const DEFAULT_BINARY_PROPERTY = 'data';

	/**
	 * Constructor.
	 *
	 * @param DownloadRuleFile $downloadFile Picks the file the rule serves.
	 * @param ORObjectService $objects Loads the rule and the objects.
	 * @param IL10N $l10n Translations.
	 * @param IURLGenerator $urlGenerator For the palette icon.
	 * @param LoggerInterface $logger Diagnostics.
	 */
	public function __construct(
		private readonly DownloadRuleFile $downloadFile,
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
		return $this->l10n->t('Download file');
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
			'Runs a configured download rule against every record and attaches the object\'s file to the record, '
			. 'so a later step can send or store it.'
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
		return 'download';
	}//end getIcon()

	/**
	 * The config vocabulary of the step.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function configKeys(): array {
		return ['rule', 'objectIdPath', 'binaryProperty', 'onError'];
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
				'label' => $this->l10n->t('Download rule'),
				'type' => 'select',
				'help' => $this->l10n->t('The configured rule saying which file of the object to take.'),
				'required' => true,
				'optionsFrom' => '/apps/openregister/api/objects/integriq/rule',
			],
			[
				'key' => 'objectIdPath',
				'label' => $this->l10n->t('Object id path'),
				'type' => 'text',
				'help' => $this->l10n->t('Dot-path to the object\'s id on each record. Defaults to "id".'),
			],
			[
				'key' => 'binaryProperty',
				'label' => $this->l10n->t('Attach as'),
				'type' => 'text',
				'help' => $this->l10n->t('The name the file is attached under on the record. Defaults to "data".'),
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
				$this->l10n->t('A download step needs a rule to run: set "rule" to a configured download rule.')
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
		// A missing or wrongly-typed rule fails the step whatever onError says.
		$ruleConfig = $this->resolveRuleConfig(ruleRef: $ruleRef);

		$settings = [
			'ruleRef' => $ruleRef,
			'ruleConfig' => $ruleConfig,
			'idPath' => FlowConfigPaths::pathOrDefault(value: ($call->config['objectIdPath'] ?? null), default: self::DEFAULT_OBJECT_ID_PATH),
			'property' => FlowConfigPaths::pathOrDefault(value: ($call->config['binaryProperty'] ?? null), default: self::DEFAULT_BINARY_PROPERTY),
			'onError' => FlowNodeSupport::onErrorPolicy(config: $call->config, context: $call->context),
			'stepId' => FlowNodeSupport::stepId(config: $call->config, context: $call->context, nodeId: self::NODE_ID),
		];

		$outputList = [];
		foreach (array_values($call->items) as $index => $item) {
			$outputList[] = $this->downloadItem(item: $item, settings: ['index' => $index] + $settings);
		}

		return $outputList;

	}//end execute()

	/**
	 * Download one item's file into its binary slot, or record why it failed.
	 *
	 * @param array $item     The input item.
	 * @param array $settings The step settings: index (the item's index in the page), ruleRef, ruleConfig, idPath,
	 *                        property, onError, stepId.
	 *
	 * @return array The output item.
	 *
	 * @throws FlowNodeException When the download fails and onError is `stop`.
	 */
	private function downloadItem(array $item, array $settings): array {
		$json = (array)($item['json'] ?? []);
		$binary = (array)($item['binary'] ?? []);

		try {
			$binary[$settings['property']] = $this->downloadOne(json: $json, ruleConfig: $settings['ruleConfig'], idPath: $settings['idPath']);
		} catch (Throwable $exception) {
			$json[FlowNodeSupport::ERROR_KEY] = $this->failureState(exception: $exception, settings: $settings);
		}

		return FlowItems::item(json: $json, binary: $binary, fromItemIndex: $settings['index']);
	}//end downloadItem()

	/**
	 * Log a failed download and return the error state the item carries.
	 *
	 * @param Throwable $exception The failure.
	 * @param array     $settings  The step settings: index, ruleRef, onError, stepId.
	 *
	 * @return array The error state.
	 *
	 * @throws FlowNodeException When onError is `stop`.
	 */
	private function failureState(Throwable $exception, array $settings): array {
		$failure = $this->asNodeFailure(exception: $exception, ruleRef: $settings['ruleRef']);
		$this->logger->error(
			'[openconnector.download] ' . $failure->getMessage(),
			['step' => $settings['stepId'], 'rule' => $settings['ruleRef'], 'item' => $settings['index']]
		);

		if ($settings['onError'] === 'stop') {
			throw $failure;
		}

		return self::errorState(failure: $failure, settings: $settings);
	}//end failureState()

	/**
	 * The error state an item carries after a failed download.
	 *
	 * @param FlowNodeException $failure  The failure.
	 * @param array             $settings The step settings: ruleRef, stepId.
	 *
	 * @return array The error state.
	 */
	private static function errorState(FlowNodeException $failure, array $settings): array {
		return [
			'step' => $settings['stepId'],
			'node' => self::NODE_ID,
			'kind' => 'download',
			'message' => $failure->getMessage(),
			'rule' => $settings['ruleRef'],
		];
	}//end errorState()

	/**
	 * Load the rule the step names, check its type, and return its configuration.
	 *
	 * @param string $ruleRef The rule's uuid or slug.
	 *
	 * @return array The rule's configuration.
	 *
	 * @throws FlowNodeException When it is missing or not a download rule.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function resolveRuleConfig(string $ruleRef): array {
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
				message: $this->l10n->t('Download rule "%1$s" was not found.', [$ruleRef]),
				details: ['kind' => 'download', 'rule' => $ruleRef]
			);
		}

		$ruleData = $rule->getObject();
		$type = trim((string)($ruleData['type'] ?? ''));
		if ($type !== self::RULE_TYPE) {
			throw new FlowNodeException(
				message: $this->l10n->t('Rule "%1$s" is of type "%2$s", not download.', [$ruleRef, $type]),
				details: ['kind' => 'download', 'rule' => $ruleRef]
			);
		}

		return (array)($ruleData['configuration'] ?? []);

	}//end resolveRuleConfig()

	/**
	 * Take the file for one record.
	 *
	 * @param array $json The record.
	 * @param array $ruleConfig The rule's configuration.
	 * @param string $idPath Dot-path to the object's id.
	 *
	 * @return array The binary attachment.
	 *
	 * @throws Exception When the record names no object, the object is not there or the file cannot be determined.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function downloadOne(array $json, array $ruleConfig, string $idPath): array {
		$object = $this->objectOf(json: $json, idPath: $idPath);
		$file = $this->downloadFile->find(
			object: $object,
			config: $ruleConfig,
			parameters: (array)($json['parameters'] ?? [])
		);

		$content = $file->getContent();

		return [
			'data' => base64_encode($content),
			'mimeType' => $file->getMimeType(),
			'fileName' => $file->getName(),
			'fileSize' => strlen($content),
		];

	}//end downloadOne()

	/**
	 * Find the object a record names.
	 *
	 * @param array  $json   The record.
	 * @param string $idPath Dot-path to the object's id.
	 *
	 * @return ObjectEntity The object.
	 *
	 * @throws Exception When the record names no object or the object is not there.
	 */
	private function objectOf(array $json, string $idPath): ObjectEntity {
		$raw = FlowTemplate::lookup(path: $idPath, json: $json);
		$objectId = '';
		if (is_scalar($raw) === true) {
			$objectId = trim((string)$raw);
		}

		if ($objectId === '') {
			throw new Exception($this->l10n->t('The record has no object id at "%1$s".', [$idPath]));
		}

		$object = $this->objects->find(id: $objectId);
		if ($object instanceof ObjectEntity === false) {
			throw new Exception($this->l10n->t('Object "%1$s" was not found.', [$objectId]));
		}

		return $object;
	}//end objectOf()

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
			message: $this->l10n->t('Download rule "%1$s" failed: %2$s', [$ruleRef, $exception->getMessage()]),
			details: ['kind' => 'download', 'rule' => $ruleRef],
			previous: $exception
		);

	}//end asNodeFailure()
}//end class
