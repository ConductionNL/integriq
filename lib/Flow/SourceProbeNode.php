<?php

/**
 * Integriq Source Probe flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `openconnector.source-probe`: one availability check per flow item against
 * a configured source. Whether the source answered, its status, how long it
 * took and when its TLS certificate ends are written onto the item.
 *
 * The call itself is made by `openconnector.source-call`, so a probe gets the
 * same source-only targeting, endpoint containment, rate limiting, circuit
 * breaker and call log. What differs is the failure policy: a source that does
 * not answer is the probe's finding, not a failed run, so the call always runs
 * under `continue` and the failure becomes `up: false` on the item.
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
 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\Integriq\Service\PeerCertificateReader;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\ICallFlowNode;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigForm;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigKeys;
use OCA\OpenRegister\Service\Flow\IFlowReadOnly;
use OCA\OpenRegister\Service\ObjectService as OpenRegisterObjectService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IURLGenerator;
use Throwable;
use UnexpectedValueException;

/**
 * Probes a configured source once per flow item.
 *
 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
 */
class SourceProbeNode implements ICallFlowNode, IFlowNodeConfigKeys, IFlowNodeConfigForm, IFlowReadOnly {
	use FlowNodePaletteDefaults;

	/**
	 * Palette icon: app and image path.
	 */
	private const PALETTE_ICON = ['integriq', 'flow-source-probe.svg'];

	/**
	 * The step type this node answers to.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::SOURCE_PROBE;

	/**
	 * The item key an unset `output` writes the probe result under.
	 *
	 * @var string
	 */
	private const DEFAULT_OUTPUT_KEY = 'probe';

	/**
	 * The item key the delegated call writes its response under, removed again before the item leaves.
	 *
	 * @var string
	 */
	private const CALL_KEY = '__sourceProbeCall';

	/**
	 * The certificate end per source reference in the current run, filled as sources are met. Reset at the start of
	 * every run, so one node instance is not re-entrant: it must not run a second flow while a first is still running.
	 *
	 * @var array<string, string|null>
	 */
	private array $certificateEnds = [];

	/**
	 * Constructor.
	 *
	 * @param SourceCallNode            $sourceCallNode The governed call this probe delegates to.
	 * @param PeerCertificateReader     $certificates   Reads the certificate end of a source's host.
	 * @param OpenRegisterObjectService $objectService  Resolves a source's base URL.
	 * @param ITimeFactory              $timeFactory    The time a probe is stamped with.
	 * @param IL10N                     $l10n           Translations.
	 * @param IURLGenerator             $urlGenerator   For the palette icon.
	 */
	public function __construct(
		private readonly SourceCallNode $sourceCallNode,
		private readonly PeerCertificateReader $certificates,
		private readonly OpenRegisterObjectService $objectService,
		private readonly ITimeFactory $timeFactory,
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
	) {

	}//end __construct()

	/**
	 * Palette name.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Probe a source');
	}//end getDisplayName()

	/**
	 * Palette description.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
	 */
	public function getDescription(): string {
		return $this->l10n->t(
			'Check per item whether a source answers, how long it takes and when its certificate ends. '
			. 'A source that does not answer is recorded as down, and the run goes on.'
		);
	}//end getDescription()

	/**
	 * The config vocabulary of a probe.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
	 */
	public function configKeys(): array {
		return ['source', 'endpoint', 'output', 'concurrency', 'certificate'];
	}//end configKeys()

