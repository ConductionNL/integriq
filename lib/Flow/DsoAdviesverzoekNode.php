<?php

/**
 * Integriq DsoAdviesverzoekNode.
 *
 * A flow call node that sends a DSO-SWF adviesverzoek per item: it calls
 * DSOSamenwerkingService::sendAdviesverzoekWithCertificate() with the case
 * taken from the item, a partner OIN and a term rendered from the item, the
 * endpoint taken from the configured DSO-SWF source's location and the client
 * certificate from that source's configuration. This is the caller the
 * outbound adviesverzoek lacked (#1536, Ruben's decision of 8 Dec 2026: the
 * call becomes a flow node).
 *
 * The URL and the certificate are never node config: a flow author can only
 * name a source, which an admin configured (no SSRF, no file path to a key).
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
 * @spec openspec/changes/archive/2026-06-14-dso-omgevingsloket/tasks.md#task-10
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\Integriq\Service\DSOSamenwerkingService;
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
 * Sends a DSO-SWF adviesverzoek per item.
 *
 * @spec openspec/changes/archive/2026-06-14-dso-omgevingsloket/tasks.md#task-10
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
class DsoAdviesverzoekNode implements ICallFlowNode, IFlowNodeConfigKeys, IFlowNodeConfigForm {
	use FlowNodePaletteDefaults;

	/**
	 * Palette icon: app id and image path.
	 *
	 * @var array{0: string, 1: string}
	 */
	private const PALETTE_ICON = ['core', 'actions/share.svg'];

	/**
	 * The node type id.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::DSO_ADVIESVERZOEK;

	/**
	 * Default item key the result is written under.
	 *
	 * @var string
	 */
	public const DEFAULT_OUTPUT = 'adviesverzoek';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container    Resolves the DSO-SWF service and OpenRegister lazily.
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
		return $this->l10n->t('Request advice over DSO-SWF');
	}//end getDisplayName()

	/**
	 * The palette description.
	 *
	 * @return string
	 */
	public function getDescription(): string {
		return $this->l10n->t('Send an advice request for each case to a partner organisation, through the DSO-SWF source.');
	}//end getDescription()

	/**
	 * The config keys this node reads.
	 *
	 * @return list<string>
	 */
	public function configKeys(): array {
		return ['source', 'case', 'partnerOin', 'term', 'output', 'onError'];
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
				'label' => $this->l10n->t('DSO-SWF source'),
				'type' => 'select',
				'help' => $this->l10n->t('The source whose address and client certificate are used.'),
				'required' => true,
				'optionsFrom' => '/apps/openregister/api/objects/integriq/source',
			],
			[
				'key' => 'case',
				'label' => $this->l10n->t('Case path'),
				'type' => 'text',
				'help' => $this->l10n->t('Dotted path to the case in the item. Empty uses the whole item.'),
			],
			[
				'key' => 'partnerOin',
				'label' => $this->l10n->t('Partner OIN'),
				'type' => 'text',
				'help' => $this->l10n->t('The OIN of the organisation asked for advice. Supports {{dotted.path}} placeholders.'),
				'required' => true,
			],
			[
				'key' => 'term',
				'label' => $this->l10n->t('Deadline'),
				'type' => 'text',
				'help' => $this->l10n->t('The date the advice is due, as an ISO 8601 date. Supports {{dotted.path}} placeholders.'),
				'required' => true,
			],
			[
				'key' => 'output',
				'label' => $this->l10n->t('Output key'),
				'type' => 'text',
				'help' => $this->l10n->t('Item key the result is written under. Defaults to "adviesverzoek".'),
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
			throw new UnexpectedValueException($this->l10n->t('Choose the DSO-SWF source the advice request is sent through.'));
		}

		if (trim((string)($config['partnerOin'] ?? '')) === '') {
			throw new UnexpectedValueException($this->l10n->t('Fill in the partner OIN.'));
		}

		if (trim((string)($config['term'] ?? '')) === '') {
			throw new UnexpectedValueException($this->l10n->t('Fill in the deadline.'));
		}

		if (array_key_exists('output', $config) === true) {
			FlowConfigGuard::assertOutputKeyAllowed(outputKey: (string)$config['output'], l10n: $this->l10n);
		}

		FlowNodeSupport::assertOnError(config: $config, l10n: $this->l10n);
	}//end validateConfig()

	/**
	 * Send one adviesverzoek per item.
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

		[$location, $certificate] = $this->endpoint(source: $this->loadSource(sourceId: (string)$call->config['source']));
		$dso = $this->container->get(DSOSamenwerkingService::class);

		$out = [];
		foreach ($call->items as $index => $item) {
			$item = (array)$item;
			$json = (array)($item[FlowItems::JSON] ?? []);
			try {
				$json[$output] = $this->sendOne(dso: $dso, location: $location, certificate: $certificate, config: $call->config, json: $json);
			} catch (Throwable $error) {
				if ($onError !== 'continue') {
					throw new FlowNodeException(
						message: $this->l10n->t('Step "%1$s" could not send the advice request: %2$s', [$stepId, $error->getMessage()]),
						details: ['stepId' => $stepId],
						previous: $error
					);
				}

				$this->logger->warning(
					'DsoAdviesverzoekNode: item failed, carried as error state (onError: continue)',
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
	 * Send the adviesverzoek of one item.
	 *
	 * @param DSOSamenwerkingService $dso         The DSO-SWF service.
	 * @param string                 $location    The source's base URL.
	 * @param string|null            $certificate The source's PEM client certificate.
	 * @param array<string, mixed>   $config      The node config.
	 * @param array<string, mixed>   $json        The item's json.
	 *
	 * @return array{adviesverzoekId: string, message: string} The sent request.
	 *
	 * @throws RuntimeException When the item lacks a case, OIN or term, or DSO-SWF refuses.
	 */
	private function sendOne(DSOSamenwerkingService $dso, string $location, ?string $certificate, array $config, array $json): array {
		$casePath = trim((string)($config['case'] ?? ''));
		$case = $json;
		if ($casePath !== '') {
			$case = FlowTemplate::lookup(path: $casePath, json: $json);
		}

		if (is_array($case) === false || $case === []) {
			throw new RuntimeException($this->l10n->t('The item has no case at "%s".', [$casePath]));
		}

		$partnerOin = trim(FlowTemplate::renderString(template: (string)$config['partnerOin'], json: $json));
		if (preg_match('/^\d{20}$/', $partnerOin) !== 1) {
			throw new RuntimeException($this->l10n->t('"%s" is not an OIN of 20 digits.', [$partnerOin]));
		}

		$term = trim(FlowTemplate::renderString(template: (string)$config['term'], json: $json));
		if ($term === '' || strtotime($term) === false) {
			throw new RuntimeException($this->l10n->t('"%s" is not a date.', [$term]));
		}

		$result = $dso->sendAdviesverzoekWithCertificate(
			case: $case,
			partnerOin: $partnerOin,
			term: $term,
			dsoSwfUrl: $location,
			certificate: $certificate
		);
		if (($result['success'] ?? false) !== true) {
			throw new RuntimeException((string)($result['message'] ?? 'DSO-SWF refused the advice request'));
		}

		return ['adviesverzoekId' => (string)($result['adviesverzoekId'] ?? ''), 'message' => (string)($result['message'] ?? '')];
	}//end sendOne()

	/**
	 * The endpoint and client certificate of the source.
	 *
	 * @param ObjectEntity $source The source, raw.
	 *
	 * @return array{0: string, 1: string|null} The https base URL and the PEM certificate.
	 *
	 * @throws FlowNodeException When the source has no https location.
	 */
	private function endpoint(ObjectEntity $source): array {
		$data = (array)$source->getObject();
		$location = rtrim(trim((string)($data['location'] ?? '')), '/');
		if (str_starts_with(strtolower($location), 'https://') === false) {
			throw new FlowNodeException(
				message: $this->l10n->t('The DSO-SWF source needs an https address.'),
				details: ['source' => (string)($data['id'] ?? '')]
			);
		}

		$cert = ((array)($data['configuration'] ?? []))['cert'] ?? null;
		if (is_array($cert) === true) {
			$cert = ($cert[0] ?? null);
		}

		if (is_string($cert) === false || trim($cert) === '') {
			$cert = null;
		}

		return [$location, $cert];
	}//end endpoint()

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
				message: $this->l10n->t('The DSO-SWF source "%s" was not found.', [$sourceId]),
				details: ['source' => $sourceId]
			);
		}

		return $this->rawSources->resolveRaw(source: $found);
	}//end loadSource()
}//end class
