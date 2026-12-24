<?php

/**
 * Integriq Contract Commit flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `openconnector.contract-commit` — the "[Save contract]" step of the
 * decomposed synchronization flow: AFTER the page's objects are written, the
 * decisions the `openconnector.contract` step stamped are upserted as
 * synchronization contracts in ONE bulk call.
 *
 * WHY COMMIT IS ITS OWN STEP, AFTER THE WRITE
 * -------------------------------------------
 * A contract records that source object X lives at target A. Writing it before
 * A exists records a mapping to nothing; writing it per object multiplies the
 * page's database round-trips. So this step runs after the bulk object write,
 * reads each item's decision block plus the written object's uuid, and hands
 * the whole page to `SynchronizationContractService::persistBulk()` — one
 * upsert per page, which is the same round-trip budget the design gives the
 * lookup and the save.
 *
 * WHY `skip` AND `invalid` PASS THROUGH UNTOUCHED
 * -----------------------------------------------
 * A skipped item's contract is already correct — the hash compare proved it —
 * and an invalid item has no origin id to contract. Re-upserting either would
 * turn "zero writes for an unchanged page" into a write per item, which is the
 * property the contract step exists to protect.
 *
 * WHY `targetHashPosition` EXISTS, AND WHY IT NAMES THE *MAPPED* OBJECT
 * ---------------------------------------------------------------------
 * `ContractMatchNode::isUnchanged()` only decides `skip` for a contract that
 * carries an origin hash, a `targetId` AND a `targetHash`. Until this key
 * existed nothing in this pipeline ever wrote a `targetHash`, so that predicate
 * could not hold for a contract this engine produced: `skip` was structurally
 * unreachable and every re-run rewrote every object.
 *
 * The path must name the MAPPED object — the mapping's own output — and never
 * the WRITTEN one. A written object carries server-assigned `@self` fields
 * including `updated`, so hashing it would yield a fresh hash on every pass and
 * never skip: the same defect in a new costume.
 *
 * The recipe is `md5(serialize(...))` over the value AS IT STANDS, without the
 * recursive key sort `originHash` applies. That asymmetry is deliberate and
 * copied from the legacy engine (`SynchronizationService::updateTarget()` and
 * `updateTargetTable()`), so a contract written by either engine compares equal
 * to one written by the other.
 *
 * WHY AN UPDATE WITHOUT A CONTRACT UUID IS A FAILURE
 * --------------------------------------------------
 * An `update` decision names the contract it updates. Committing one without
 * that uuid would CREATE a second contract for the same origin — the exact
 * duplicate-per-rerun defect the engine's history warns about — so it follows
 * the step's `onError` policy instead. `dead_letter` is treated like
 * `continue` here (the item carries explicit `__error` state); the dead-letter
 * capture itself is engine-side wiring.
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

use DateTime;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Service\Flow\FlowItems;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\ICallFlowNode;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigForm;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigKeys;
use OCA\OpenRegister\Service\Flow\IFlowNodeLogActions;
use OCA\OpenRegister\Service\Flow\IFlowWriteSimulation;
use OCP\IL10N;
use OCP\IURLGenerator;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;
use UnexpectedValueException;

/**
 * Bulk-upserts the page's synchronization contracts after the write step.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/tasks.md#1-engine-steps-each-a-thin-adapter-over-a-kept-service
 */