	/**
	 * The fields this node is edited through.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 *
	 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
	 */
	public function configForm(): array {
		return [
			[
				'key' => 'source',
				'label' => $this->l10n->t('Source'),
				'type' => 'select',
				'help' => $this->l10n->t('The configured source this step checks. A template such as {{ json.source }} picks the source per item.'),
				'required' => true,
				'optionsFrom' => '/apps/openregister/api/objects/integriq/source',
			],
			[
				'key' => 'endpoint',
				'label' => $this->l10n->t('Endpoint'),
				'type' => 'text',
				'help' => $this->l10n->t('Path appended to the source\'s base URL, for example /status.php.'),
			],
			[
				'key' => 'output',
				'label' => $this->l10n->t('Field to store the result in'),
				'type' => 'text',
				'help' => $this->l10n->t('The result is added to the item under this field. Probe when empty.'),
			],
			[
				'key' => 'certificate',
				'label' => $this->l10n->t('Read the certificate end date'),
				'type' => 'boolean',
				'help' => $this->l10n->t('Read when the TLS certificate of the source\'s host ends. On unless switched off.'),
			],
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
	 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
	 */
	public function validateConfig(array $config): void {
		if (array_key_exists('certificate', $config) === true && is_bool($config['certificate']) === false) {
			throw new UnexpectedValueException(
				$this->l10n->t('The "certificate" field must be true or false.')
			);
		}

		$this->sourceCallNode->validateConfig(config: $this->callConfig(config: $config));

	}//end validateConfig()

	/**
	 * Probe the source once per item and return one item per input item.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items, each carrying its probe result.
	 *
	 * @throws FlowNodeException When the step's source cannot be resolved or its endpoint escapes the source.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) FlowTemplate::write() is the shared, pure item writer every node uses.
	 *
	 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
	 */
	public function execute(FlowNodeCall $call): array {
		if ($call->items === []) {
			return [];
		}

		$this->validateConfig(config: $call->config);

		$called = $this->sourceCallNode->execute(
			new FlowNodeCall(
				items: $call->items,
				config: $this->callConfig(config: $call->config),
				context: $this->continueContext(context: $call->context)
			)
		);

		$settings = [
			'outputKey' => self::outputKey(config: $call->config),
			'checkedAt' => $this->timeFactory->getDateTime()->format(DATE_ATOM),
			'readCertificate' => (($call->config['certificate'] ?? true) !== false),
		];
		$this->certificateEnds = [];

		$output = [];
		foreach ($called as $item) {
			$output[] = $this->probedItem(item: $item, settings: $settings);
		}

		return $output;

	}//end execute()

	/**
	 * Turn one called item into its probe result item.
	 *
	 * @param array $item     The item the source call returned.
	 * @param array $settings The step settings: outputKey, checkedAt, readCertificate.
	 *
	 * @return array The item carrying its probe result.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) FlowTemplate::write() is the shared, pure item writer every node uses.
	 */
	private function probedItem(array $item, array $settings): array {
		$json = (array)($item['json'] ?? []);
		$result = $this->resultOf(json: $json);
		unset($json[self::CALL_KEY]);
		if ($result['up'] === false) {
			unset($json[FlowNodeSupport::ERROR_KEY]);
		}

		$reference = (string)$result['source'];
		unset($result['source']);
		$result['certificateValidUntil'] = $this->certificateValidUntil(reference: $reference, settings: $settings);
		$result['checkedAt'] = $settings['checkedAt'];
		$item['json'] = FlowTemplate::write(json: $json, path: $settings['outputKey'], value: $result);

		return $item;
	}//end probedItem()

	/**
	 * The end of the source's certificate, read once per source in a run, or null when it is not read.
	 *
	 * @param string $reference The source reference, or empty.
	 * @param array  $settings  The step settings: readCertificate.
	 *
	 * @return string|null The certificate end, or null.
	 */
	private function certificateValidUntil(string $reference, array $settings): ?string {
		if ($settings['readCertificate'] !== true || $reference === '') {
			return null;
		}

		if (array_key_exists($reference, $this->certificateEnds) === false) {
			$this->certificateEnds[$reference] = $this->certificateEnd(location: $this->locationOf(reference: $reference));
		}

		return $this->certificateEnds[$reference];
	}//end certificateValidUntil()

	/**
	 * The dot-path the probe result is written to: the configured `output`, else the default.
	 *
	 * @param array $config The step configuration.
	 *
	 * @return string The output path.
	 */
	private static function outputKey(array $config): string {
		$outputKey = trim((string)($config['output'] ?? ''));
		if ($outputKey === '') {
			return self::DEFAULT_OUTPUT_KEY;
		}

		return $outputKey;
	}//end outputKey()

	/**
	 * The run context with the step's error policy forced to continue.
	 *
	 * @param array $context The run context.
	 *
	 * @return array The context, so a down source is reported as data.
	 */
	private function continueContext(array $context): array {
		$context['step']['onError'] = 'continue';
		$context['stepOnError'] = 'continue';

		return $context;
	}//end continueContext()

	/**
	 * The configuration of the delegated source call.
	 *
	 * @param array $config The probe step's configuration.
	 *
	 * @return array The source-call configuration.
	 *
	 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
	 */
	private function callConfig(array $config): array {
		$callConfig = [
			'source' => ($config['source'] ?? ''),
			'endpoint' => ($config['endpoint'] ?? ''),
			'method' => 'GET',
			'output' => self::CALL_KEY,
			'onError' => 'continue',
		];
		if (array_key_exists('concurrency', $config) === true) {
			$callConfig['concurrency'] = $config['concurrency'];
		}

		return $callConfig;

	}//end callConfig()

	/**
	 * The probe result of one called item, from its response or its error state.
	 *
	 * @param array $json The item's record after the delegated call.
	 *
	 * @return array{up: bool, status: int|null, latencyMs: int|null, body: mixed, error: string|null, source: string} The result.
	 *
	 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
	 */
	private function resultOf(array $json): array {
		$response = ($json[self::CALL_KEY] ?? null);
		if (is_array($response) === true) {
			return [
				'up' => true,
				'status' => ($response['status'] ?? null),
				'latencyMs' => ($response['latencyMs'] ?? null),
				'body' => ($response['body'] ?? null),
				'error' => null,
				'source' => (string)($response['sourceId'] ?? ''),
			];
		}

		$error = (array)($json[FlowNodeSupport::ERROR_KEY] ?? []);

		return [
			'up' => false,
			'status' => ($error['status'] ?? null),
			'latencyMs' => null,
			'body' => null,
			'error' => (string)($error['message'] ?? $this->l10n->t('The source did not answer.')),
			'source' => (string)($error['source'] ?? ''),
		];

	}//end resultOf()

	/**
	 * The base URL of a source, or an empty string when it cannot be resolved.
	 *
	 * @param string $reference The source's uuid, slug or reference.
	 *
	 * @return string The base URL.
	 *
	 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
	 */
	private function locationOf(string $reference): string {
		try {
			// Unscoped, as the delegated call resolved it: a flow run may have no user.
			$source = $this->objectService->find(
				id: $reference,
				options: new ObjectFindOptions(register: 'integriq', schema: 'source'),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable) {
			return '';
		}

		if ($source === null) {
			return '';
		}

		return (string)(((array)$source->getObject())['location'] ?? '');

	}//end locationOf()

	/**
	 * The certificate end date of a base URL's host, as an ISO 8601 string.
	 *
	 * @param string $location The source's base URL.
	 *
	 * @return string|null The end date, or null when none could be read.
	 *
	 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
	 */
	private function certificateEnd(string $location): ?string {
		if ($location === '') {
			return null;
		}

		return $this->certificates->notAfter(location: $location)?->format(DATE_ATOM);

	}//end certificateEnd()
}//end class
