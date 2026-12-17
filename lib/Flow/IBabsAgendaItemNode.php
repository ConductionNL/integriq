<?php

/**
 * Integriq IBabsAgendaItemNode.
 *
 * A flow call node that places each item's iBabs document on a meeting's
 * agenda: it calls IBabsConnectorService::createAgendaItem() with the
 * configured iBabs source, the document id rendered from the item, and an
 * optional meeting id (the next upcoming meeting when none is given). This is
 * the trigger the outbound proposal pipeline lacked (#1497, Ruben's decision
 * of 8 Dec 2026: the call becomes a flow node and decidiq drives iBabs).
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-3
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\Integriq\Service\IBabsConnectorServiceInterface;
use OCA\Integriq\Service\Security\RawSourceResolver;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\Flow\FlowItems;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\ICallFlowNode;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigForm;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigKeys;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * Places each item's iBabs document on a meeting agenda.
 *
 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-3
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
class IBabsAgendaItemNode implements ICallFlowNode, IFlowNodeConfigKeys, IFlowNodeConfigForm {
	use FlowNodePaletteDefaults;

	/**
	 * Palette icon: app id and image path.
	 *
	 * @var array{0: string, 1: string}
	 */
	private const PALETTE_ICON = ['core', 'actions/calendar.svg'];

	/**
	 * The node type id.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::IBABS_AGENDA_ITEM;

	/**
	 * Default template for the iBabs document id.
	 *
	 * @var string
	 */
	public const DEFAULT_DOCUMENT = '{{vergaderstukId}}';

	/**
	 * Default item key the result is written under.
	 *
	 * @var string
	 */
	public const DEFAULT_OUTPUT = 'ibabsAgendaItem';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container    Resolves the iBabs connector and OpenRegister lazily.
	 * @param RawSourceResolver  $rawSources   Reads the source with its credentials.
	 * @param IL10N              $l10n         Translations.
	 * @param IURLGenerator      $urlGenerator The palette icon URL.
	 * @param LoggerInterface    $logger       Logger.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly RawSourceResolver $rawSources,
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The palette name.
	 *
	 * @return string
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Add to an iBabs agenda');
	}//end getDisplayName()

	/**
	 * The palette description.
	 *
	 * @return string
	 */
	public function getDescription(): string {
		return $this->l10n->t('Place each item\'s iBabs document on a meeting agenda, the next upcoming meeting unless one is named.');
	}//end getDescription()

	/**
	 * The config keys this node reads.
	 *
	 * @return list<string>
	 */
	public function configKeys(): array {
		return ['source', 'document', 'meeting', 'output', 'onError'];
	}//end configKeys()

	/**
	 * The config form.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function configForm(): array {
		return [
			[
				'key' => 'source',
				'label' => $this->l10n->t('iBabs source'),
				'type' => 'select',
				'help' => $this->l10n->t('The iBabs source whose organisation and key are used.'),
				'required' => true,
				'optionsFrom' => '/apps/openregister/api/objects/integriq/source',
			],
			[
				'key' => 'document',
				'label' => $this->l10n->t('Document id'),
				'type' => 'text',
				'help' => $this->l10n->t('The iBabs document id per item. Supports {{dotted.path}} placeholders; defaults to {{vergaderstukId}}.'),
			],
			[
				'key' => 'meeting',
				'label' => $this->l10n->t('Meeting id'),
				'type' => 'text',
				'help' => $this->l10n->t('Optional iBabs meeting id. Empty places the item on the next upcoming meeting.'),
			],
			[
				'key' => 'output',
				'label' => $this->l10n->t('Output key'),
				'type' => 'text',
				'help' => $this->l10n->t('Item key the result is written under. Defaults to "ibabsAgendaItem".'),
			],
		];
	}//end configForm()

	/**
	 * Refuse a config the node cannot run.
	 *
	 * @param array<string, mixed> $config The node config.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the config is unusable.
	 */
	public function validateConfig(array $config): void {
		FlowConfigGuard::assertNoForbiddenFields(config: $config, l10n: $this->l10n);
		if (trim((string)($config['source'] ?? '')) === '') {
			throw new UnexpectedValueException($this->l10n->t('Choose the iBabs source the agenda item is created through.'));
		}

		if (array_key_exists('output', $config) === true) {
			FlowConfigGuard::assertOutputKeyAllowed(outputKey: (string)$config['output'], l10n: $this->l10n);
		}

		FlowNodeSupport::assertOnError(config: $config, l10n: $this->l10n);
	}//end validateConfig()

	/**
	 * Create one agenda item per item.
	 *
	 * @param FlowNodeCall $call The call.
	 *
	 * @return list<array<string, mixed>> The items, each with the result under the output key.
	 *
	 * @throws FlowNodeException When an item fails and onError is not `continue`.
	 */
	public function execute(FlowNodeCall $call): array {
		if ($call->items === []) {
			return [];
		}

		$this->validateConfig(config: $call->config);
		$stepId = FlowNodeSupport::stepId(config: $call->config, context: $call->context, nodeId: self::NODE_ID);
		$onError = FlowNodeSupport::onErrorPolicy(config: $call->config, context: $call->context);
		$output = trim((string)($call->config['output'] ?? ''));
		if ($output === '') {
			$output = self::DEFAULT_OUTPUT;
		}

		$source = $this->loadSource(sourceId: (string)$call->config['source']);
		$ibabs = $this->container->get(IBabsConnectorServiceInterface::class);

		$out = [];
		foreach ($call->items as $index => $item) {
			$item = (array)$item;
			$json = (array)($item[FlowItems::JSON] ?? []);
			try {
				$json[$output] = $this->createOne(ibabs: $ibabs, source: $source, config: $call->config, json: $json);
			} catch (Throwable $error) {
				if ($onError !== 'continue') {
					throw new FlowNodeException(
						message: $this->l10n->t('Step "%1$s" could not create the iBabs agenda item: %2$s', [$stepId, $error->getMessage()]),
						details: ['stepId' => $stepId],
						previous: $error
					);
				}

				$this->logger->warning(
					'IBabsAgendaItemNode: item failed, carried as error state (onError: continue)',
					['stepId' => $stepId, 'exception' => $error]
				);
				$json[FlowNodeSupport::ERROR_KEY] = ['failed' => true, 'stepId' => $stepId, 'message' => $error->getMessage()];
			}

			$item[FlowItems::JSON] = $json;
			if (array_key_exists(FlowItems::PAIRED_ITEM, $item) === false) {
				$item[FlowItems::PAIRED_ITEM] = ['item' => $index];
			}

			$out[] = $item;
		}//end foreach

		return $out;
	}//end execute()

	/**
	 * Create the agenda item of one item.
	 *
	 * @param IBabsConnectorServiceInterface $ibabs  The connector.
	 * @param ObjectEntity                   $source The iBabs source, raw.
	 * @param array<string, mixed>           $config The node config.
	 * @param array<string, mixed>           $json   The item's json.
	 *
	 * @return array{agendaItemId: string, message: string} The created agenda item.
	 *
	 * @throws RuntimeException When the document id is empty or iBabs refuses.
	 */
	private function createOne(IBabsConnectorServiceInterface $ibabs, ObjectEntity $source, array $config, array $json): array {
		$template = trim((string)($config['document'] ?? ''));
		if ($template === '') {
			$template = self::DEFAULT_DOCUMENT;
		}

		$documentId = trim(FlowTemplate::renderString(template: $template, json: $json));
		if ($documentId === '') {
			throw new RuntimeException($this->l10n->t('The item has no iBabs document id.'));
		}

		$meetingId = trim(FlowTemplate::renderString(template: (string)($config['meeting'] ?? ''), json: $json));
		if ($meetingId === '') {
			$meetingId = null;
		}

		$result = $ibabs->createAgendaItem(source: $source, vergaderstukId: $documentId, meetingId: $meetingId);
		if (($result['success'] ?? false) !== true) {
			throw new RuntimeException((string)($result['message'] ?? 'iBabs refused the agenda item'));
		}

		return ['agendaItemId' => (string)($result['agendapuntId'] ?? ''), 'message' => (string)($result['message'] ?? '')];
	}//end createOne()

	/**
	 * Read the configured source with its credentials.
	 *
	 * Sources are admin-only; the flow that names one is admin configuration, so
	 * the node reads it as the engine.
	 *
	 * @param string $sourceId The source uuid or slug.
	 *
	 * @return ObjectEntity The source, raw.
	 *
	 * @throws FlowNodeException When the source cannot be read.
	 */
	private function loadSource(string $sourceId): ObjectEntity {
		try {
			$found = $this->container->get(OrObjectService::class)->find(
				id: $sourceId,
				options: new ObjectFindOptions(register: RawSourceResolver::REGISTER, schema: RawSourceResolver::SCHEMA),
				_rbac: false
			);
		} catch (Throwable $error) {
			$found = null;
		}

		if ($found instanceof ObjectEntity === false) {
			throw new FlowNodeException(
				message: $this->l10n->t('The iBabs source "%s" was not found.', [$sourceId]),
				details: ['source' => $sourceId]
			);
		}

		return $this->rawSources->resolveRaw(source: $found);
	}//end loadSource()
}//end class
