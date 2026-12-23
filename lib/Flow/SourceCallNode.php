<?php

/**
 * Integriq Source Call flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `openconnector.source-call` — one governed outbound HTTP request per flow
 * item, made through a CONFIGURED SOURCE and the existing `CallService`.
 *
 * WHY A SOURCE AND NOT A URL
 * --------------------------
 * A node that took a URL would be trivially more convenient and would destroy
 * every property that makes this worth building: no administrator-controlled
 * host list, no rate limiting, no circuit breaker, no credential broker, no
 * CallLog — and a flow document, editable by every flow author, that can be
 * edited into an SSRF primitive. So the node names a Source and a path
 * relative to it, and both the literal and the RENDERED endpoint are checked
 * for containment ({@see FlowConfigGuard::assertEndpointContained()}).
 *
 * WHY NOTHING IS RE-IMPLEMENTED
 * -----------------------------
 * Governance is inherited by DELEGATION, per ADR-011. `CallService::call()`
 * already enforces `isEnabled`, the location guard, rate limiting and the
 * circuit breaker; it already resolves brokered credentials and already writes
 * the CallLog. This node resolves a Source, renders the request from the item,
 * calls, and maps the response. It owns no HTTP client, no retry loop and no
 * authentication path.
 *
 * WHY A FAILURE IS NEVER AN EMPTY SUCCESS
 * ---------------------------------------
 * A non-2xx status, a refused precondition and a transport failure are all
 * failures, and by default they RAISE, so `FlowEngine` applies the step's
 * `onError` policy. The fleet's other contributed node, `HermiqAgentNode`,
 * catches `Throwable` and substitutes an empty string — making a failed turn
 * indistinguishable from an empty answer while the run reports success.
 * OpenRegister's own `IFlowNode` docblock warns against exactly that. It is not
 * reproduced here, and `SourceCallNodeTest` asserts it is not.
 *
 * An author who genuinely wants to branch on a status opts it in through
 * `acceptStatuses`, which puts the intent in the flow document instead of
 * burying it in a downstream conditional.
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
 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Service\Call\SessionLoginSourceCall;
use OCA\Integriq\Service\Call\SessionLoginSettings;
use OCA\Integriq\Service\Call\CallRequestLine;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use OCA\Integriq\Exception\ResponseDecodeException;
use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\ResponseDecoderInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\Flow\FlowConcurrency;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\ICallFlowNode;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigForm;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigKeys;
use OCA\OpenRegister\Service\Flow\IFlowWriteSimulation;
use OCA\OpenRegister\Service\Flow\IFlowNodeLogActions;
use OCA\OpenRegister\Service\ObjectService as OpenRegisterObjectService;
use OCP\IL10N;
use OCP\IURLGenerator;
use Override;
use Psr\Log\LoggerInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Calls a configured Source once per flow item.
 *
 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/tasks.md#task-2-sourcecallnode-source-targeting-per-item-execution-response-mapping
 */
class SourceCallNode implements ICallFlowNode, IFlowNodeConfigKeys, IFlowNodeConfigForm, IFlowNodeLogActions, IFlowWriteSimulation {
	use FlowNodePaletteDefaults;

	/**
	 * Palette icon: app and image path.
	 */
	private const PALETTE_ICON = ['integriq', 'flow-source-call.svg'];

	/**
	 * The step type this node answers to.
	 *
	 * FROZEN on `openconnector.*` across the openconnector -> integriq app-id
	 * rename: this value is written into stored flow documents (OpenRegister
	 * objects). Renaming it makes every existing flow reference a node type
	 * nothing answers to.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::SOURCE_CALL;

	/**
	 * The OpenRegister register Sources live in.
	 *
	 * FROZEN: this is the OpenRegister register SLUG, not this app's id. It
	 * stays `openconnector` across the app-id rename — OpenRegister matches
	 * registers by slug, so renaming it would resolve to a fresh, empty
	 * register and orphan every stored Source.
	 *
	 * @var string
	 */
	private const SOURCE_REGISTER = 'integriq';

	/**
	 * The OpenRegister schema Sources live in.
	 *
	 * @var string
	 */
	private const SOURCE_SCHEMA = 'source';

	/**
	 * The item key an unset `output` writes the response under.
	 *
	 * @var string
	 */
	private const DEFAULT_OUTPUT_KEY = 'response';

	/**
	 * The write record a dry run puts on an item whose call it does not send.
	 *
	 * @var array{outcome: string, uuid: null, error: null}
	 */
	private const SKIPPED_WRITE = ['outcome' => 'skipped', 'uuid' => null, 'error' => null];

	/**
	 * Constructor.
	 *
	 * @param CallServiceInterface $callService The governed outbound call engine.
	 * @param FlowConcurrency $concurrency Bounded, ordered per-item dispatch.
	 * @param OpenRegisterObjectService $objectService Resolves the Source object.
	 * @param FlowOwner $flowOwner Fail-closed run-owner resolution.
	 * @param IL10N $l10n Translations.
	 * @param IURLGenerator $urlGenerator For the palette icon.
	 * @param LoggerInterface $logger Run diagnostics.
	 * @param ResponseDecoderInterface $decoder Reads the response body in the step's `decode` mode.
	 */
	public function __construct(
		private readonly CallServiceInterface $callService,
		private readonly FlowConcurrency $concurrency,
		private readonly OpenRegisterObjectService $objectService,
		private readonly FlowOwner $flowOwner,
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
		private readonly LoggerInterface $logger,
		private readonly ResponseDecoderInterface $decoder,
	) {

	}//end __construct()

	/**
	 * Palette name.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Call a source');
	}//end getDisplayName()

	/**
	 * Palette description.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function getDescription(): string {
		return $this->l10n->t(
			'Make one governed API call per item through a configured source, and put the response on the item.'
		);

	}//end getDescription()

	/**
	 * The links a call this node made earns in the run log.
	 *
	 * An operator reading a failed call wants the Source it went to and the
	 * call log it wrote — both of which Integriq owns and OpenRegister
	 * could not know about.
	 *
	 * Read from the step's recorded OUTPUT, which is where `outcomeOf()` puts
	 * `sourceId` and `callLog`, and resolved to a URL NOW rather than stored.
	 * An href written into a log months ago points wherever this app's routes
	 * used to be.
	 *
	 * Only the FIRST item is inspected. A step that called a source per item
	 * wrote one entry per call into its own item, and a log row is one step:
	 * offering fifty links on one row would bury the two that matter, and the
	 * per-item detail is in the payload right beside it.
	 *
	 * An entry with neither id yields NO links, deliberately — not a link to
	 * the Sources list. A link that goes somewhere unrelated is followed once,
	 * and after that none of them are trusted.
	 *
	 * @param array<string, mixed> $entry One entry from a run's log.
	 *
	 * @return array<int, array{label: string, href: string}> The links.
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#requirement-a-node-contributes-its-own-run-log-links-req-016
	 */
	public function logActions(array $entry): array {
		$items = (array)($entry['output']['items'] ?? []);
		$json = (array)(($items[0] ?? [])['json'] ?? []);

		// The SPA is a HASH router (`createWebHashHistory`), so a deep link is
		// a fragment on the app root — not a server route. `/sources/{id}` has
		// no route entry at all, and `linkToRoute()` on a name that does not
		// exist throws, which would take out the whole log rather than one
		// link.
		$root = $this->urlGenerator->linkToRoute('integriq.ui.dashboard', ['path' => '']);

		$root = rtrim($root, '/');

		return array_values(array_filter([
			$this->sourceAction(root: $root, sourceId: trim((string)($json['sourceId'] ?? ''))),
			$this->callLogAction(root: $root, callLog: trim((string)($json['callLog'] ?? ''))),
		]));
	}//end logActions()

