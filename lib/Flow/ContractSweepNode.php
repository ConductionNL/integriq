<?php

/**
 * Integriq Contract Sweep flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `openconnector.contract-sweep` — the "[Stale sweep]" step of the decomposed
 * synchronization flow: objects whose contracts were NOT touched by this pass
 * are gone from the source, and this step hands their cleanup to the EXISTING
 * guarded deletion, `SynchronizationService::deleteInvalidObjects()`.
 *
 * WHY NOTHING IS RE-IMPLEMENTED — ESPECIALLY NOT HERE
 * ---------------------------------------------------
 * Deletion is the one place a sync can destroy data, and the service method
 * already carries every guard that history demanded: the incremental-mode
 * refusal, the fetch-completeness gate, and the deletion-ratio guard. This
 * node re-implements NONE of them. It collects the pass's target ids, calls
 * the service once, and SURFACES the guard verdict in its summary item — a
 * sweep the guards refused reports `guarded: true` with the reason, never a
 * silent zero.
 *
 * WHY THE SWEEP GATES ON A COMPLETE PASS
 * --------------------------------------
 * A partial run must never delete objects it simply did not reach. The
 * `fetchComplete` config is either a literal boolean or a dot-path read from
 * the first item (where the fetch step reports its completeness), and an
 * ABSENT value reads as false — fail closed: an unknown completeness is not a
 * safe basis for a diff-based cleanup, and `force` deliberately does NOT
 * bypass this gate (the service refuses regardless).
 *
 * WHY ONE SUMMARY ITEM
 * --------------------
 * This is a reporting step at the end of a pass, not a fan-out: downstream
 * steps branch on the sweep's outcome (notify on a guarded sweep, log the
 * count), never on individual deleted objects — the service already logs
 * those. So exactly one item is emitted, the same summary-only shape
 * `synchronization-run` uses for a zero-object run.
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
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Service\SynchronizationServiceInterface;
use OCA\OpenRegister\Service\Flow\FlowItems;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\ICallFlowNode;
use OCA\OpenRegister\Service\Flow\IFlowEndNode;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigForm;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigKeys;
use OCA\OpenRegister\Service\Flow\IFlowNodeLogActions;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Sweeps stale objects after a complete pass, through the guarded deletion.
 *
 * Implements {@see IFlowEndNode}: this is the last functional step of every
 * generated synchronization pipeline (`SynchronizationFlowGenerator`), with no
 * outgoing edge of its own. Without this marker the connectivity check would
 * flag it as an unintentional dead end, and the generator used to "fix" that
 * by appending `openregister.end`, which does something stronger than mark a
 * path connected: it throws `FlowStop`, which `FlowEngine` reports as a
 * `stopped` run. Every generated sync then showed `stopped` instead of
 * `completed` for a perfectly normal pass. Marking the TYPE as an end
 * satisfies the connectivity check without the engine ever treating a
 * successful sweep as a deliberate early halt.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/tasks.md#1-engine-steps-each-a-thin-adapter-over-a-kept-service
 */