class ContractCommitNode implements
	ICallFlowNode,
	IFlowNodeConfigKeys,
	IFlowNodeConfigForm,
	IFlowNodeLogActions,
	ContractCommitNodeInterface,
	IFlowWriteSimulation
{
	use FlowNodePaletteDefaults;

	/**
	 * Palette icon: app and image path.
	 */
	private const PALETTE_ICON = ['integriq', 'flow-synchronization-run.svg'];

	use SynchronizationLogActions;

	/**
	 * The dot-path an unset `contractPosition` reads the decision block from.
	 *
	 * Matches the `openconnector.contract` node's default output key, so the
	 * two steps compose without configuration.
	 *
	 * @var string
	 */
	private const DEFAULT_CONTRACT_POSITION = 'contract';

	/**
	 * The dot-path an unset `targetIdPosition` reads the written uuid from.
	 *
	 * After a bulk object write the written object carries its uuid at the top
	 * of the item's record.
	 *
	 * @var string
	 */
	private const DEFAULT_TARGET_ID_POSITION = 'uuid';

	/**
	 * The decision outcomes this step commits.
	 *
	 * @var array<int, string>
	 */
	private const COMMITTABLE_OUTCOMES = [
		'create',
		'update',
	];

	/**
	 * Commits the page's contracts: in bulk, else one by one.
	 *
	 * @var ContractPageWriter
	 */
	private ContractPageWriter $pageWriter;

	/**
	 * Builds the error and the note and field hashes a contract records.
	 *
	 * @var ContractRecordFields
	 */
	private readonly ContractRecordFields $recordFields;

	/**
	 * Constructor.
	 *
	 * @param SynchronizationContractServiceInterface $synchronizationContractService The contract store.
	 * @param FlowOwner $flowOwner Fail-closed run-owner resolution.
	 * @param IL10N $l10n Translations.
	 * @param IURLGenerator $urlGenerator For the palette icon.
	 * @param LoggerInterface $logger Run diagnostics.
	 */
	public function __construct(
		private readonly SynchronizationContractServiceInterface $synchronizationContractService,
		private readonly FlowOwner $flowOwner,
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
		private readonly LoggerInterface $logger,
	) {
		$this->pageWriter = new ContractPageWriter(contracts: $synchronizationContractService, l10n: $l10n, logger: $logger);
		$this->recordFields = new ContractRecordFields(l10n: $l10n);

	}//end __construct()

	/**
	 * Palette name.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Save contract');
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
			'Upsert the page\'s synchronization contracts in one bulk call, after the objects are written.'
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
			'contractPosition',
			'targetIdPosition',
			'targetHashPosition',
			'notePosition',
			'fieldHashesPosition',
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
				'help' => $this->l10n->t('The synchronization the committed contracts belong to.'),
				'required' => true,
				'optionsFrom' => '/apps/openregister/api/objects/integriq/synchronization',
			],
			...$this->pathFields(),
			$this->targetHashField(),
			$this->noteField(),
			$this->fieldHashesField(),
			FlowNodeSupport::onErrorField(l10n: $this->l10n),
		];
	}//end configForm()

	/**
	 * The dot-path fields that locate the decision block and the written object's id.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 */
	private function pathFields(): array {
		return [
			[
				'key' => 'contractPosition',
				'label' => $this->l10n->t('Decision path'),
				'type' => 'text',
				'help' => $this->l10n->t(
					'Dot-path to the decision block the contract step wrote. Defaults to "contract".'
				),
			],
			[
				'key' => 'targetIdPosition',
				'label' => $this->l10n->t('Target id path'),
				'type' => 'text',
				'help' => $this->l10n->t(
					'Dot-path to the written object\'s uuid on each item. Defaults to "uuid".'
				),
			],
		];
	}//end pathFields()

	/**
	 * The dot-path field of the remark about the write.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function noteField(): array {
		return [
			'key' => 'notePosition',
			'label' => $this->l10n->t('Note path'),
			'type' => 'text',
			'help' => $this->l10n->t(
				'Dot-path to a remark about the write on each item, stored on the contract as "note" '
				. '(for example that the target kept its own identifier). Defaults to the decision\'s "note".'
			),
		];
	}//end noteField()

	/**
	 * The dot-path field of the mapped object whose hash is stored on the contract.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function targetHashField(): array {
		return [
			'key' => 'targetHashPosition',
			'label' => $this->l10n->t('Target hash path'),
			'type' => 'text',
			'help' => $this->l10n->t(
				'Dot-path to the MAPPED object on each item — the mapping\'s output, not the written '
				. 'object. Its hash is stored on the contract as "targetHash", which is what lets a '
				. 'later run decide "skip" for an unchanged object instead of rewriting it. Leave empty '
				. 'to store no target hash, in which case every run rewrites every object. Never point '
				. 'it at the written object: that carries a server-assigned "@self.updated", so its '
				. 'hash changes on every pass and nothing is ever skipped.'
			),
		];
	}//end targetHashField()

	/**
	 * The dot-path field of the per-field hashes stored on the contract.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function fieldHashesField(): array {
		return [
			'key' => 'fieldHashesPosition',
			'label' => $this->l10n->t('Field hashes path'),
			'type' => 'text',
			'help' => $this->l10n->t(
				'Dot-path to the per-field hashes on each item, stored on the contract as "fieldHashes", '
				. 'the base of a three-way field merge. Defaults to "_merge.fieldHashes" (the contract-merge step\'s '
				. 'result), then the decision\'s "fieldHashes".'
			),
		];
	}//end fieldHashesField()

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

		$optionalKeys  = ['contractPosition', 'targetIdPosition', 'targetHashPosition', 'notePosition', 'fieldHashesPosition'];
		$optionalPaths = array_intersect_key($config, array_flip($optionalKeys));
		FlowConfigPaths::assertOptionalPaths(paths: $optionalPaths, l10n: $this->l10n);

		FlowNodeSupport::assertOnError(config: $config, l10n: $this->l10n);

	}//end validateConfig()

	/**
	 * Commit the page's contracts in one bulk upsert.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items, one per input item, in input order.
	 *
	 * @throws FlowNodeException On an unattributed run, an uncommittable update
	 *                           under `onError: stop`, or a failed bulk upsert.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function execute(FlowNodeCall $call): array {
		if ($call->items === []) {
			return [];
		}

		$this->validateConfig(config: $call->config);

		$owner = $this->flowOwner->resolve(context: $call->context, nodeId: self::NODE_ID);

		return $this->flowOwner->runAs(user: $owner, callback: function () use ($call) { return $this->commitPage(call: $call); });

	}//end execute()

	/**
	 * A dry run plans the page's contracts like a run and commits none of them.
	 *
	 * Each committable item gets its decision stamped `committed: false` with the
	 * contract uuid it would have had, and the step reports what it would commit.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the dry run's context.
	 *
	 * @return array The output items, one per input item, in input order.
	 *
	 * @throws FlowNodeException When a payload cannot be built under `onError: stop`.
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-dry-run-performs-the-reading-steps-and-simulates-the-writing-steps-req-fng-003
	 */
	#[Override]
	public function simulate(FlowNodeCall $call): array {
		$this->validateConfig(config: $call->config);
		$writer = $this->pageWriter;
		$this->pageWriter = $writer->withholding();
		try {
			return $this->commitPage(call: $call);
		} finally {
			$this->pageWriter = $writer;
		}
	}//end simulate()

	/**
	 * Build every committable payload, persist ONCE, then stamp the items.
	 *
	 * An empty batch — a page of skips — makes no service call at all: the
	 * items pass through and the run's write count stays zero.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items.
	 *
	 * @throws FlowNodeException When a payload cannot be built under `stop`,
	 *                           or when the bulk upsert itself fails.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function commitPage(FlowNodeCall $call): array {
		$settings = $this->pageSettings(call: $call);
		$indexed = array_values($call->items);
		$built = $this->buildPlans(indexed: $indexed, settings: $settings);

		$plans = $this->persistPage(
			payloads: $built['payloads'],
			plans: $built['plans'],
			onError: $settings['onError'],
			stepId: $settings['stepId'],
			reference: $settings['reference']
		);

		$out = $this->stampItems(
			indexed: $indexed,
			plans: $plans,
			contractPosition: $settings['contractPosition'],
			stepId: $settings['stepId'],
			reference: $settings['reference']
		);

		// Written after the output is fully constructed, not right after the
		// persist itself, matching OpenRegister's ObjectWriteNode convention
		// (and ContractSweepNode's own report call): a report describes a
		// COMPLETED node execution.
		FlowNodeSupport::report(
			context: $call->context,
			key: 'commit',
			report: ($this->commitCounts(plans: $plans) + ['errorsRecorded' => $built['errorsRecorded']] + $this->pageWriter->reportExtras())
		);

		return $out;
	}//end commitPage()

	/**
	 * Resolve the settings of one page commit from the step configuration.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The settings: reference, contractPosition, targetIdPosition, targetHashPosition,
	 *               notePosition, fieldHashesPosition, onError, stepId, now.
	 */
	private function pageSettings(FlowNodeCall $call): array {
		$config = $call->config;

		return [
			'reference' => trim((string)$config['synchronization']),
			'contractPosition' => FlowConfigPaths::pathOrDefault(value: ($config['contractPosition'] ?? null), default: self::DEFAULT_CONTRACT_POSITION),
			'targetIdPosition' => FlowConfigPaths::pathOrDefault(value: ($config['targetIdPosition'] ?? null), default: self::DEFAULT_TARGET_ID_POSITION),
			'targetHashPosition' => trim((string)($config['targetHashPosition'] ?? '')),
			'notePosition' => trim((string)($config['notePosition'] ?? '')),
			'fieldHashesPosition' => trim((string)($config['fieldHashesPosition'] ?? '')),
			'onError' => FlowNodeSupport::onErrorPolicy(config: $config, context: $call->context),
			'stepId' => FlowNodeSupport::stepId(config: $config, context: $call->context, nodeId: self::NODE_ID),
			'now' => (new DateTime())->format(DateTime::ATOM),
		];
	}//end pageSettings()

	/**
	 * PASS 1 of a page commit: build the payloads and the per-item plans.
	 *
	 * @param array $indexed The page's items, re-indexed.
	 * @param array $settings The page settings: reference, contractPosition, targetIdPosition, targetHashPosition,
	 *                        notePosition, fieldHashesPosition, onError, stepId, now.
	 *
	 * @return array{payloads: array, plans: array, errorsRecorded: int} The payloads, the plans per item index
	 *                                                                    and how many upstream failures were recorded.
	 *
	 * @throws FlowNodeException When a payload cannot be built and the policy is `stop`.
	 */
	private function buildPlans(array $indexed, array $settings): array {
		// Nothing is persisted until the whole page has been read, so the
		// upsert stays ONE call.
		$payloads = [];
		$plans = [];
		$errorsRecorded = 0;
		foreach ($indexed as $index => $item) {
			$step = $this->planItem(index: $index, item: $item, settings: $settings);
			$plans[$index] = $step['plan'];
			$payloads = array_merge($payloads, $step['payloads']);
			$errorsRecorded += $step['errors'];
		}//end foreach

		return ['payloads' => $payloads, 'plans' => $plans, 'errorsRecorded' => $errorsRecorded];
	}//end buildPlans()

	/**
	 * Plan one item of a page: its payloads, its plan entry and whether an upstream failure was recorded.
	 *
	 * @param int   $index    The item's index in the page.
	 * @param array $item     The item.
	 * @param array $settings The page settings (see buildPlans()).
	 *
	 * @return array{plan: string|FlowNodeException|null, payloads: array, errors: int} The plan entry,
	 *                                                                                  the payloads and the error count.
	 *
	 * @throws FlowNodeException When a payload cannot be built and the policy is `stop`.
	 */
	private function planItem(int $index, array $item, array $settings): array {
		$json = (array)($item['json'] ?? []);
		$decision = FlowTemplate::lookup(path: $settings['contractPosition'], json: $json);
		// A scalar or missing decision casts to an array without `outcome`.
		$outcome = (string)(((array)$decision)['outcome'] ?? '');

		// An item an earlier step failed on (the write, under onError `continue`)
		// was never written: committing would record a hash for an object that
		// does not exist. Its contract stays claimed, so the next run retries it
		// under the same target id, and `lastError` lists it in `{{ retryOriginIds }}`.
		if ($this->isCommittable(outcome: $outcome, json: $json) === false) {
			// `skip`, `invalid`, no decision, or failed upstream: pass through.
			$errorPayload = $this->recordFields->errorPayload(decision: (array)$decision, json: $json, outcome: $outcome, settings: $settings);

			if ($errorPayload === null) {
				return ['plan' => null, 'payloads' => [], 'errors' => 0];
			}

			return ['plan' => null, 'payloads' => [$errorPayload], 'errors' => 1];
		}

		try {
			$payload = $this->contractPayload(decision: $decision, json: $json, outcome: $outcome, settings: $settings);
		} catch (FlowNodeException $failure) {
			$this->logBuildFailure(failure: $failure, stepId: $settings['stepId'], reference: $settings['reference'], index: $index);

			// `dead_letter` is treated like `continue` here; the capture is
			// engine-side wiring (see class docblock).
			if ($settings['onError'] === 'stop') {
				throw $failure;
			}

			return ['plan' => $failure, 'payloads' => [], 'errors' => 0];
		}//end try

		$extras = $this->recordFields->extras(decision: (array)$decision, json: $json, settings: $settings);

		return ['plan' => (string)$payload['uuid'], 'payloads' => [$payload + $extras], 'errors' => 0];
	}//end planItem()

	/**
	 * Whether an item's decision is one to commit and the item did not fail upstream.
	 *
	 * @param string $outcome The decision outcome.
	 * @param array $json The item's json.
	 *
	 * @return bool True when the item is committed.
	 */
	private function isCommittable(string $outcome, array $json): bool {
		if (in_array($outcome, self::COMMITTABLE_OUTCOMES, true) === false) {
			return false;
		}

		return isset($json[FlowNodeSupport::ERROR_KEY]) === false && array_key_exists(FlowNodeSupport::REJECTED_KEY, $json) === false;
	}//end isCommittable()

	/**
	 * Log a contract that could not be built or committed, with its step and item.
	 *
	 * @param FlowNodeException $failure   Why the contract was not committed.
	 * @param string            $stepId    The step id.
	 * @param string            $reference The authored synchronization reference.
	 * @param int|string        $index     The item's position on the page.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
	 */
	private function logBuildFailure(FlowNodeException $failure, string $stepId, string $reference, int|string $index): void {
		$this->logger->error(
			'[openconnector.contract-commit] ' . $failure->getMessage(),
			[
				'file' => __FILE__,
				'line' => __LINE__,
				'step' => $stepId,
				'synchronization' => $reference,
				'item' => $index,
			]
		);
	}//end logBuildFailure()

	/**
	 * Tally what a page's plans decided: committed, skipped, or failed to build.
	 *
	 * `$plans[$index]` is the committed uuid (string) on success, null for a
	 * `skip`/`invalid` decision that was never committable, or the caught
	 * {@see FlowNodeException} for a payload that could not be built under
	 * `continue`/`dead_letter` (see commitPage()'s onError handling).
	 *
	 * `skipped` is ONE bucket for all three of commitPage()'s non-committable,
	 * non-error cases: a deliberate `skip` outcome, an `invalid` outcome, and
	 * no decision at all. This is intentional, not an oversight: the report's
	 * job is "committed vs. not", and an operator chasing a genuine data
	 * problem already has the per-item `json.contract` state (and the source
	 * item itself) to tell an `invalid` item apart from a plain `skip`. Giving
	 * `invalid` its own count would mean every consumer of this report shape
	 * now has to handle a fourth key.
	 *
	 * @param array<int, string|FlowNodeException|null> $plans Per-item outcome, same order as the input.
	 *
	 * @return array{committed: int, skipped: int, failed: int} The counts.
	 */
	private function commitCounts(array $plans): array {
		$committed = 0;
		$skipped = 0;
		$failed = 0;
		foreach ($plans as $plan) {
			if ($plan instanceof FlowNodeException) {
				$failed++;
				continue;
			}

			if ($plan === null) {
				$skipped++;
				continue;
			}

			$committed++;
		}

		return ['committed' => $committed, 'skipped' => $skipped, 'failed' => $failed];
	}//end commitCounts()

	/**
	 * Build one contract payload from an item's decision block.
	 *
	 * `persistBulk()` sets the OpenRegister row id from the uuid itself, so
	 * the uuid is the whole identity: a fresh v4 for `create` (the same
	 * generator `SynchronizationService` uses), the decision's own
	 * `contractUuid` for `update`.
	 *
	 * @param array $decision The decision block the contract step wrote.
	 * @param array $json The item's record.
	 * @param string $outcome The decision outcome (`create` or `update`).
	 * @param array $settings The step's settings: `reference` (the authored synchronization
	 *                        reference), `targetIdPosition` (dot-path to the written object's
	 *                        uuid), `targetHashPosition` (dot-path to the mapped object, or
	 *                        empty to store no target hash) and `now` (the commit timestamp).
	 *
	 * @return array<string, mixed> The contract payload.
	 *
	 * @throws FlowNodeException When an `update` decision names no contract uuid.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function contractPayload(array $decision, array $json, string $outcome, array $settings): array {
		$now = $settings['now'];
		[$uuid, $action] = $this->contractIdentity(decision: $decision, outcome: $outcome);
		$targetId = $this->writtenTargetId(decision: $decision, json: $json, targetIdPosition: $settings['targetIdPosition']);

		$payload = [
			'uuid' => $uuid,
			'synchronizationId' => $settings['reference'],
			'originId' => ($decision['originId'] ?? null),
			'originHash' => ($decision['originHash'] ?? null),
			'targetId' => $this->nullIfEmpty(value: $targetId),
			'targetLastAction' => $action,
			'sourceLastChecked' => $now,
			'sourceLastSynced' => $now,
			'targetLastSynced' => $now,
		];

		$targetHash = $this->targetHash(json: $json, targetHashPosition: $settings['targetHashPosition']);
		if ($targetHash !== null) {
			$payload['targetHash'] = $targetHash;
		}

		return $payload;
	}//end contractPayload()

	/**
	 * Resolve the contract uuid and the last action a decision commits under.
	 *
	 * A `create` carries the contract the match step claimed before the write;
	 * only a decision from before claims existed carries none and gets a fresh uuid.
	 *
	 * @param array  $decision The decision block the contract step wrote.
	 * @param string $outcome  The decision outcome (`create` or `update`).
	 *
	 * @return array{0: string, 1: string} The contract uuid and the target's last action.
	 *
	 * @throws FlowNodeException When an `update` decision names no contract uuid.
	 */
	private function contractIdentity(array $decision, string $outcome): array {
		$uuid = trim((string)($decision['contractUuid'] ?? ''));

		if ($outcome !== 'update') {
			if ($uuid === '') {
				$uuid = (string)Uuid::v4();
			}

			return [$uuid, 'created'];
		}

		if ($uuid === '') {
			throw new FlowNodeException(
				message: $this->l10n->t(
					'An "update" decision carries no contract uuid; committing it would create a duplicate '
					. 'contract for origin "%1$s" instead of updating the existing one.',
					[(string)($decision['originId'] ?? '')]
				),
				details: [
					'kind' => 'contract',
					'outcome' => $outcome,
					'originId' => ($decision['originId'] ?? null),
				]
			);
		}

		return [$uuid, 'updated'];
	}//end contractIdentity()

	/**
	 * The target id the object was actually WRITTEN under, else the decision's planned one.
	 *
	 * The written uuid wins: on an OpenRegister that still picks a random uuid,
	 * recording the planned one would point the contract at an object that does
	 * not exist, and every next run would create one.
	 *
	 * @param array  $decision         The decision block.
	 * @param array  $json             The item's record.
	 * @param string $targetIdPosition Dot-path to the written object's uuid.
	 *
	 * @return string The target id, empty when neither source names one.
	 */
	private function writtenTargetId(array $decision, array $json, string $targetIdPosition): string {
		$raw = FlowTemplate::lookup(path: $targetIdPosition, json: $json);
		if (is_scalar($raw) === true && trim((string)$raw) !== '') {
			return trim((string)$raw);
		}

		return trim((string)($decision['targetId'] ?? ''));
	}//end writtenTargetId()

	/**
	 * Hash the mapped object the authored path names, the legacy engine's way.
	 *
	 * Returns null — leaving the key off the payload entirely rather than
	 * storing an empty one — when no path is authored, or when the path does
	 * not resolve to an array. A hash of `null` would be a constant that every
	 * item shares, which is worse than no hash at all: it would make the match
	 * step skip objects it has never seen agree.
	 *
	 * The value is hashed AS IT STANDS. `originHash` recursively key-sorts
	 * first; this deliberately does not, because
	 * `SynchronizationService::updateTarget()` does not either, and a contract
	 * must compare equal whichever engine wrote it.
	 *
	 * @param array $json The item's record.
	 * @param string $targetHashPosition Dot-path to the mapped object, or empty.
	 *
	 * @return string|null The target hash, or null when there is none to store.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function targetHash(array $json, string $targetHashPosition): ?string {
		if ($targetHashPosition === '') {
			return null;
		}

		$mapped = FlowTemplate::lookup(path: $targetHashPosition, json: $json);
		if (is_array($mapped) === false) {
			return null;
		}

		return md5(serialize($mapped));
	}//end targetHash()

	/**
	 * Persist the page's payloads in ONE bulk call; on failure, one by one.
	 *
	 * A failed bulk call used to fail the whole run. The objects were already
	 * written by then and their contracts are claimed with the target uuid, so
	 * nothing is duplicated by retrying per contract. Each contract that still
	 * fails replaces its item's plan with the reason, and the rest of the page
	 * commits; under `onError: stop` the first such failure is raised.
	 *
	 * @param array<int, array>                         $payloads  The contract payloads.
	 * @param array<int, string|FlowNodeException|null> $plans     Per item: the contract uuid, a failure, or null.
	 * @param string                                    $onError   The step's onError policy.
	 * @param string                                    $stepId    The step id, for the log.
	 * @param string                                    $reference The authored synchronization reference.
	 *
	 * @return array<int, string|FlowNodeException|null> The plans.
	 *
	 * @throws FlowNodeException Under `onError: stop`, the first contract that was not committed.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
	 */
	private function persistPage(array $payloads, array $plans, string $onError, string $stepId, string $reference): array {
		$failed = $this->pageWriter->persist(payloads: $payloads, reference: $reference);

		// The items whose committed contract is among the failed ones.
		$failedPlans = array_intersect(array_filter($plans, 'is_string'), array_map('strval', array_keys($failed)));
		foreach ($failedPlans as $index => $uuid) {
			$failure = $failed[$uuid];
			$this->logBuildFailure(failure: $failure, stepId: $stepId, reference: $reference, index: $index);
			if ($onError === 'stop') {
				throw $failure;
			}

			$plans[$index] = $failure;
		}

		return $plans;
	}//end persistPage()

	/**
	 * Build the output items, stamping each committed decision block.
	 *
	 * @param array $indexed The input items, re-indexed from zero.
	 * @param array<int, string|FlowNodeException|null> $plans Per item: the
	 *                                                         committed contract uuid, the failure to record, or null for a
	 *                                                         pass-through.
	 * @param string $contractPosition Dot-path to the decision block.
	 * @param string $stepId The step id, for item-borne error state.
	 * @param string $reference The authored synchronization reference.
	 *
	 * @return array The output items.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function stampItems(
		array $indexed,
		array $plans,
		string $contractPosition,
		string $stepId,
		string $reference,
	): array {
		$outputList = [];
		foreach ($indexed as $index => $item) {
			$json = $this->stampJson(
				json: (array)($item['json'] ?? []),
				plan: ($plans[$index] ?? null),
				contractPosition: $contractPosition,
				stepId: $stepId,
				reference: $reference
			);

			$outputList[] = FlowItems::item(
				json: $json,
				binary: (array)($item['binary'] ?? []),
				fromItemIndex: $index
			);
		}//end foreach

		return $outputList;
	}//end stampItems()

	/**
	 * Stamp one item's json: the committed decision block, or the item-borne error.
	 *
	 * @param array                          $json             The item's json.
	 * @param string|FlowNodeException|null  $plan             The committed contract uuid, the failure, or null.
	 * @param string                         $contractPosition Dot-path to the decision block.
	 * @param string                         $stepId           The step id, for item-borne error state.
	 * @param string                         $reference        The authored synchronization reference.
	 *
	 * @return array The stamped json.
	 */
	private function stampJson(array $json, string|FlowNodeException|null $plan, string $contractPosition, string $stepId, string $reference): array {
		if (is_string($plan) === true) {
			$decision = (array)FlowTemplate::lookup(path: $contractPosition, json: $json);
			$decision['committed'] = $this->pageWriter->commits();
			$decision['contractUuid'] = $plan;

			return FlowTemplate::write(json: $json, path: $contractPosition, value: $decision);
		}

		if ($plan instanceof FlowNodeException) {
			$json[FlowNodeSupport::ERROR_KEY] = [
				'step' => $stepId,
				'node' => self::NODE_ID,
				'kind' => 'contract',
				'message' => $plan->getMessage(),
				'synchronization' => $reference,
			];
		}

		return $json;
	}//end stampJson()

	/**
	 * Null for an empty string, the value otherwise.
	 *
	 * @param string $value The value.
	 *
	 * @return string|null The value, or null when empty.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function nullIfEmpty(string $value): ?string {
		if ($value === '') {
			return null;
		}

		return $value;
	}//end nullIfEmpty()

}//end class