	/**
	 * The log action opening the source, or null when the entry names none.
	 *
	 * @param string $root     The app root URL, without a trailing slash.
	 * @param string $sourceId The source id.
	 *
	 * @return array{label: string, href: string}|null The action.
	 */
	private function sourceAction(string $root, string $sourceId): ?array {
		if ($sourceId === '') {
			return null;
		}

		return [
			'label' => $this->l10n->t('Open the source'),
			'href' => $root . '#/sources/' . rawurlencode($sourceId),
		];
	}//end sourceAction()

	/**
	 * The log action opening the call log, or null when the entry names none.
	 *
	 * @param string $root    The app root URL, without a trailing slash.
	 * @param string $callLog The call log uuid.
	 *
	 * @return array{label: string, href: string}|null The action.
	 */
	private function callLogAction(string $root, string $callLog): ?array {
		if ($callLog === '') {
			return null;
		}

		return [
			'label' => $this->l10n->t('Open the call log'),
			'href' => $root . '#/sources/logs?call=' . rawurlencode($callLog),
		];
	}//end callLogAction()

	/**
	 * The config keys this node reads.
	 *
	 * @var array
	 */
	private const CONFIG_KEYS = [
		'source',
		'endpoint',
		'method',
		'query',
		'headers',
		'body',
		'bodyFrom',
		'output',
		'concurrency',
		'decode',
		'onError',
		'acceptStatuses',
		'responseMapping',
		'paginate',
		'retryPolicy',
	];

	/**
	 * The config vocabulary of a source call.
	 *
	 * Only `source` is required (validateConfig below enforces that); the rest
	 * shape the request. Naming the vocabulary is what lets the preflight
	 * refuse a key this node would silently ignore — and what lets the flow
	 * editor's step dialog render one field per option instead of a JSON box.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function configKeys(): array {
		return self::CONFIG_KEYS;
	}//end configKeys()

	/**
	 * The fields this node is edited through.
	 *
	 * `source` is the field that matters most: it is a picker fed by the
	 * app's OWN sources listing, so an author chooses "CKAN production" by
	 * name instead of pasting a uuid into a JSON pane. `query`, `headers`
	 * and `body` are structured values whose shape depends on the source
	 * being called, and the editor's JSON pane represents them honestly
	 * where a flat text field would not — so they are deliberately absent.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function configForm(): array {
		return array_merge([$this->sourceField()], $this->requestFields(), $this->responseFields());
	}//end configForm()

	/**
	 * The endpoint and method fields of the configuration form.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 */
	private function requestFields(): array {
		return [
			$this->formField(spec: [
				'key' => 'endpoint',
				'label' => $this->l10n->t('Endpoint'),
				'help' => $this->l10n->t('Path appended to the source\'s base URL. It must stay within the source — a path that escapes it is refused.')
			]),
			$this->formField(spec: [
				'key' => 'method',
				'label' => $this->l10n->t('Method'),
				'help' => $this->l10n->t('The HTTP verb: GET, POST, PUT, PATCH or DELETE. GET when empty.')
			]),
		];
	}//end requestFields()

	/**
	 * One field of the configuration form; a text field unless the spec names a type.
	 *
	 * @param array<string, string> $spec The key, label, help and optional type of the field.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function formField(array $spec): array {
		return [
			'key' => $spec['key'],
			'label' => $spec['label'],
			'type' => ($spec['type'] ?? 'text'),
			'help' => $spec['help'],
		];
	}//end formField()

	/**
	 * The output, decode, error and concurrency fields of the configuration form.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 */
	private function responseFields(): array {
		return [
			$this->outputField(),
			$this->decodeField(),
			$this->onErrorField(),
			$this->concurrencyField(),
		];
	}//end responseFields()

	/**
	 * The field naming where the response is stored.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function outputField(): array {
		return $this->formField(spec: [
			'key' => 'output',
			'label' => $this->l10n->t('Field to store the response in'),
			'help' => $this->l10n->t(
				'With a field name, the incoming item is preserved and the response is '
				. 'added under it. Empty means the response replaces the item.'
			)
		]);
	}//end outputField()

	/**
	 * The field choosing how the response body is read.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function decodeField(): array {
		return $this->formField(spec: [
			'key' => 'decode',
			'label' => $this->l10n->t('Read the response as'),
			'help' => $this->l10n->t(
				'How the response body is read: auto, json, yaml, base64+yaml, base64+json or text. '
				. 'Auto reads JSON, and YAML when the server says it is YAML. Use yaml for a raw YAML file, '
				. 'and base64+yaml for a file API that returns the file base64-encoded in "content".'
			)
		]);
	}//end decodeField()

	/**
	 * The field choosing what a failed call does to the run.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function onErrorField(): array {
		return $this->formField(spec: [
			'key' => 'onError',
			'label' => $this->l10n->t('On error'),
			'help' => $this->l10n->t(
				'What a failed call does to the run: stop, continue or dead_letter. With continue, '
				. 'the failed item carries the error and the other items go on.'
			)
		]);
	}//end onErrorField()

	/**
	 * The field setting how many items are called at once.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function concurrencyField(): array {
		return $this->formField(spec: [
			'key' => 'concurrency',
			'label' => $this->l10n->t('Concurrent calls'),
			'help' => $this->l10n->t(
				'How many items are called at once, between 1 and 20. The default of 5 '
				. 'suits most sources; raising it multiplies load on the other side.'
			),
			'type' => 'number',
		]);
	}//end concurrencyField()

	/**
	 * The `source` field: a picker fed by the app's own sources listing, or a
	 * template that picks the source per item.
	 *
	 * @return array<string, mixed> The field description.
	 *
	 * @spec openspec/specs/job-board-connectors/spec.md#requirement-a-flow-step-can-pick-its-source-and-mapping-per-item-req-jbc-001
	 */
	private function sourceField(): array {
		return [
			'key' => 'source',
			'label' => $this->l10n->t('Source'),
			'type' => 'select',
			'help' => $this->l10n->t(
				'The configured source this step calls. The call inherits its base URL, authentication and rate limits. '
				. 'A template such as jobboard-{{ json.channel }} picks the source per item.'
			),
			'required' => true,
			'optionsFrom' => '/apps/openregister/api/objects/integriq/source',
		];
	}//end sourceField()

	/**
	 * Reject a configuration the author cannot have meant, at flow-save time.
	 *
	 * @param array $config The step's authored configuration.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the configuration is unusable.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function validateConfig(array $config): void {
		FlowConfigGuard::assertNoForbiddenFields(config: $config, l10n: $this->l10n);

		if (trim((string)($config['source'] ?? '')) === '') {
			throw new UnexpectedValueException(
				$this->l10n->t('The "source" field must name a configured source (its uuid, slug or reference).')
			);
		}

		FlowConfigGuard::assertEndpointContained(endpoint: $this->requiredEndpoint(config: $config), l10n: $this->l10n);

		$this->assertCallParts(config: $config);

		// Output keys stay here rather than moving to SourceCallConfigGuard
		// with their four siblings: this one is not the node's own vocabulary
		// but a delegation to the SHARED FlowConfigGuard, so it belongs beside
		// the two FlowConfigGuard calls above rather than in the class that
		// holds what only a source-call step may say.
		$this->assertOutput(config: $config);
	}//end validateConfig()

	/**
	 * The step's endpoint, refused when it is empty.
	 *
	 * @param array $config The step configuration.
	 *
	 * @return string The endpoint.
	 *
	 * @throws UnexpectedValueException When the endpoint is empty.
	 */
	private function requiredEndpoint(array $config): string {
		$endpoint = (string)($config['endpoint'] ?? '');
		if (trim($endpoint) === '') {
			throw new UnexpectedValueException(
				$this->l10n->t('The "endpoint" field must name a path relative to the source.')
			);
		}

		return $endpoint;
	}//end requiredEndpoint()

