<?php

/**
 * Integriq Self URL / HAL flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `openconnector.selfurl-hal`: the flow form of the `selfurl_hal` endpoint rule.
 * Each record gets an absolute `url` and HAL `_links` (self, plus one per
 * embedded relation carrying an id). The endpoint rule takes the path from the
 * endpoint it runs on; a flow has none, so the step names the Integriq endpoint
 * that serves these records, and the links point at it. The rendering is
 * {@see \OCA\Integriq\Service\EndpointServiceInterface::renderSelfUrlAndHal()},
 * the same method the rule uses.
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
 * @spec openspec/specs/endpoint-runtime/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\Integriq\Service\EndpointServiceInterface;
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
use Throwable;
use UnexpectedValueException;

/**
 * Stamps self URLs and HAL links on a page of items.
 *
 * @spec openspec/specs/endpoint-runtime/spec.md
 *
 * @SuppressWarnings(PHPMD.StaticAccess) FlowConfigGuard, FlowNodeSupport
 * and FlowTemplate are the shared static helpers every Integriq node
 * validates and templates through, and FlowItems is OpenRegister's static
 * item reader with no instance API; instantiating them would add state to
 * say the same thing.
 */
class SelfUrlHalNode implements ICallFlowNode, IFlowNodeConfigKeys, IFlowNodeConfigForm {
	use FlowNodePaletteDefaults;

	/**
	 * The step type. Frozen on `openconnector.*`, like every Integriq node id.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::SELFURL_HAL;

	/**
	 * Constructor.
	 *
	 * @param EndpointServiceInterface $endpoints Renders the links, as the endpoint rule does.
	 * @param ORObjectService $objects Loads the named endpoint.
	 * @param IL10N $l10n Translations.
	 * @param IURLGenerator $urlGenerator For the palette icon.
	 */
	public function __construct(
		private readonly EndpointServiceInterface $endpoints,
		private readonly ORObjectService $objects,
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
	) {

	}//end __construct()

	/**
	 * The palette name.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Add links');
	}//end getDisplayName()

	/**
	 * What the step does, in the palette.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function getDescription(): string {
		return $this->l10n->t('Gives every record its own address and links to its related records, on the endpoint you choose.');
	}//end getDescription()

	/**
	 * The palette icon.
	 *
	 * @return string The icon.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function getIcon(): string {
		return 'link';
	}//end getIcon()

	/**
	 * The config vocabulary of the step.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function configKeys(): array {
		return ['endpoint'];
	}//end configKeys()

	/**
	 * The fields this node is edited through.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function configForm(): array {
		return [
			[
				'key' => 'endpoint',
				'label' => $this->l10n->t('Endpoint'),
				'type' => 'select',
				'help' => $this->l10n->t('The endpoint that serves these records; the links point at it.'),
				'required' => true,
				'optionsFrom' => '/apps/openregister/api/objects/integriq/endpoint',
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
	 * @throws UnexpectedValueException When the endpoint is missing.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function validateConfig(array $config): void {
		if (trim((string)($config['endpoint'] ?? '')) === '') {
			throw new UnexpectedValueException(
				$this->l10n->t('A links step needs the endpoint that serves the records: set "endpoint".')
			);
		}

	}//end validateConfig()

	/**
	 * Stamp the links on every item.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items.
	 *
	 * @throws FlowNodeException When the endpoint cannot be found.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function execute(FlowNodeCall $call): array {
		if ($call->items === []) {
			return [];
		}

		$this->validateConfig(config: $call->config);
		$endpoint = $this->resolveEndpoint(endpointRef: trim((string)$call->config['endpoint']));

		return $this->render(items: $call->items, endpoint: $endpoint);

	}//end execute()

	/**
	 * Render every item with its self URL and HAL links.
	 *
	 * @param array<int,array<string,mixed>> $items    The input items
	 * @param ObjectEntity                   $endpoint The resolved endpoint
	 *
	 * @return array<int,array<string,mixed>> The output items
	 */
	private function render(array $items, ObjectEntity $endpoint): array {
		$outputList = [];
		foreach (array_values($items) as $index => $item) {
			$outputList[] = FlowItems::item(
				json: $this->endpoints->renderSelfUrlAndHal(resource: (array)($item['json'] ?? []), endpoint: $endpoint),
				binary: (array)($item['binary'] ?? []),
				fromItemIndex: $index
			);
		}

		return $outputList;
	}//end render()

	/**
	 * Load the endpoint the step names.
	 *
	 * @param string $endpointRef The endpoint's uuid or slug.
	 *
	 * @return ObjectEntity The endpoint.
	 *
	 * @throws FlowNodeException When it is not there.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function resolveEndpoint(string $endpointRef): ObjectEntity {
		try {
			$endpoint = $this->objects->find(
				id: $endpointRef,
				options: new ObjectFindOptions(register: 'integriq', schema: 'endpoint'),
				// Engine read: a cron run or an anonymous caller has no user (99-engine-config-lockdown).
				_rbac: false
			);
		} catch (Throwable $exception) {
			$endpoint = null;
		}

		if ($endpoint === null) {
			throw new FlowNodeException(
				message: $this->l10n->t('Endpoint "%1$s" was not found.', [$endpointRef]),
				details: ['kind' => 'selfurl-hal', 'endpoint' => $endpointRef]
			);
		}

		return $endpoint;

	}//end resolveEndpoint()
}//end class
