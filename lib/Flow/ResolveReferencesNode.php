<?php

/**
 * Integriq Resolve References flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `openconnector.resolve-references`: rewrites the origin ids embedded in an
 * object into the target ids their synchronization contracts recorded. A
 * synchronized object often points at another one by the SOURCE's id (a
 * `parent` field, a URL ending in a uuid); written as is, the target points
 * at nothing. The legacy engine rewrites those inside its write path
 * (`originIdsToReplace`, `idsToReplaceWithTargetIdsBeforeRules`), so a
 * synchronization that used them could not become a flow (#1968).
 *
 * Why a node and not set-fields: the rewrite walks a nested structure guided
 * by a config shape that mirrors the object, replaces a uuid INSIDE a string
 * (a URL) rather than the whole field, and looks the id up in the contract
 * store, which object-read cannot reach. The walk is the legacy one,
 * {@see \OCA\Integriq\Service\SynchronizationServiceInterface::replaceRelatedOriginIds()},
 * called rather than re-implemented so the two cannot drift.
 *
 * Config:
 *  - `position`   dot-path to the object to rewrite (required);
 *  - `references` the shape: a key whose value is "true" is rewritten, an
 *                 object descends into that key (a list of objects included);
 *  - `replaceId`  also replace the object's own `id` from its `originId`
 *                 (the "before rules" variant).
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
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-embedded-origin-references-are-resolved-to-target-ids-in-a-generated-flow
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Service\SynchronizationServiceInterface;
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
 * Rewrites embedded origin ids into target ids, per item.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-embedded-origin-references-are-resolved-to-target-ids-in-a-generated-flow
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The count is the engine
 * vocabulary itself: the three node interfaces plus FlowItems and the
 * shared guards, the same fan-in every sibling node carries.
 * @SuppressWarnings(PHPMD.StaticAccess) FlowConfigGuard, FlowNodeSupport
 * and FlowTemplate are the shared static helpers every Integriq node
 * validates and templates through, and FlowItems is OpenRegister's static
 * item reader with no instance API; instantiating them would add state to
 * say the same thing.
 */
class ResolveReferencesNode implements ICallFlowNode, IFlowNodeConfigKeys, IFlowNodeConfigForm, ResolveReferencesNodeInterface {
	use FlowNodePaletteDefaults;

	/**
	 * Palette icon: app and image path.
	 */
	private const PALETTE_ICON = ['integriq', 'flow-synchronization-run.svg'];

	/**
	 * Constructor.
	 *
	 * @param SynchronizationServiceInterface $syncService The legacy rewrite, reused.
	 * @param FlowOwner $flowOwner Fail-closed run-owner resolution.
	 * @param IL10N $l10n Translations.
	 * @param IURLGenerator $urlGenerator For the palette icon.
	 * @param LoggerInterface $logger Run diagnostics.
	 */
	public function __construct(
		private readonly SynchronizationServiceInterface $syncService,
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
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-embedded-origin-references-are-resolved-to-target-ids-in-a-generated-flow
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Resolve references');
	}//end getDisplayName()

	/**
	 * Palette description.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-embedded-origin-references-are-resolved-to-target-ids-in-a-generated-flow
	 */
	public function getDescription(): string {
		return $this->l10n->t('Replace source ids inside an object with the ids their synchronized copies have here.');
	}//end getDescription()

	/**
	 * The node's whole config vocabulary.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-embedded-origin-references-are-resolved-to-target-ids-in-a-generated-flow
	 */
	public function configKeys(): array {
		return ['position', 'references', 'replaceId', 'onError'];
	}//end configKeys()