	/**
	 * Check the step's method, statuses, request parts, body, error, decode and paging.
	 *
	 * @param array $config The step configuration.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When a part is invalid.
	 */
	private function assertCallParts(array $config): void {
		SourceCallConfigGuard::assertMethod(config: $config, l10n: $this->l10n);
		SourceCallConfigGuard::assertAcceptStatuses(config: $config, l10n: $this->l10n);
		SourceCallConfigGuard::assertRequestParts(config: $config, l10n: $this->l10n);
		SourceCallConfigGuard::assertBodyFrom(config: $config, l10n: $this->l10n);
		SourceCallConfigGuard::assertOnError(config: $config, l10n: $this->l10n);
		SourceCallConfigGuard::assertDecode(config: $config, l10n: $this->l10n);
		if (array_key_exists('paginate', $config) === true) {
			SourceCallPager::assertConfig(paginate: $config['paginate'], l10n: $this->l10n);
		}
	}//end assertCallParts()

	/**
	 * In a dry run a read (GET or HEAD) is performed; any other method is reported as skipped and not sent.
	 *
	 * @param FlowNodeCall $call The step's items, configuration and run context.
	 *
	 * @return array The output items of the read, or the input items marked skipped.
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-dry-run-performs-the-reading-steps-and-simulates-the-writing-steps-req-fng-003
	 */
	#[Override]
	public function simulate(FlowNodeCall $call): array {
		$method = strtoupper(trim((string)($call->config['method'] ?? 'GET')));
		if (in_array($method, ['GET', 'HEAD'], true) === true || $this->isDeclaredLogout(config: $call->config) === true) {
			return $this->execute(call: $call);
		}

		return array_map(
			static fn (array $item): array => array_replace_recursive($item, ['json' => ['_write' => self::SKIPPED_WRITE]]),
			array_values($call->items)
		);
	}//end simulate()

	/**
	 * Whether the step is its session-login source's declared logout, which a dry run
	 * still sends: it ends the session the dry run's own login opened.
	 *
	 * @param array<string, mixed> $config The step's configuration.
	 *
	 * @return bool False for a templated source or endpoint, and for any other source.
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#scenario-a-dry-run-ends-the-session-it-opened
	 */
	private function isDeclaredLogout(array $config): bool {
		$reference = trim((string)($config['source'] ?? ''));
		$line      = new CallRequestLine(method: (string)($config['method'] ?? ''), endpoint: (string)($config['endpoint'] ?? ''));
		if ($reference === '' || FlowTemplate::hasPlaceholder(value: $reference.$line->path) === true) {
			return false;
		}

		try {
			$sourceData = (array)$this->resolvePreferred(reference: $reference)->getObject();
		} catch (FlowNodeException) {
			return false;
		}

		return SessionLoginSourceCall::applies(sourceData: $sourceData) === true
			&& (new SessionLoginSettings(sourceData: $sourceData))->declaresLogout(line: $line) === true;
	}//end isDeclaredLogout()

	/**
	 * Call the source once per item and return one item per input item.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items.
	 *
	 * @throws FlowNodeException On any failure the author has not opted into.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function execute(FlowNodeCall $call): array {
		// An empty branch makes no call and produces no items. That is the
		// filter contract, not a failure, so it short-circuits before the
		// owner is even resolved — there is nothing to attribute.
		if ($call->items === []) {
			return [];
		}

		$this->validateConfig(config: $call->config);

		$owner = $this->flowOwner->resolve(context: $call->context, nodeId: self::NODE_ID);

		// A plain reference resolves once, before any call, exactly as it
		// always did. A templated one names a source per item and resolves in
		// the call pass, one lookup per distinct name.
		$source = $this->plainSource(config: $call->config);

		return $this->flowOwner->runAs(
			user: $owner,
			callback: function () use ($call, $source) {
				return $this->callForEachItem(run: $this->startRun(call: $call, source: $source));
			}
		);

	}//end execute()

	/**
	 * The step's source when its reference is plain, null when it is templated per item.
	 *
	 * @param array $config The step configuration.
	 *
	 * @return ObjectEntity|null The resolved source, or null for a templated reference.
	 */
	private function plainSource(array $config): ?ObjectEntity {
		$reference = trim((string)$config['source']);
		if (FlowTemplate::hasPlaceholder(value: $reference) === true) {
			return null;
		}

		return $this->resolvePreferred(reference: $reference);
	}//end plainSource()

	/**
	 * Resolve, once per step and in the owner context, what every item's call needs.
	 *
	 * @param FlowNodeCall      $call   The input items, the step's configuration and the run context.
	 * @param ObjectEntity|null $source The resolved Source object, or null for a templated reference.
	 *
	 * @return SourceCallRun The step run.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function startRun(FlowNodeCall $call, ?ObjectEntity $source): SourceCallRun {
		$config = $call->config;
		$run = new SourceCallRun(config: $config, source: $source);
		$run->reference = trim((string)$config['source']);
		$run->method = strtoupper(trim((string)($config['method'] ?? 'GET')));
		$run->outputKey = (string)($config['output'] ?? self::DEFAULT_OUTPUT_KEY);
		$run->onError = FlowNodeSupport::onErrorPolicy(config: $config, context: $call->context);
		$run->stepId = FlowNodeSupport::stepId(config: $config, context: $call->context, nodeId: self::NODE_ID);
		$run->accepted = $this->acceptedStatuses(config: $config);
		$run->decode = strtolower(trim((string)($config['decode'] ?? ResponseDecoderInterface::MODE_AUTO)));
		$run->items = array_values($call->items);

		return $run;
	}//end startRun()

	/**
	 * Perform one call per item, in the already-applied owner context.
	 *
	 * @param SourceCallRun $run The step run.
	 *
	 * @return array The output items.
	 *
	 * @throws FlowNodeException On any failure the author has not opted into.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function callForEachItem(SourceCallRun $run): array {
		// PASS 1 — render and GUARD every endpoint, before any request is
		// dispatched. See renderAndGuardEndpoints() for why it is its own
		// phase rather than part of the concurrent pass.
		[$endpoints, $records] = $this->renderAndGuardEndpoints(indexed: $run->items, config: $run->config);
		$run->endpoints = $endpoints;
		$run->records = $records;
		$this->resolveItemSources(run: $run);

		// PASS 2 — dispatch the calls CONCURRENTLY, bounded and in input order.
		$run->settled = $this->dispatchCalls(run: $run);
		$this->retryTransient(run: $run);

		// PASS 3 — apply the step's policy in INPUT order.
		//
		// Every decision below is the one the serial loop made; only the moment
		// the response arrived has changed. A run that fails on item 3 fails on
		// item 3 whichever order the responses came back in.
		$outputList = [];
		foreach (array_keys($run->items) as $index) {
			$run->index = $index;
			$outputList[] = $this->outputFor(run: $run);
		}

		return $outputList;
	}//end callForEachItem()

	/**
	 * Dispatch every item's call concurrently, bounded and in input order.
	 *
	 * @param SourceCallRun $run The step run, its endpoints and records rendered.
	 *
	 * @return array The settled call per item.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) The map callback receives the item; the call reads it from the run by index.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function dispatchCalls(SourceCallRun $run): array {
		return $this->concurrency->map(
			$run->items,
			fn (array $item, int $index): PromiseInterface => $this->dispatchOne(run: $run, index: $index),
			$this->concurrencyLimit(config: $run->config)
		);
	}//end dispatchCalls()

	/**
	 * Start the call of one item.
	 *
	 * An item whose source did not resolve makes no request; its failure is
	 * applied in the policy pass, in input order.
	 *
	 * @param SourceCallRun $run   The step run.
	 * @param int           $index The item's position.
	 *
	 * @return PromiseInterface The pending call.
	 */
	private function dispatchOne(SourceCallRun $run, int $index): PromiseInterface {
		if (isset($run->unresolved[$index]) === true) {
			return Create::promiseFor(null);
		}

		return $this->callService->callAsync(
			source: $run->sources[$index],
			endpoint: $run->endpoints[$index],
			method: $run->method,
			config: SourceCallRequest::build(config: $run->config, json: $run->records[$index])
		);
	}//end dispatchOne()