class ContractSweepNode implements
	ICallFlowNode,
	IFlowNodeConfigKeys,
	IFlowNodeConfigForm,
	IFlowNodeLogActions,
	ContractSweepNodeInterface,
	IFlowEndNode {
	use FlowNodePaletteDefaults;

	/**
	 * Palette icon: app and image path.
	 */
	private const PALETTE_ICON = ['integriq', 'flow-synchronization-run.svg'];

	use SynchronizationLogActions;

	/**
	 * The item key the summary is written under.
	 *
	 * Fixed rather than configurable: the step emits one summary item of its
	 * own making, so there is no author-supplied record whose keys it could
	 * collide with.
	 *
	 * @var string
	 */
	private const OUTPUT_KEY = 'sweep';

	/**
	 * The dot-path an unset `targetIdsPosition` reads each target uuid from.
	 *
	 * @var string
	 */
	private const DEFAULT_TARGET_IDS_POSITION = 'uuid';

	/**
	 * Constructor.
	 *
	 * @param SynchronizationServiceInterface $synchronizationService The engine owning the guarded deletion.
	 * @param FlowOwner $flowOwner Fail-closed run-owner resolution.
	 * @param IL10N $l10n Translations.
	 * @param IURLGenerator $urlGenerator For the palette icon.
	 * @param LoggerInterface $logger Run diagnostics.
	 */
	public function __construct(
		private readonly SynchronizationServiceInterface $synchronizationService,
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
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Clean contracts');
	}//end getDisplayName()

	/**
	 * Palette description.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function getDescription(): string {
		return $this->l10n->t(
			'After a complete pass, remove objects the source no longer has — through the guarded deletion, never around it.'
		);

	}//end getDescription()

	/**
	 * The node's whole config vocabulary.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function configKeys(): array {
		return [
			'synchronization',
			'targetIdsPosition',
			'fetchComplete',
			'force',
			'onError',
		];
	}//end configKeys()

	/**
	 * The fields this node's configuration is edited through.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function configForm(): array {
		return [
			[
				'key' => 'synchronization',
				'label' => $this->l10n->t('Synchronization'),
				'type' => 'select',
				'help' => $this->l10n->t('The synchronization whose stale objects this step sweeps.'),
				'required' => true,
				'optionsFrom' => '/apps/openregister/api/objects/integriq/synchronization',
			],
			[
				'key' => 'targetIdsPosition',
				'label' => $this->l10n->t('Target id path'),
				'type' => 'text',
				'help' => $this->l10n->t(
					'Dot-path to the synced target uuid on each item. Defaults to "uuid".'
				),
			],
			[
				'key' => 'fetchComplete',
				'label' => $this->l10n->t('Fetch complete'),
				'type' => 'text',
				'help' => $this->l10n->t(
					'Only sweep after a complete pass; a partial run must never delete what it did not reach. '
					. 'A literal true/false, or a dot-path read from the first item.'
				),
			],
			[
				'key' => 'force',
				'label' => $this->l10n->t('Force deletion'),
				'type' => 'boolean',
				'help' => $this->l10n->t(
					'Overrides the deletion-ratio guard that stops a sweep from deleting an implausible share of '
					. 'the synchronization\'s objects. It never bypasses the fetch-completeness gate. Leave off '
					. 'unless a large legitimate cleanup was refused and you have verified the source really '
					. 'dropped those objects.'
				),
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
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function validateConfig(array $config): void {
		FlowConfigGuard::assertNoForbiddenFields(config: $config, l10n: $this->l10n);
		FlowNodeSupport::assertReference(config: $config, key: 'synchronization', l10n: $this->l10n);

		if (array_key_exists('targetIdsPosition', $config) === true
			&& (is_string($config['targetIdsPosition']) === false || trim($config['targetIdsPosition']) === '')
		) {
			throw new UnexpectedValueException($this->l10n->t('The "%1$s" field must be a non-empty dot-path when set.', ['targetIdsPosition']));
		}

		$this->assertSweepFlags(config: $config);

		FlowNodeSupport::assertOnError(config: $config, l10n: $this->l10n);

	}//end validateConfig()

	/**
	 * Reject a malformed `fetchComplete` or `force` value, at flow-save time.
	 *
	 * @param array $config The step's authored configuration.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When either flag is unusable.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function assertSweepFlags(array $config): void {
		if (self::fetchCompleteUnusable(config: $config) === true) {
			throw new UnexpectedValueException(
				$this->l10n->t('The "fetchComplete" field must be true, false, or a non-empty dot-path.')
			);
		}

		if (array_key_exists('force', $config) === true && is_bool($config['force']) === false) {
			throw new UnexpectedValueException(
				$this->l10n->t('The "force" field must be true or false.')
			);
		}

	}//end assertSweepFlags()

	/**
	 * Whether the config sets `fetchComplete` to something other than a boolean or a non-empty dot-path.
	 *
	 * @param array $config The step's authored configuration.
	 *
	 * @return bool
	 */
	private static function fetchCompleteUnusable(array $config): bool {
		if (array_key_exists('fetchComplete', $config) === false || is_bool($config['fetchComplete']) === true) {
			return false;
		}

		return is_string($config['fetchComplete']) === false || trim($config['fetchComplete']) === '';
	}//end fetchCompleteUnusable()

	/**
	 * Sweep the synchronization's stale objects and emit ONE summary item.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array Exactly one summary item, or none for an empty input.
	 *
	 * @throws FlowNodeException On an unattributed run or a failed sweep under `stop`.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function execute(FlowNodeCall $call): array {
		if ($call->items === []) {
			return [];
		}

		$this->validateConfig(config: $call->config);

		$owner = $this->flowOwner->resolve(context: $call->context, nodeId: self::NODE_ID);

		return $this->flowOwner->runAs(user: $owner, callback: function () use ($call) { return $this->sweep(call: $call); });

	}//end execute()

	/**
	 * Delegate the sweep to the guarded deletion and summarise its verdict.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array Exactly one summary item.
	 *
	 * @throws FlowNodeException When the sweep fails and the policy is `stop`.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function sweep(FlowNodeCall $call): array {
		$config = $call->config;
		$reference = trim((string)$config['synchronization']);
		$targetIds = $this->collectTargetIds(items: $call->items, config: $config);
		$fetchComplete = $this->fetchCompleteFrom(items: $call->items, config: $config);

		try {
			[$deleted, $guardInfo] = $this->deleteInvalid(
				reference: $reference,
				targetIds: $targetIds,
				fetchComplete: $fetchComplete,
				force: (bool)($config['force'] ?? false)
			);
		} catch (Throwable $exception) {
			return $this->failureFor(exception: $exception, reference: $reference, call: $call);
		}

		$out = $this->summaryItems(
			reference: $reference,
			deleted: $deleted,
			guardInfo: $guardInfo,
			targetIdCount: count($targetIds),
			fetchComplete: $fetchComplete
		);

		// Written after the output is fully constructed, matching OpenRegister's
		// ObjectWriteNode convention: a report describes a COMPLETED execution.
		FlowNodeSupport::report(context: $call->context, key: 'sweep', report: ['swept' => ['count' => $deleted]]);

		return $out;
	}//end sweep()

	/**
	 * Run the guarded deletion for one synchronization.
	 *
	 * @param string $reference     The synchronization reference.
	 * @param array  $targetIds     The target ids that were synchronized.
	 * @param bool   $fetchComplete Whether the fetch was complete.
	 * @param bool   $force         Whether the guard is overridden.
	 *
	 * @return array{0: int, 1: array} The deleted count and the guard info.
	 *
	 * @throws Throwable When the lookup or the deletion fails.
	 */
	private function deleteInvalid(string $reference, array $targetIds, bool $fetchComplete, bool $force): array {
		$synchronization = $this->synchronizationService->getSynchronization(id: $reference)->jsonSerialize();

		$guardInfo = null;
		$deleted = $this->synchronizationService->deleteInvalidObjects(
			synchronization: $synchronization,
			synchronizedTargetIds: $targetIds,
			fetchComplete: $fetchComplete,
			forceDeletion: $force,
			guardInfo: $guardInfo
		);

		return [$deleted, (array)($guardInfo ?? [])];
	}//end deleteInvalid()

	/**
	 * Resolve the step id and error policy of a call, then build its failure items.
	 *
	 * @param Throwable    $exception The failure.
	 * @param string       $reference The synchronization reference.
	 * @param FlowNodeCall $call      The call that failed.
	 *
	 * @return array One error item.
	 *
	 * @throws FlowNodeException When the policy is `stop`.
	 */
	private function failureFor(Throwable $exception, string $reference, FlowNodeCall $call): array {
		return $this->failureItems(
			exception: $exception,
			reference: $reference,
			stepId: FlowNodeSupport::stepId(config: $call->config, context: $call->context, nodeId: self::NODE_ID),
			onError: FlowNodeSupport::onErrorPolicy(config: $call->config, context: $call->context)
		);
	}//end failureFor()

	/**
	 * Wrap the sweep summary in the single output item.
	 *
	 * @param string $reference     The synchronization reference.
	 * @param int    $deleted       The number of objects deleted.
	 * @param array  $guardInfo     The guard details, when the guard acted.
	 * @param int    $targetIdCount The number of synchronized target ids.
	 * @param bool   $fetchComplete Whether the fetch was complete.
	 *
	 * @return array Exactly one summary item.
	 */
	private function summaryItems(string $reference, int $deleted, array $guardInfo, int $targetIdCount, bool $fetchComplete): array {
		$summary = $this->summary(
			reference: $reference,
			deleted: $deleted,
			guardInfo: $guardInfo,
			targetIdCount: $targetIdCount,
			fetchComplete: $fetchComplete
		);

		return [FlowItems::item(json: [self::OUTPUT_KEY => $summary], fromItemIndex: 0)];
	}//end summaryItems()

	/**
	 * Log a failed sweep and turn it into the error item, or rethrow under `stop`.
	 *
	 * @param Throwable $exception The failure.
	 * @param string    $reference The synchronization reference.
	 * @param string    $stepId    The step id.
	 * @param string    $onError   The error policy.
	 *
	 * @return array One error item.
	 *
	 * @throws FlowNodeException When the policy is `stop`.
	 */
	private function failureItems(Throwable $exception, string $reference, string $stepId, string $onError): array {
		$failure = $this->asNodeFailure(exception: $exception, reference: $reference);

		$this->logger->error(
			'[openconnector.contract-sweep] ' . $failure->getMessage(),
			[
				'file' => __FILE__,
				'line' => __LINE__,
				'step' => $stepId,
				'synchronization' => $reference,
			]
		);

		if ($onError === 'stop') {
			throw $failure;
		}

		return [
			FlowItems::item(
				json: [
					FlowNodeSupport::ERROR_KEY => [
						'step' => $stepId,
						'node' => self::NODE_ID,
						'kind' => 'sweep',
						'message' => $failure->getMessage(),
						'synchronization' => $reference,
					],
				],
				fromItemIndex: 0
			),
		];
	}//end failureItems()

	/**
	 * The summary block the single emitted item carries.
	 *
	 * The guard fields come straight from `deleteInvalidObjects()`'s own
	 * `guardInfo` — surfaced, never re-derived, so the summary can never
	 * disagree with what the service actually decided.
	 *
	 * @param string $reference The authored synchronization reference.
	 * @param int $deleted How many objects the sweep deleted.
	 * @param array $guardInfo The service's guard verdict, when it gave one.
	 * @param int $targetIdCount How many target ids the pass produced.
	 * @param bool $fetchComplete The completeness verdict the sweep ran under.
	 *
	 * @return array<string, mixed> The summary block.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function summary(
		string $reference,
		int $deleted,
		array $guardInfo,
		int $targetIdCount,
		bool $fetchComplete,
	): array {
		return [
			'synchronization' => $reference,
			'swept' => $deleted,
			'guarded' => (bool)($guardInfo['guarded'] ?? false),
			'guardReason' => ($guardInfo['reason'] ?? null),
			'ratio' => ($guardInfo['ratio'] ?? null),
			'threshold' => ($guardInfo['threshold'] ?? null),
			'candidateCount' => ($guardInfo['candidateCount'] ?? null),
			'totalContracts' => ($guardInfo['totalContracts'] ?? null),
			'targetIds' => $targetIdCount,
			'fetchComplete' => $fetchComplete,
		];
	}//end summary()

	/**
	 * Collect the pass's target ids from every item.
	 *
	 * An item without one is skipped, not fatal: a page can legitimately carry
	 * summary-only or errored items, and the guards downstream — not this
	 * loop — decide whether the resulting id list is a plausible basis for
	 * deletion.
	 *
	 * @param array $items The input items.
	 * @param array $config The step's authored configuration.
	 *
	 * @return array<int, string> The deduplicated target ids.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function collectTargetIds(array $items, array $config): array {
		$position = trim((string)($config['targetIdsPosition'] ?? ''));
		if ($position === '') {
			$position = self::DEFAULT_TARGET_IDS_POSITION;
		}

		$targetIds = [];
		foreach ($items as $item) {
			$raw = FlowTemplate::lookup(path: $position, json: (array)($item['json'] ?? []));
			if (is_scalar($raw) === false) {
				continue;
			}

			$targetId = trim((string)$raw);
			if ($targetId !== '') {
				$targetIds[] = $targetId;
			}
		}

		return array_values(array_unique($targetIds));
	}//end collectTargetIds()

	/**
	 * Resolve the pass's completeness verdict, failing CLOSED.
	 *
	 * A literal boolean is taken as authored. A dot-path is read from the
	 * FIRST item — the fetch step reports run-level facts there — and a path
	 * that resolves to nothing reads as false: unknown completeness must not
	 * sweep, and the guarded skip that follows is visible in the summary.
	 * `validateConfig()` has already refused a blank path, so no empty-path
	 * branch exists here; a blank would fall through the lookup to false,
	 * which is the same fail-closed answer.
	 *
	 * @param array $items The input items.
	 * @param array $config The step's authored configuration.
	 *
	 * @return bool Whether the pass may be treated as complete.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function fetchCompleteFrom(array $items, array $config): bool {
		$setting = ($config['fetchComplete'] ?? true);
		if (is_bool($setting) === true) {
			return $setting;
		}

		$path = trim((string)$setting);
		$first = (array)(($items[array_key_first($items)] ?? [])['json'] ?? []);

		return (bool)FlowTemplate::lookup(path: $path, json: $first);
	}//end fetchCompleteFrom()

	/**
	 * Normalise any failure into a raised node failure.
	 *
	 * @param Throwable $exception The underlying failure.
	 * @param string $reference The authored synchronization reference.
	 *
	 * @return FlowNodeException The node failure to raise or record.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function asNodeFailure(Throwable $exception, string $reference): FlowNodeException {
		if ($exception instanceof FlowNodeException) {
			return $exception;
		}

		return new FlowNodeException(
			message: $this->l10n->t(
				'The stale-object sweep for synchronization "%1$s" failed: %2$s',
				[$reference, $exception->getMessage()]
			),
			details: ['kind' => 'sweep', 'synchronization' => $reference],
			previous: $exception
		);
	}//end asNodeFailure()
}//end class