	/**
	 * The fields this node's configuration is edited through.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-embedded-origin-references-are-resolved-to-target-ids-in-a-generated-flow
	 */
	public function configForm(): array {
		return [
			[
				'key' => 'position',
				'label' => $this->l10n->t('Object path'),
				'type' => 'text',
				'help' => $this->l10n->t('Dot-path within the item to the object whose references are replaced.'),
				'required' => true,
			],
			[
				'key' => 'references',
				'label' => $this->l10n->t('Fields with references'),
				'type' => 'textarea',
				'help' => $this->l10n->t(
					'A JSON object shaped like the object: "true" on a field replaces the source id in it, an object goes one level deeper.'
				),
				'required' => true,
			],
			[
				'key' => 'replaceId',
				'label' => $this->l10n->t('Also replace the object\'s own id'),
				'type' => 'boolean',
				'help' => $this->l10n->t('Replace "id" with the target id recorded for its "originId".'),
			],
			FlowNodeSupport::onErrorField(l10n: $this->l10n),
		];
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
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-embedded-origin-references-are-resolved-to-target-ids-in-a-generated-flow
	 */
	public function validateConfig(array $config): void {
		FlowConfigGuard::assertNoForbiddenFields(config: $config, l10n: $this->l10n);

		if (is_string($config['position'] ?? null) === false || trim($config['position']) === '') {
			throw new UnexpectedValueException($this->l10n->t('Name the object to rewrite ("position").'));
		}

		$references = ($config['references'] ?? null);
		if (is_array($references) === false || $references === [] || array_is_list($references) === true) {
			throw new UnexpectedValueException(
				$this->l10n->t('Say which fields hold references ("references"): an object shaped like the item\'s object.')
			);
		}

		if (array_key_exists('replaceId', $config) === true && is_bool($config['replaceId']) === false) {
			throw new UnexpectedValueException($this->l10n->t('The "replaceId" field must be true or false.'));
		}

		FlowNodeSupport::assertOnError(config: $config, l10n: $this->l10n);
	}//end validateConfig()

	/**
	 * Rewrite every item, in the run owner's identity context.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items, one per input item, in input order.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-embedded-origin-references-are-resolved-to-target-ids-in-a-generated-flow
	 */
	public function execute(FlowNodeCall $call): array {
		if ($call->items === []) {
			return [];
		}

		$this->validateConfig(config: $call->config);

		$owner = $this->flowOwner->resolve(context: $call->context, nodeId: self::NODE_ID);

		return $this->flowOwner->runAs(user: $owner, callback: function () use ($call) { return $this->rewriteEachItem(call: $call); });
	}//end execute()

	/**
	 * Rewrite the object at `position` on each item.
	 *
	 * An item without an object there passes unchanged: there is nothing to
	 * point anywhere. A failed lookup follows the step's `onError`.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items.
	 *
	 * @throws FlowNodeException When a rewrite fails and the policy is `stop`.
	 */
	private function rewriteEachItem(FlowNodeCall $call): array {
		$config = $call->config;
		$settings = [
			'position' => trim((string)$config['position']),
			'references' => (array)$config['references'],
			'replaceId' => (($config['replaceId'] ?? false) === true),
			'onError' => FlowNodeSupport::onErrorPolicy(config: $config, context: $call->context),
			'stepId' => FlowNodeSupport::stepId(config: $config, context: $call->context, nodeId: self::NODE_ID),
		];

		$out = [];
		foreach (array_values($call->items) as $index => $item) {
			$json = $this->rewriteItem(json: (array)($item['json'] ?? []), index: $index, settings: $settings);
			$out[] = FlowItems::item(json: $json, binary: (array)($item['binary'] ?? []), fromItemIndex: $index);
		}

		return $out;
	}//end rewriteEachItem()

	/**
	 * Rewrite the references of one item's record, recording a failure on the item under `continue`.
	 *
	 * @param array $json     The item's record.
	 * @param integer $index    The item's index in the page.
	 * @param array $settings The step settings: position, references, replaceId, onError, stepId.
	 *
	 * @return array The resulting record.
	 *
	 * @throws FlowNodeException When the rewrite fails and the policy is `stop`.
	 */
	private function rewriteItem(array $json, int $index, array $settings): array {
		$object = FlowTemplate::lookup(path: $settings['position'], json: $json);
		if (is_array($object) === false) {
			return $json;
		}

		try {
			$rewritten = $this->syncService->replaceRelatedOriginIds(
				object: $object,
				config: $settings['references'],
				replaceIdWithTargetId: $settings['replaceId']
			);

			return FlowTemplate::write(json: $json, path: $settings['position'], value: $rewritten);
		} catch (Throwable $exception) {
			$message = $this->l10n->t('The references could not be resolved: %1$s', [$exception->getMessage()]);
			$this->logger->error(
				'[openconnector.resolve-references] ' . $message,
				['file' => __FILE__, 'line' => __LINE__, 'step' => $settings['stepId'], 'item' => $index]
			);

			if ($settings['onError'] === 'stop') {
				throw new FlowNodeException(message: $message, details: ['kind' => 'references'], previous: $exception);
			}

			return $this->withError(json: $json, stepId: $settings['stepId'], message: $message);
		}//end try
	}//end rewriteItem()

	/**
	 * The record with the failure recorded under the error key.
	 *
	 * @param array  $json    The item's record.
	 * @param string $stepId  The step id.
	 * @param string $message The failure message.
	 *
	 * @return array The record carrying explicit error state.
	 */
	private function withError(array $json, string $stepId, string $message): array {
		$json[FlowNodeSupport::ERROR_KEY] = [
			'step' => $stepId,
			'node' => self::NODE_ID,
			'kind' => 'references',
			'message' => $message,
		];

		return $json;
	}//end withError()
}//end class