	/**
	 * Call again every item whose answer was a transient provider error, as the retry policy allows.
	 *
	 * Runs after the concurrent pass and before the policy pass, one item after
	 * another, so a retry's pause holds back only the step it belongs to.
	 *
	 * @param SourceCallRun $run The step run, its calls settled.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
	 */
	private function retryTransient(SourceCallRun $run): void {
		foreach (array_keys($run->settled) as $index) {
			if (isset($run->unresolved[$index]) === false) {
				$run->index = $index;
				$run->settled[$index] = $this->retryCall(run: $run, settled: $run->settled[$index]);
			}
		}
	}//end retryTransient()

	/**
	 * The current item's call, made again while it is a transient error.
	 *
	 * @param SourceCallRun $run     The step run, `index` naming the item.
	 * @param array         $settled The item's first settled call.
	 *
	 * @return array The last settled call.
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
	 */
	private function retryCall(SourceCallRun $run, array $settled): array {
		$target = $this->targetOf(run: $run);
		$config = SourceCallRequest::build(config: $run->config, json: $run->records[$run->index]);

		return $this->retryOf(run: $run)->settle(settled: $settled, again: fn (): array => $this->settle(target: $target, config: $config));
	}//end retryCall()

	/**
	 * The retry of the current item's call: its Source's `retryPolicy`, overridden by the step's.
	 *
	 * @param SourceCallRun $run The step run, `index` naming the item.
	 *
	 * @return SourceCallRetry The retry.
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
	 */
	private function retryOf(SourceCallRun $run): SourceCallRetry {
		return SourceCallRetry::forSource(source: $run->sources[$run->index], config: $run->config);
	}//end retryOf()

	/**
	 * Apply the step's policy to the current item's settled call.
	 *
	 * @param SourceCallRun $run The step run, `index` naming the item.
	 *
	 * @return array The output item.
	 *
	 * @throws FlowNodeException On a failure the `onError` policy does not absorb.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function outputFor(SourceCallRun $run): array {
		if (isset($run->unresolved[$run->index]) === true) {
			return $this->absorbFailure(run: $run, exception: $run->unresolved[$run->index]);
		}

		try {
			$result = $this->settledResult(run: $run);
		} catch (FlowNodeException $exception) {
			return $this->absorbFailure(run: $run, exception: $exception);
		}

		$json = FlowTemplate::write(json: $run->records[$run->index], path: $run->outputKey, value: $result);
		$json = $this->applyResponseMapping(config: $run->config, json: $json, payload: ($result['body'] ?? null));

		return $this->outputItem(run: $run, json: $json);
	}//end outputFor()

	/**
	 * The result of the item's call, with every page when the step pages.
	 *
	 * @param SourceCallRun $run The step run, `index` naming the item.
	 *
	 * @return array<string, mixed> The response result.
	 *
	 * @throws FlowNodeException On a failed call or page.
	 */
	private function settledResult(SourceCallRun $run): array {
		$result = $this->outcomeOf(settled: $run->settled[$run->index], target: $this->targetOf(run: $run));
		if (is_array($run->config['paginate'] ?? null) === true) {
			$result = $this->followPages(run: $run, first: $result);
		}

		return $result;
	}//end settledResult()

	/**
	 * Read the pages after the first, through the same source, one after another.
	 *
	 * @param SourceCallRun        $run   The step run, `index` naming the item.
	 * @param array<string, mixed> $first The first call's result.
	 *
	 * @return array<string, mixed> The result, its body holding every page's entries.
	 *
	 * @throws FlowNodeException When a next page fails.
	 *
	 * @spec openspec/changes/flow-call-paging-and-refusals/specs/flow-sync-steps/spec.md#requirement-a-source-call-reads-every-page-of-its-answer-req-fng-003
	 */
	private function followPages(SourceCallRun $run, array $first): array {
		$source = $run->sources[$run->index];
		$fetch = $this->pageFetcher(run: $run);

		return (new SourceCallPager(l10n: $this->l10n))->follow(
			paginate: (array)$run->config['paginate'],
			first: $first,
			request: [
				'endpoint' => $run->endpoints[$run->index],
				'config' => SourceCallRequest::build(config: $run->config, json: $run->records[$run->index]),
				'location' => (string)(((array)$source->getObject())['location'] ?? ''),
			],
			fetch: $fetch
		);
	}//end followPages()

	/**
	 * The callable the pager uses to fetch one more page.
	 *
	 * @param SourceCallRun $run The run being paged.
	 *
	 * @return callable The fetcher, taking an endpoint and a request config.
	 */
	private function pageFetcher(SourceCallRun $run): callable {
		return function (string $endpoint, array $config) use ($run): array {
			$target = new SourceCallTarget(
				reference: $run->references[$run->index],
				source: $run->sources[$run->index],
				endpoint: $endpoint,
				method: $run->method,
				accepted: $run->accepted,
				decode: $run->decode
			);

			$again = fn (): array => $this->settle(target: $target, config: $config);

			return $this->outcomeOf(settled: $this->retryOf(run: $run)->settle(settled: $again(), again: $again), target: $target);
		};
	}//end pageFetcher()

	/**
	 * Make one call and wait for it, settled the way the concurrent pass settles a call.
	 *
	 * @param SourceCallTarget     $target What the call is made to.
	 * @param array<string, mixed> $config The request config.
	 *
	 * @return array{ok: bool, value?: mixed, error?: \Throwable} The settled call.
	 */
	private function settle(SourceCallTarget $target, array $config): array {
		try {
			$value = $this->callService->callAsync(
				source: $target->source,
				endpoint: $target->endpoint,
				method: $target->method,
				config: $config
			)->wait();
		} catch (\Throwable $error) {
			return ['ok' => false, 'error' => $error];
		}

		return ['ok' => true, 'value' => $value];
	}//end settle()

	/**
	 * The call target of the current item.
	 *
	 * @param SourceCallRun $run The step run, `index` naming the item.
	 *
	 * @return SourceCallTarget The target.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function targetOf(SourceCallRun $run): SourceCallTarget {
		return new SourceCallTarget(
			reference: $run->references[$run->index],
			source: $run->sources[$run->index],
			endpoint: $run->endpoints[$run->index],
			method: $run->method,
			accepted: $run->accepted,
			decode: $run->decode
		);
	}//end targetOf()

	/**
	 * Log a failed call, and raise it or, under `continue`, carry it as error state.
	 *
	 * @param SourceCallRun     $run       The step run, `index` naming the item.
	 * @param FlowNodeException $exception The failure.
	 *
	 * @return array The output item carrying explicit error state.
	 *
	 * @throws FlowNodeException When the `onError` policy does not absorb the failure.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function absorbFailure(SourceCallRun $run, FlowNodeException $exception): array {
		$this->logFailure(run: $run, exception: $exception);

		if ($run->onError !== 'continue') {
			throw $exception;
		}

		return $this->errorItem(run: $run, exception: $exception);
	}//end absorbFailure()

	/**
	 * Log a failed call with the step, source, endpoint and method it concerned.
	 *
	 * @param SourceCallRun     $run       The step run, `index` naming the item.
	 * @param FlowNodeException $exception The failure.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function logFailure(SourceCallRun $run, FlowNodeException $exception): void {
		$this->logger->error(
			'[openconnector.source-call] ' . $exception->getMessage(),
			[
				'file' => __FILE__,
				'line' => __LINE__,
				'step' => $run->stepId,
				'source' => $run->references[$run->index],
				'endpoint' => $run->endpoints[$run->index],
				'method' => $run->method,
			]
		);
	}//end logFailure()

	/**
	 * An output item: the record, the input item's binary part and its position.
	 *
	 * @param SourceCallRun $run  The step run, `index` naming the item.
	 * @param array         $json The item's record.
	 *
	 * @return array The output item.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function outputItem(SourceCallRun $run, array $json): array {
		return [
			'json' => $json,
			'binary' => (array)($run->items[$run->index]['binary'] ?? []),
			'pairedItem' => ['item' => $run->index],
		];
	}//end outputItem()

	/**
	 * Render every item's endpoint and prove each one is in bounds.
	 *
	 * Its own phase, deliberately not folded into the concurrent pass. A
	 * containment refusal is a refusal of the STEP, not of one item: it
	 * aborts here whatever `onError` says, exactly as it did when the call
	 * loop was serial. Isolating it per item would quietly demote a security
	 * guard into a per-item `continue` — and doing it before dispatch means a
	 * document that names one out-of-bounds endpoint has made NO calls at
	 * all, rather than however many happened to be in flight when it was
	 * found.
	 *
	 * Returning the decoded `json` alongside the endpoints is what keeps that
	 * property: the later passes read the SAME record this one guarded,
	 * rather than decoding the item a second time and risking a different
	 * value reaching the request than the one that was checked.
	 *
	 * @param array $indexed The input items, re-indexed from zero.
	 * @param array $config The step's authored configuration.
	 *
	 * @return array{0: array<int, string>, 1: array<int, array>} The rendered
	 *                                                            endpoint per item, and the decoded `json` per item.
	 *
	 * @throws FlowNodeException When any rendered endpoint escapes its source.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function renderAndGuardEndpoints(array $indexed, array $config): array {
		$endpoints = [];
		$records = [];
		foreach ($indexed as $index => $item) {
			$json = (array)($item['json'] ?? []);

			$records[$index] = $json;
			$endpoints[$index] = $this->renderEndpoint(config: $config, json: $json, index: $index);
		}

		return [$endpoints, $records];
	}//end renderAndGuardEndpoints()

	/**
	 * Render one item's endpoint and check it stays inside the source.
	 *
	 * The rendered endpoint is checked again: a placeholder makes the literal
	 * check inconclusive by construction.
	 *
	 * @param array $config The step configuration.
	 * @param array $json   The item's record.
	 * @param int   $index  The item's position.
	 *
	 * @return string The rendered endpoint.
	 *
	 * @throws FlowNodeException When the body source or the endpoint is refused.
	 */
	private function renderEndpoint(array $config, array $json, int $index): string {
		SourceCallRequest::assertBodyFromResolves(config: $config, json: $json, index: $index, l10n: $this->l10n);
		$endpoint = FlowTemplate::renderString(template: (string)$config['endpoint'], json: $json);

		FlowConfigGuard::assertEndpointContained(endpoint: $endpoint, l10n: $this->l10n, rendered: true);

		return $endpoint;
	}//end renderEndpoint()

	/**
	 * How many calls this step may have in flight at once.
	 *
	 * Unset means the shared default rather than "one": a flow-based read that
	 * silently ran serially would be the regression this concurrency exists to
	 * avoid. The value is clamped by `FlowConcurrency` itself, so a typo in an
	 * authored document cannot become a burst against an upstream.
	 *
	 * @param array $config The step's authored configuration.
	 *
	 * @return int|null The requested limit, or null for the shared default.
	 */
	private function concurrencyLimit(array $config): ?int {
		if (isset($config['concurrency']) === false) {
			return null;
		}

		return (int)$config['concurrency'];
	}//end concurrencyLimit()

	/**
	 * Normalise one settled call into the result written onto its item.
	 *
	 * This is the second half of what used to be `performCall()`. The dispatch
	 * half moved into the concurrent pass; everything here is unchanged
	 * decision-making, run once per item in INPUT order — so which response
	 * arrived first cannot change which item a run fails on.
	 *
	 * @param array            $settled One `FlowConcurrency::map()` result.
	 * @param SourceCallTarget $target  What the call was made to.
	 *
	 * @return array The response result written onto the item.
	 *
	 * @throws FlowNodeException On a non-accepted status, a transport failure or a body that does not decode.
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#requirement-a-node-that-calls-a-source-once-per-item-dispatches-those-calls-concurrently-req-015
	 */
	private function outcomeOf(array $settled, SourceCallTarget $target): array {
		$callLog = $this->callLogOf(settled: $settled, target: $target);

		$response = (array)(((array)$callLog->getObject())['response'] ?? []);
		$status = self::statusOf(body: (array)$callLog->getObject(), response: $response);

		if ($this->isSuccess(statusCode: $status['code'], accepted: $target->accepted) === false) {
			throw $this->statusRefusal(target: $target, status: $status, callLogUuid: $callLog->getUuid());
		}

		return $this->callResult(
			target: $target,
			response: $response,
			status: $status,
			callLogUuid: $callLog->getUuid()
		);
	}//end outcomeOf()

	/**
	 * The result written onto the item for an accepted call.
	 *
	 * @param SourceCallTarget $target      The call target.
	 * @param array            $response    The response part of the call log.
	 * @param array            $status      The status as `code` and `message`.
	 * @param string|null      $callLogUuid The call log's uuid.
	 *
	 * @return array The response result.
	 *
	 * @throws FlowNodeException When the body does not decode.
	 */
	private function callResult(SourceCallTarget $target, array $response, array $status, ?string $callLogUuid): array {
		return [
			'status' => $status['code'],
			'statusMessage' => $status['message'],
			'headers' => (array)($response['headers'] ?? []),
			'body' => $this->decodeBody(
				response: $response,
				decode: $target->decode,
				context: [$target->reference, $target->endpoint, $target->method, $status['code']]
			),
		] + $this->callIdentity(target: $target, callLogUuid: $callLogUuid, response: $response);
	}//end callResult()

	/**
	 * The refusal raised when a call returned a status the step does not accept.
	 *
	 * @param SourceCallTarget $target      The call target.
	 * @param array            $status      The status as `code` and `message`.
	 * @param string|null      $callLogUuid The call log's uuid.
	 *
	 * @return FlowNodeException The exception to throw.
	 */
	private function statusRefusal(SourceCallTarget $target, array $status, ?string $callLogUuid): FlowNodeException {
		return new FlowNodeException(
			message: $this->l10n->t(
				'The call to source "%1$s" endpoint "%2$s" returned status %3$s (%4$s), '
				. 'which the step does not accept.',
				[$target->reference, $target->endpoint, (string)($status['code'] ?? 'unknown'), $status['message']]
			),
			details: ['kind' => 'status', 'status' => $status['code'], 'statusMessage' => $status['message']]
				+ $target->where()
				+ ['callLog' => $callLogUuid]
		);
	}//end statusRefusal()

	/**
	 * The fields of a call result that identify the call.
	 *
	 * @param SourceCallTarget $target      The call target.
	 * @param string|null      $callLogUuid The call log's uuid.
	 * @param array            $response    The response part of the call log.
	 *
	 * @return array<string, mixed> The identifying fields.
	 */
	private function callIdentity(SourceCallTarget $target, ?string $callLogUuid, array $response): array {
		return [
			'source' => $target->reference,
			'sourceId' => $target->source->getUuid(),
			'endpoint' => $target->endpoint,
			'method' => $target->method,
			'callLog' => $callLogUuid,
			'latencyMs' => self::latencyOf(response: $response),
		];
	}//end callIdentity()

	/**
	 * The HTTP status of a call log: its own, else the response's, else null.
	 *
	 * @param array $body     The call log object.
	 * @param array $response The response part of the call log.
	 *
	 * @return array{code: int|null, message: string} The status code and message.
	 */
	private static function statusOf(array $body, array $response): array {
		$code = $body['statusCode'] ?? ($response['statusCode'] ?? null);
		if ($code !== null) {
			$code = (int)$code;
		}

		return [
			'code' => $code,
			'message' => (string)($body['statusMessage'] ?? ($response['statusMessage'] ?? '')),
		];
	}//end statusOf()

	/**
	 * How long the call took, in whole milliseconds, as the call log measured it.
	 *
	 * @param array $response The CallLog's response array.
	 *
	 * @return int|null The duration, or null when the call log holds none.
	 *
	 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-002-a-source-call-reports-how-long-it-took
	 */
	private static function latencyOf(array $response): ?int {
		if (is_numeric($response['responseTime'] ?? null) === false) {
			return null;
		}

		return (int)round((float)$response['responseTime']);

	}//end latencyOf()

	/**
	 * The call log a settled call produced, or the failure it is.
	 *
	 * A transport-level failure (DNS, TLS, timeout, connection refused) is a
	 * failed call, never an empty response body. `callAsync()` converts every
	 * reason it CAN into a CallLog (a 4xx, a 5xx, a refused connection), so a
	 * rejection here is one that was not convertible at all.
	 *
	 * @param array            $settled One `FlowConcurrency::map()` result.
	 * @param SourceCallTarget $target  What the call was made to.
	 *
	 * @return ObjectEntity The call log.
	 *
	 * @throws FlowNodeException On a transport failure or a missing call log.
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#requirement-a-node-that-calls-a-source-once-per-item-dispatches-those-calls-concurrently-req-015
	 */
	private function callLogOf(array $settled, SourceCallTarget $target): ObjectEntity {
		if ($settled['ok'] === false) {
			throw $this->transportFailure(target: $target, reason: $settled['error']);
		}

		$callLog = $settled['value'];
		if (($callLog instanceof ObjectEntity) === false) {
			// Defensive, and load-bearing: the two dispatch modes are kept in
			// step by `finalizeCall()`, so anything else here means that
			// contract moved. Say so rather than read `getObject()` off it.
			throw $this->noCallLog(target: $target);
		}

		return $callLog;
	}//end callLogOf()

	/**
	 * The refusal raised when a call failed at transport level.
	 *
	 * @param SourceCallTarget $target The call target.
	 * @param Throwable        $reason The transport failure.
	 *
	 * @return FlowNodeException The exception to throw.
	 */
	private function transportFailure(SourceCallTarget $target, Throwable $reason): FlowNodeException {
		return new FlowNodeException(
			message: $this->l10n->t(
				'The call to source "%1$s" endpoint "%2$s" failed at transport level: %3$s',
				[$target->reference, $target->endpoint, $reason->getMessage()]
			),
			details: ['kind' => 'transport', 'status' => null] + $target->where(),
			previous: $reason
		);
	}//end transportFailure()

	/**
	 * The refusal raised when a settled call produced no call log.
	 *
	 * @param SourceCallTarget $target The call target.
	 *
	 * @return FlowNodeException The exception to throw.
	 */
	private function noCallLog(SourceCallTarget $target): FlowNodeException {
		return new FlowNodeException(
			message: $this->l10n->t(
				'The call to source "%1$s" endpoint "%2$s" did not produce a call log.',
				[$target->reference, $target->endpoint]
			),
			details: ['kind' => 'transport', 'status' => null] + $target->where()
		);
	}//end noCallLog()

	/**
	 * Give every item the source it is sent through.
	 *
	 * A plain reference gives every item the step's one source. A templated
	 * reference (for example `jobboard-{{ json.channel }}`) is rendered per
	 * item and each distinct name is looked up once per run. An item whose
	 * name does not resolve fails on its own: under `continue` it becomes an
	 * error item and the other items are still sent; under any other policy
	 * the step refuses before a single request is made, as a plain unknown
	 * source does.
	 *
	 * @param SourceCallRun $run The step run, its records rendered.
	 *
	 * @return void
	 *
	 * @throws FlowNodeException When an item's source does not resolve and the policy does not absorb it.
	 *
	 * @spec openspec/specs/job-board-connectors/spec.md#requirement-a-flow-step-can-pick-its-source-and-mapping-per-item-req-jbc-001
	 */
	private function resolveItemSources(SourceCallRun $run): void {
		$resolved = [];
		foreach (array_keys($run->items) as $index) {
			$this->assignItemSource(run: $run, index: $index, resolved: $resolved);
		}

		if ($run->unresolved === [] || $run->onError === 'continue') {
			return;
		}

		$run->index = (int)array_key_first($run->unresolved);
		$this->logFailure(run: $run, exception: $run->unresolved[$run->index]);

		throw $run->unresolved[$run->index];
	}//end resolveItemSources()

	/**
	 * Give one item its source: the step's one source for a plain reference,
	 * else the source its rendered name resolves to, looked up once per name.
	 * An item whose name does not resolve is recorded as unresolved.
	 *
	 * @param SourceCallRun                            $run      The step run, its records rendered.
	 * @param int                                      $index    The item's index.
	 * @param array<string, ObjectEntity|FlowNodeException> $resolved Lookups made so far in this run, by name.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-board-connectors/spec.md#requirement-a-flow-step-can-pick-its-source-and-mapping-per-item-req-jbc-001
	 */
	private function assignItemSource(SourceCallRun $run, int $index, array &$resolved): void {
		if ($run->source !== null) {
			$run->references[$index] = $run->reference;
			$run->sources[$index] = $run->source;
			return;
		}

		$name = FlowTemplate::renderReference(template: $run->reference, json: $run->records[$index]);
		$run->references[$index] = $name;
		if (array_key_exists($name, $resolved) === false) {
			$resolved[$name] = $this->resolveItemSource(name: $name);
		}

		$this->placeSource(run: $run, index: $index, outcome: $resolved[$name]);
	}//end assignItemSource()

	/**
	 * Record a resolved source, or the failure that applies, for one item.
	 *
	 * @param SourceCallRun                $run     The step run.
	 * @param int                          $index   The item's position.
	 * @param ObjectEntity|FlowNodeException $outcome The resolved source or its failure.
	 *
	 * @return void
	 */
	private function placeSource(SourceCallRun $run, int $index, ObjectEntity|FlowNodeException $outcome): void {
		if ($outcome instanceof ObjectEntity) {
			$run->sources[$index] = $outcome;
			return;
		}

		$run->unresolved[$index] = $outcome;
	}//end placeSource()

	/**
	 * Resolve one item's rendered source name, or say why there is none.
	 *
	 * @param string $name The rendered source name.
	 *
	 * @return ObjectEntity|FlowNodeException The Source, or the item's failure.
	 *
	 * @spec openspec/specs/job-board-connectors/spec.md#requirement-a-flow-step-can-pick-its-source-and-mapping-per-item-req-jbc-001
	 */
	private function resolveItemSource(string $name): ObjectEntity|FlowNodeException {
		if ($name === '') {
			return $this->noSourceConfigured(name: $name, previous: null);
		}

		try {
			return $this->resolvePreferred(reference: $name);
		} catch (FlowNodeException $exception) {
			return $this->noSourceConfigured(name: $name, previous: $exception);
		}
	}//end resolveItemSource()

	/**
	 * The failure recorded for an item whose source name resolves to nothing.
	 *
	 * @param string                 $name     The source name.
	 * @param FlowNodeException|null $previous The lookup failure, when there was one.
	 *
	 * @return FlowNodeException The failure.
	 */
	private function noSourceConfigured(string $name, ?FlowNodeException $previous): FlowNodeException {
		return new FlowNodeException(
			message: $this->l10n->t(
				'No source configured: "%1$s". This item makes no request.',
				[$name]
			),
			details: ['kind' => 'source', 'source' => $name],
			previous: $previous
		);
	}//end noSourceConfigured()

	/**
	 * Resolve the Source named by the step, or the connected source it prefers.
	 *
	 * @param string $reference The authored source reference.
	 *
	 * @return ObjectEntity The Source the call goes through.
	 *
	 * @throws FlowNodeException When the reference resolves to no Source.
	 *
	 * @spec openspec/changes/github-app-wiring/specs/flow-nodes/spec.md#requirement-a-source-hands-its-calls-to-a-connected-preferred-source
	 */
	private function resolvePreferred(string $reference): ObjectEntity {
		return $this->preferredOr(source: $this->resolveSource(reference: $reference));
	}//end resolvePreferred()

	/**
	 * The connected source this source prefers, else this source.
	 *
	 * A preferred source that does not resolve, or is not connected yet, leaves
	 * the step on the source it names, exactly as before.
	 *
	 * @param ObjectEntity $source The source the step names.
	 *
	 * @return ObjectEntity
	 *
	 * @spec openspec/changes/github-app-wiring/specs/flow-nodes/spec.md#requirement-a-source-hands-its-calls-to-a-connected-preferred-source
	 */
	private function preferredOr(ObjectEntity $source): ObjectEntity {
		$data  = (array) $source->getObject();
		$other = $this->sourceOrNull(reference: SourcePreference::preferred(sourceData: $data));
		if ($other === null || SourcePreference::connected(sourceData: $data, preferredData: (array) $other->getObject()) === false) {
			return $source;
		}

		return $other;
	}//end preferredOr()

	/**
	 * The Source a reference names, or null for no reference or one that does not resolve.
	 *
	 * @param string|null $reference The source reference, or null.
	 *
	 * @return ObjectEntity|null
	 */
	private function sourceOrNull(?string $reference): ?ObjectEntity {
		if ($reference === null) {
			return null;
		}

		try {
			return $this->resolveSource(reference: $reference);
		} catch (FlowNodeException) {
			return null;
		}
	}//end sourceOrNull()

	/**
	 * Resolve the Source named by the step, or refuse.
	 *
	 * Reads register `openconnector`, schema `source`, and NEVER creates one:
	 * a find-or-create from a flow document is a raw-URL node wearing a
	 * Source's clothes.
	 *
	 * The read bypasses RBAC and multitenancy for the same reason
	 * `SynchronizationService::findSourceObject()` does: the `source` schema is
	 * admin-owned configuration, the ENGINE needs it rather than the user, and
	 * the resolved object never leaves this class — it is handed straight to
	 * `CallService`, which enforces the Source's own preconditions. The run
	 * owner's identity governs the CALL, not this configuration read.
	 *
	 * @param string $reference The authored source reference.
	 *
	 * @return ObjectEntity The resolved Source object.
	 *
	 * @throws FlowNodeException When the reference resolves to no Source.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function resolveSource(string $reference): ObjectEntity {
		try {
			$source = $this->findSource(reference: $reference);
		} catch (Throwable $exception) {
			throw $this->sourceUnresolved(reference: $reference, exception: $exception);
		}

		if ($source === null) {
			throw $this->sourceMissing(reference: $reference);
		}

		return $source;
	}//end resolveSource()

	/**
	 * Look the source up, unscoped.
	 *
	 * A flow node resolves the source its definition names, during a run that may have no user.
	 *
	 * @param string $reference The source reference.
	 *
	 * @return ObjectEntity|null The source, or null when none exists.
	 */
	private function findSource(string $reference): ?ObjectEntity {
		return $this->objectService->find(
			id: $reference,
			options: new ObjectFindOptions(register: self::SOURCE_REGISTER, schema: self::SOURCE_SCHEMA),
			_rbac: false,
			_multitenancy: false
		);
	}//end findSource()

	/**
	 * The refusal raised when looking up the source failed.
	 *
	 * @param string    $reference The source reference.
	 * @param Throwable $exception The lookup failure.
	 *
	 * @return FlowNodeException The exception to throw.
	 */
	private function sourceUnresolved(string $reference, Throwable $exception): FlowNodeException {
		return new FlowNodeException(
			message: $this->l10n->t(
				'The source "%1$s" named by this step could not be resolved: %2$s. '
				. 'No source is created and no request is made.',
				[$reference, $exception->getMessage()]
			),
			details: ['kind' => 'source', 'source' => $reference],
			previous: $exception
		);
	}//end sourceUnresolved()

	/**
	 * The refusal raised when the source does not exist.
	 *
	 * @param string $reference The source reference.
	 *
	 * @return FlowNodeException The exception to throw.
	 */
	private function sourceMissing(string $reference): FlowNodeException {
		return new FlowNodeException(
			message: $this->l10n->t(
				'The source "%1$s" named by this step does not exist. '
				. 'No source is created and no request is made.',
				[$reference]
			),
			details: ['kind' => 'source', 'source' => $reference]
		);
	}//end sourceMissing()

	/**
	 * Decode the response body in the step's `decode` mode.
	 *
	 * Unset or `auto` keeps the behaviour this node always had: JSON when it
	 * parses, otherwise the body as it came, and a non-UTF-8 body that
	 * `CallService` stored as base64 is handed on untouched. A named mode asks
	 * for a specific reading, so the stored base64 is undone first and a body
	 * that does not decode FAILS the item rather than becoming an empty value.
	 *
	 * @param array $response The CallLog's response array.
	 * @param string $decode The decode mode.
	 * @param array $context The source reference, endpoint, method and status, for a decode failure.
	 *
	 * @return mixed The decoded payload, or the raw string.
	 *
	 * @throws FlowNodeException When a named mode cannot decode the body.
	 *
	 * @spec openspec/specs/github-publiccode-source/spec.md#requirement-a-file-that-does-not-decode-fails-its-item-req-ghp-003
	 */
	private function decodeBody(array $response, string $decode, array $context): mixed {
		$body = ($response['body'] ?? null);
		$transportBase64 = ((string)($response['encoding'] ?? 'UTF-8') !== 'UTF-8');

		if ($this->staysRaw(body: $body, decode: $decode, transportBase64: $transportBase64) === true) {
			return $body;
		}

		$body = $this->bodyBytes(body: $body, transportBase64: $transportBase64);

		$contentType = $this->decoder->contentType(headers: (array)($response['headers'] ?? []));

		try {
			return $this->decoder->decode(body: $body, mode: $decode, contentType: $contentType);
		} catch (ResponseDecodeException $exception) {
			throw $this->decodeRefusal(exception: $exception, context: $context);
		}
	}//end decodeBody()

	/**
	 * Whether the body is handed on as it came, without a parser.
	 *
	 * `CallService` base64-encodes a body that is not valid UTF-8; handing that
	 * to a parser would only produce noise.
	 *
	 * @param mixed  $body            The raw response body.
	 * @param string $decode          The step's decode mode.
	 * @param bool   $transportBase64 Whether the body travelled base64-encoded.
	 *
	 * @return bool True when the body is returned undecoded.
	 */
	private function staysRaw(mixed $body, string $decode, bool $transportBase64): bool {
		if ($decode !== ResponseDecoderInterface::MODE_AUTO && $decode !== ResponseDecoderInterface::MODE_TEXT) {
			return false;
		}

		return is_string($body) === false || $transportBase64 === true;
	}//end staysRaw()

	/**
	 * The refusal raised when the body does not read in the chosen mode.
	 *
	 * @param ResponseDecodeException $exception The decode failure.
	 * @param array                   $context   The source, endpoint, method and status of the call.
	 *
	 * @return FlowNodeException The exception to throw.
	 */
	private function decodeRefusal(ResponseDecodeException $exception, array $context): FlowNodeException {
		[$reference, $endpoint] = array_pad($context, 2, null);

		return new FlowNodeException(
			message: $this->l10n->t(
				'The response of source "%1$s" endpoint "%2$s" could not be read as %3$s: %4$s',
				[(string)$reference, (string)$endpoint, $exception->getMode(), $exception->getReason()]
			),
			details: self::decodeDetails(mode: $exception->getMode(), context: $context),
			previous: $exception
		);
	}//end decodeRefusal()

	/**
	 * The structured details of a decode refusal.
	 *
	 * @param string $mode    The decode mode that failed.
	 * @param array  $context The source, endpoint, method and status of the call.
	 *
	 * @return array<string, mixed> The details.
	 */
	private static function decodeDetails(string $mode, array $context): array {
		[$reference, $endpoint, $method, $statusCode] = array_pad($context, 4, null);

		return [
			'kind' => 'decode',
			'decode' => $mode,
			'status' => $statusCode,
			'source' => $reference,
			'endpoint' => $endpoint,
			'method' => $method,
		];
	}//end decodeRefusal()

	/**
	 * The response body as a string, with CallService's base64 transport undone.
	 *
	 * @param mixed $body The stored body.
	 * @param bool $transportBase64 Whether the body was stored base64-encoded.
	 *
	 * @return string The body bytes.
	 */
	private function bodyBytes(mixed $body, bool $transportBase64): string {
		if (is_string($body) === false) {
			return '';
		}

		if ($transportBase64 === true) {
			$bytes = base64_decode($body, true);
			if ($bytes !== false) {
				return $bytes;
			}
		}

		return $body;
	}//end bodyBytes()

	/**
	 * Apply `responseMapping` onto the item's record.
	 *
	 * @param array $config The step's authored configuration.
	 * @param array $json The item's record.
	 * @param mixed $payload The decoded response payload.
	 *
	 * @return array The record, with the mapped values written.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function applyResponseMapping(array $config, array $json, mixed $payload): array {
		foreach (self::stringPairs(mapping: ($config['responseMapping'] ?? null)) as $target => $selector) {
			$json = FlowTemplate::write(
				json: $json,
				path: $target,
				value: FlowTemplate::select(payload: $payload, selector: $selector)
			);
		}

		return $json;
	}//end applyResponseMapping()

	/**
	 * The entries of a mapping whose key and value are both strings.
	 *
	 * @param mixed $mapping The configured mapping, of any shape.
	 *
	 * @return array<string, string> The usable target => selector pairs.
	 */
	private static function stringPairs(mixed $mapping): array {
		if (is_array($mapping) === false) {
			return [];
		}

		return array_filter(
			$mapping,
			fn (mixed $selector, mixed $target): bool => is_string($target) === true && is_string($selector) === true,
			ARRAY_FILTER_USE_BOTH
		);
	}//end stringPairs()

	/**
	 * Build the output item for a failed call under `onError: continue`.
	 *
	 * The output key is deliberately NOT written: a failed item must not be
	 * shaped like a successful one.
	 *
	 * @param SourceCallRun     $run       The step run, `index` naming the item.
	 * @param FlowNodeException $exception The failure.
	 *
	 * @return array The output item carrying explicit error state.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function errorItem(SourceCallRun $run, FlowNodeException $exception): array {
		$json = $run->records[$run->index];
		$json[FlowNodeSupport::ERROR_KEY] = $this->errorState(run: $run, exception: $exception);

		return $this->outputItem(run: $run, json: $json);

	}//end errorItem()

	/**
	 * The explicit error state of a failed call.
	 *
	 * @param SourceCallRun     $run       The step run, `index` naming the item.
	 * @param FlowNodeException $exception The failure.
	 *
	 * @return array The error state.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function errorState(SourceCallRun $run, FlowNodeException $exception): array {
		$details = $exception->getDetails();

		return [
			'step' => $run->stepId,
			'node' => self::NODE_ID,
			'status' => ($details['status'] ?? null),
			'statusMessage' => ($details['statusMessage'] ?? null),
			'kind' => ($details['kind'] ?? 'call'),
			'message' => $exception->getMessage(),
			'source' => $run->references[$run->index],
			'endpoint' => $run->endpoints[$run->index],
			'method' => $run->method,
		];

	}//end errorState()

	/**
	 * Whether a status counts as a success for this step.
	 *
	 * @param int|null $statusCode The status, or null when there was none.
	 * @param array $accepted Statuses the author opted into.
	 *
	 * @return boolean Whether the call succeeded.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function isSuccess(?int $statusCode, array $accepted): bool {
		if ($statusCode === null) {
			return false;
		}

		if (in_array($statusCode, $accepted, true) === true) {
			return true;
		}

		return ($statusCode >= 200 && $statusCode < 300);
	}//end isSuccess()

	/**
	 * The statuses the author opted into, as integers.
	 *
	 * @param array $config The step's authored configuration.
	 *
	 * @return array<int, int> The accepted statuses.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function acceptedStatuses(array $config): array {
		$accepted = ($config['acceptStatuses'] ?? []);
		if (is_array($accepted) === false) {
			return [];
		}

		return array_map('intval', array_values($accepted));
	}//end acceptedStatuses()

	/**
	 * Reject an output key or mapping target that claims a reserved item key.
	 *
	 * @param array $config The step's authored configuration.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When a key is reserved.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	private function assertOutput(array $config): void {
		if (array_key_exists('output', $config) === true) {
			FlowConfigGuard::assertOutputKeyAllowed(outputKey: (string)$config['output'], l10n: $this->l10n);
		}

		$mapping = ($config['responseMapping'] ?? []);
		if (is_array($mapping) === false) {
			return;
		}

		foreach (array_keys($mapping) as $target) {
			if (is_string($target) === false) {
				continue;
			}

			FlowConfigGuard::assertOutputKeyAllowed(outputKey: $target, l10n: $this->l10n);
		}

	}//end assertOutput()
}//end class
