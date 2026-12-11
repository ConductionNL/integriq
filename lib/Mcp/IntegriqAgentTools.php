<?php

/**
 * The six curated agent tools: run, test and triage, never configure.
 *
 * Every tool executes configuration an administrator made, once, and leaves
 * the control plane as it was (design Decision 1 and 2). Each one runs the
 * ADR-023 action check as the user the agent acts for before anything else
 * (Decision 5). Run, replay and discard are two-phase: the first call stages
 * the batch and runs nothing; the second runs it only on a verdict from Hermiq
 * that a person other than the agent approved exactly that batch (Decision 4,
 * DECISIONS row 31). Every call, including a refused one, leaves one
 * `agent_action` record naming the agent and the user (Decision 8).
 *
 * @category Mcp
 * @package  OCA\Integriq\Mcp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-105--exactly-six-curated-tools-must-exist-each-an-action-over-existing-configuration-or-a-payload-free-read-with-honest-scope-and-reach
 */

declare(strict_types=1);

namespace OCA\Integriq\Mcp;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\Integriq\Service\AgentTools\AgentActionStoreInterface;
use OCA\Integriq\Service\AgentTools\AgentBatchGateInterface;
use OCA\Integriq\Service\AgentTools\DeadLetterProjectionInterface;
use OCA\Integriq\Service\EventServiceInterface;
use OCA\Integriq\Service\SourceTestServiceInterface;
use OCA\Integriq\Service\SyncItemDeadLetterServiceInterface;
use OCA\Integriq\Service\SynchronizationServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Mcp\Attribute\McpTool;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\IUser;
use OCP\IUserSession;
use Throwable;

/**
 * Scanned by OpenRegister through IntegriqScannableServices.
 *
 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-105--exactly-six-curated-tools-must-exist-each-an-action-over-existing-configuration-or-a-payload-free-read-with-honest-scope-and-reach
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) One delegate per existing service path is the point (REQ-MCP-106).
 * @SuppressWarnings(PHPMD.ExcessiveParameterList) Same reason: the constructor lists those delegates.
 */
class IntegriqAgentTools {

	/**
	 * Reach per tool, in Hermiq's ToolReachResolver vocabulary. OpenRegister's
	 * McpTool attribute has no reach field yet, so it is declared here and in
	 * each description.
	 */
	public const REACH = [
		'runSynchronization'  => 'external',
		'testSynchronization' => 'external',
		'testSource'          => 'external',
		'replayDeadLetters'   => 'external',
		'discardDeadLetters'  => 'instance',
		'listDeadLetters'     => 'instance',
	];

	/**
	 * The ADR-023 action each tool checks. listDeadLetters has none: it is a
	 * read under the user's own register rights, like the derived reads.
	 */
	public const ACTIONS = [
		'runSynchronization'  => 'synchronization.run',
		'testSynchronization' => 'synchronization.test',
		'testSource'          => 'source.test',
		'replayDeadLetters'   => 'sync-dead-letter.replay',
		'discardDeadLetters'  => 'sync-dead-letter.discard',
	];

	/**
	 * The most ids one batch may carry.
	 */
	public const BATCH_CAP = 100;

	/**
	 * The schema each target kind lives in.
	 */
	private const STORE_SCHEMAS = [
		'synchronization' => 'synchronization',
		'sync'            => 'sync_item_dead_letter',
		'event'           => 'event_message',
	];

	/**
	 * The agent name recorded when the caller names none.
	 */
	public const UNIDENTIFIED = 'unidentified';

	/**
	 * Build the tools.
	 *
	 * @param IUserSession              $userSession     The user the agent acts for.
	 * @param ActionAuthServiceInterface         $actionAuth      The ADR-023 matrix.
	 * @param OrObjectService           $objectService   Reads synchronizations, sources, dead letters.
	 * @param SynchronizationServiceInterface    $synchronization The run and test path.
	 * @param SourceTestServiceInterface         $sourceTest      The source test path.
	 * @param SyncItemDeadLetterServiceInterface $syncDeadLetters The audited sync replay and discard.
	 * @param EventServiceInterface              $events          The audited event replay and discard.
	 * @param AgentActionStoreInterface          $store           Invocation records.
	 * @param AgentBatchGateInterface            $gate            Stages and admits gated batches.
	 * @param DeadLetterProjectionInterface      $projection      The payload-free dead-letter row.
	 */
	public function __construct(
		private readonly IUserSession $userSession,
		private readonly ActionAuthServiceInterface $actionAuth,
		private readonly OrObjectService $objectService,
		private readonly SynchronizationServiceInterface $synchronization,
		private readonly SourceTestServiceInterface $sourceTest,
		private readonly SyncItemDeadLetterServiceInterface $syncDeadLetters,
		private readonly EventServiceInterface $events,
		private readonly AgentActionStoreInterface $store,
		private readonly AgentBatchGateInterface $gate,
		private readonly DeadLetterProjectionInterface $projection,
	) {
	}//end __construct()

	/**
	 * Run a synchronization once, after a person approved it in Hermiq.
	 *
	 * @param string      $synchronizationId The synchronization to run.
	 * @param string|null $agentId           The acting agent, as Hermiq passes it.
	 * @param string|null $proposalId        Phase 2: the staged batch.
	 * @param string|null $approvalId        Phase 2: the Hermiq approval.
	 * @param bool|null   $forceDeletion     Never accepted; named only to refuse it.
	 *
	 * @return array<string,mixed> The staged batch, or the run's counts.
	 *
	 * @throws InvalidArgumentException When forceDeletion is passed or the id is bad.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-107--run-replay-and-discard-must-be-two-phase-with-a-server-verified-human-approval-bound-to-the-batch
	 */
	#[McpTool(
		name: 'runSynchronization',
		description: 'Run one synchronization once, with its safety guards. Needs approval: the first call '
			. 'stages the run and nothing runs; a person approves it in Hermiq; the second call with '
			. 'proposalId and approvalId runs it. Reach: external. forceDeletion is not available.',
		readOnlyHint: false,
		destructiveHint: false,
		idempotentHint: false,
		scope: 'update'
	)]
	public function runSynchronization(
		string $synchronizationId,
		?string $agentId=null,
		?string $proposalId=null,
		?string $approvalId=null,
		?bool $forceDeletion=null
	): array {
		$this->refuseForceDeletion(forceDeletion: $forceDeletion);

		$batch = new AgentToolBatch(tool: 'runSynchronization', store: 'synchronization');
		$batch->ids = [$synchronizationId];
		$batch->agentId = $agentId;

		return $this->twoPhase(batch: $batch, approval: new BatchApproval(proposalId: $proposalId, approvalId: $approvalId));
	}//end runSynchronization()

	/**
	 * Refuse the deletion guard override: it stays a human act in the app.
	 *
	 * @param bool|null $forceDeletion The override, as the agent passed it.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the agent passed it at all.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-107--run-replay-and-discard-must-be-two-phase-with-a-server-verified-human-approval-bound-to-the-batch
	 */
	private function refuseForceDeletion(?bool $forceDeletion): void {
		if ($forceDeletion !== null) {
			throw new InvalidArgumentException('forceDeletion is not available to agents; the deletion guard override stays a human act in the app.');
		}
	}//end refuseForceDeletion()

	/**
	 * Replay a batch of dead letters, after a person approved the batch in Hermiq.
	 *
	 * @param array<int,string> $ids        The dead letter ids, never their content.
	 * @param string            $store      `sync` or `event`.
	 * @param string|null       $agentId    The acting agent, as Hermiq passes it.
	 * @param string|null       $proposalId Phase 2: the staged batch.
	 * @param string|null       $approvalId Phase 2: the Hermiq approval.
	 *
	 * @return array<string,mixed> The staged batch, or one outcome per id.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-107--run-replay-and-discard-must-be-two-phase-with-a-server-verified-human-approval-bound-to-the-batch
	 */
	#[McpTool(
		name: 'replayDeadLetters',
		description: 'Replay a batch of dead letters by id through the audited replay path. Needs approval: the '
			. 'first call stages the batch and nothing runs; a person reviews the payloads in the Dead '
			. 'letters page and approves the batch in Hermiq; the second call with proposalId and '
			. 'approvalId replays it. Reach: external.',
		readOnlyHint: false,
		destructiveHint: false,
		idempotentHint: false,
		scope: 'update'
	)]
	public function replayDeadLetters(
		array $ids,
		string $store='sync',
		?string $agentId=null,
		?string $proposalId=null,
		?string $approvalId=null
	): array {
		$batch = new AgentToolBatch(tool: 'replayDeadLetters', store: $this->deadLetterStore(store: $store));
		$batch->ids = $ids;
		$batch->agentId = $agentId;

		return $this->twoPhase(batch: $batch, approval: new BatchApproval(proposalId: $proposalId, approvalId: $approvalId));
	}//end replayDeadLetters()

	/**
	 * Discard a batch of dead letters for good, after a person approved the batch in Hermiq.
	 *
	 * @param array<int,string> $ids        The dead letter ids.
	 * @param string            $store      `sync` or `event`.
	 * @param string|null       $agentId    The acting agent, as Hermiq passes it.
	 * @param string|null       $proposalId Phase 2: the staged batch.
	 * @param string|null       $approvalId Phase 2: the Hermiq approval.
	 *
	 * @return array<string,mixed> The staged batch, or one outcome per id.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-107--run-replay-and-discard-must-be-two-phase-with-a-server-verified-human-approval-bound-to-the-batch
	 */
	#[McpTool(
		name: 'discardDeadLetters',
		description: 'Discard a batch of dead letters by id; a discarded dead letter cannot be replayed. Needs '
			. 'approval: the first call stages the batch and nothing is discarded; a person approves it '
			. 'in Hermiq; the second call with proposalId and approvalId discards it. Reach: instance.',
		readOnlyHint: false,
		destructiveHint: true,
		idempotentHint: false,
		scope: 'delete'
	)]
	public function discardDeadLetters(
		array $ids,
		string $store='sync',
		?string $agentId=null,
		?string $proposalId=null,
		?string $approvalId=null
	): array {
		$batch = new AgentToolBatch(tool: 'discardDeadLetters', store: $this->deadLetterStore(store: $store));
		$batch->ids = $ids;
		$batch->agentId = $agentId;

		return $this->twoPhase(batch: $batch, approval: new BatchApproval(proposalId: $proposalId, approvalId: $approvalId));
	}//end discardDeadLetters()

	/**
	 * Test a synchronization without writing anything, and answer its counts.
	 *
	 * @param string      $synchronizationId The synchronization to test.
	 * @param string|null $agentId           The acting agent, as Hermiq passes it.
	 *
	 * @return array<string,mixed> The counts the test run found.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-106--every-curated-tool-must-run-the-existing-adr-023-action-check-and-delegate-to-the-existing-controller-backed-service-path
	 */
	#[McpTool(
		name: 'testSynchronization',
		description: 'Test one synchronization: it fetches from the source and reports what it would create, '
			. 'update or skip, and writes nothing. Reach: external.',
		readOnlyHint: true,
		destructiveHint: false,
		idempotentHint: true,
		scope: 'read'
	)]
	public function testSynchronization(string $synchronizationId, ?string $agentId=null): array {
		$tool  = 'testSynchronization';
		$user  = $this->authorize(tool: $tool, agentId: $agentId, ids: [$synchronizationId]);
		$found = $this->findObject(schema: 'synchronization', id: $synchronizationId);
		try {
			$result = $this->synchronization->synchronize(synchronization: $found, isTest: true, force: false);
		} catch (Throwable $e) {
			$reason = $this->projection->truncate(value: $e->getMessage());
			$this->recordSingle(tool: $tool, user: $user, agentId: $agentId, ids: [$synchronizationId], outcome: 'failed', reason: $reason);
			throw $e;
		}

		$this->recordSingle(tool: $tool, user: $user, agentId: $agentId, ids: [$synchronizationId], outcome: 'executed', reason: '');
		return ['synchronization' => $synchronizationId, 'objects' => ($result['result']['objects'] ?? [])];
	}//end testSynchronization()

	/**
	 * Call a source once and answer whether it responded, and how.
	 *
	 * @param string      $sourceId The source to test.
	 * @param string|null $agentId  The acting agent, as Hermiq passes it.
	 *
	 * @return array<string,mixed> The outcome and status, never the response body.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-106--every-curated-tool-must-run-the-existing-adr-023-action-check-and-delegate-to-the-existing-controller-backed-service-path
	 */
	#[McpTool(
		name: 'testSource',
		description: 'Call one source once and report whether it answered, with its status code. The response '
			. 'body is not returned. Reach: external.',
		readOnlyHint: true,
		destructiveHint: false,
		idempotentHint: true,
		scope: 'read'
	)]
	public function testSource(string $sourceId, ?string $agentId=null): array {
		$tool   = 'testSource';
		$user   = $this->authorize(tool: $tool, agentId: $agentId, ids: [$sourceId]);
		// The agent acts for the session user: another organisation's source is not found (REQ-TEN-001).
		$source = $this->objectService->find(id: $sourceId, options: new ObjectFindOptions(register: 'integriq', schema: 'source'), _rbac: false);
		if ($source === null) {
			throw new InvalidArgumentException('Not found: ' . $sourceId);
		}

		$outcome = $this->sourceTest->run(source: $source);
		$this->recordSingle(tool: $tool, user: $user, agentId: $agentId, ids: [$sourceId], outcome: 'executed', reason: (string)$outcome['outcome']);
		return [
			'source'        => $sourceId,
			'outcome'       => $outcome['outcome'],
			'statusCode'    => $outcome['statusCode'],
			'statusMessage' => $outcome['statusMessage'],
			'error'         => $this->projection->truncate(value: (string)$outcome['error']),
		];
	}//end testSource()

	/**
	 * List dead letters by their metadata only, never their payload.
	 *
	 * @param string|null $synchronization Only this synchronization's (sync store).
	 * @param string|null $status          Only this status; default the failed ones.
	 * @param string      $store           `sync` or `event`.
	 * @param int         $limit           At most this many rows, up to BATCH_CAP.
	 * @param string|null $agentId         The acting agent, as Hermiq passes it.
	 *
	 * @return array<string,mixed> The rows and their count.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-109--the-dead-letter-read-must-be-payload-free-and-no-tool-may-return-or-accept-payload-content
	 */
	#[McpTool(
		name: 'listDeadLetters',
		description: 'List dead letters by id, synchronization or subscription, phase, a shortened error, '
			. 'attempts, status and dates. Payloads are never shown; a person reviews them in the Dead '
			. 'letters page. Reach: instance.',
		readOnlyHint: true,
		destructiveHint: false,
		idempotentHint: true,
		scope: 'read'
	)]
	public function listDeadLetters(
		?string $synchronization=null,
		?string $status=null,
		string $store='sync',
		int $limit=50,
		?string $agentId=null
	): array {
		$tool    = 'listDeadLetters';
		$store   = $this->deadLetterStore(store: $store);
		$user    = $this->authorize(tool: $tool, agentId: $agentId, ids: []);
		$schema  = 'sync_item_dead_letter';
		$filters = ['register' => 'integriq', 'schema' => $schema];
		if ($store === 'event') {
			$schema = 'event_message';
			$filters['schema'] = $schema;
		}

		$filters['status'] = ($status ?? 'failed');
		if ($synchronization !== null && $synchronization !== '' && $store === 'sync') {
			$filters['synchronization'] = $synchronization;
		}

		$found   = $this->objectService->findAll(config: ['filters' => $filters, 'limit' => max(1, min($limit, self::BATCH_CAP))]);
		$entries = ($found['results'] ?? $found);
		$rows    = [];
		foreach ($entries as $entry) {
			$rows[] = $this->projection->project(store: $store, id: $entry->getUuid(), data: $entry->getObject());
		}

		$this->recordSingle(tool: $tool, user: $user, agentId: $agentId, ids: [], outcome: 'executed', reason: '');
		return ['results' => $rows, 'total' => count($rows)];
	}//end listDeadLetters()

	/**
	 * Stage a batch (phase 1), or run it on a server-verified approval (phase 2).
	 *
	 * @param AgentToolBatch $batch    The tool, the store, the target ids and the acting agent.
	 * @param BatchApproval  $approval The staged batch and the Hermiq approval, in phase 2.
	 *
	 * @return array<string,mixed> The staged batch, or the outcomes.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-107--run-replay-and-discard-must-be-two-phase-with-a-server-verified-human-approval-bound-to-the-batch
	 */
	private function twoPhase(AgentToolBatch $batch, BatchApproval $approval): array {
		$batch->ids = $this->validIds(ids: $batch->ids);
		$call = new AgentToolCall(tool: $batch->tool, user: $this->authorize(tool: $batch->tool, agentId: $batch->agentId, ids: $batch->ids));
		$call->agentId = $batch->agentId;
		$call->ids = $batch->ids;
		$batch->record = $this->record(call: $call, outcome: 'staged');
		$batch->record['store'] = $batch->store;
		if ($approval->isFirstPhase() === true) {
			return $this->stageBatch(batch: $batch);
		}

		return $this->runBatch(batch: $batch, approval: $approval);
	}//end twoPhase()

	/**
	 * Phase 1: prove every target exists and stage the batch; nothing runs.
	 *
	 * @param AgentToolBatch $batch The checked batch, its record set.
	 *
	 * @return array<string,mixed> The staged batch.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-107--run-replay-and-discard-must-be-two-phase-with-a-server-verified-human-approval-bound-to-the-batch
	 */
	private function stageBatch(AgentToolBatch $batch): array {
		foreach ($batch->ids as $id) {
			$this->findObject(schema: self::STORE_SCHEMAS[$batch->store], id: $id);
		}

		$staged = $this->gate->stage(record: $batch->record);
		return [
			'status'    => 'staged',
			'proposal'  => $staged['proposal'],
			'tool'      => $batch->record['tool'],
			'targetIds' => $batch->ids,
			'binding'   => $staged['binding'],
			'message'   => 'Nothing ran. A person must approve this batch in Hermiq; then call again with proposalId and approvalId.',
		];
	}//end stageBatch()

	/**
	 * Phase 2: admit the approval, run each target once, and close the batch.
	 *
	 * @param AgentToolBatch $batch    The checked batch, its record set.
	 * @param BatchApproval  $approval The staged batch and the Hermiq approval.
	 *
	 * @return array<string,mixed> The outcomes.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-107--run-replay-and-discard-must-be-two-phase-with-a-server-verified-human-approval-bound-to-the-batch
	 */
	private function runBatch(AgentToolBatch $batch, BatchApproval $approval): array {
		$proposalId = (string)$approval->proposalId;
		$admitted   = $this->gate->admit(proposalId: $proposalId, approvalId: (string)$approval->approvalId, record: $batch->record);
		$results    = [];
		foreach ($batch->ids as $id) {
			$results[] = $this->execute(batch: $batch, id: $id);
		}

		$this->gate->finish(proposalId: $proposalId, proposal: $admitted['proposal'], results: $results);

		return ['status' => 'executed', 'proposal' => $proposalId, 'approvedBy' => $admitted['approvedBy'], 'results' => $results];
	}//end runBatch()

	/**
	 * Run one target through its existing service path.
	 *
	 * @param AgentToolBatch $batch The admitted batch; its record names the granting user, recorded by the audited paths.
	 * @param string         $id    The target id.
	 *
	 * @return array<string,mixed> The id and its outcome.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-106--every-curated-tool-must-run-the-existing-adr-023-action-check-and-delegate-to-the-existing-controller-backed-service-path
	 */
	private function execute(AgentToolBatch $batch, string $id): array {
		try {
			if ($batch->tool === 'runSynchronization') {
				return $this->runOneSynchronization(id: $id);
			}

			$this->handleDeadLetter(batch: $batch, id: $id);
		} catch (Throwable $e) {
			return ['id' => $id, 'outcome' => 'failed', 'message' => $this->projection->truncate(value: $e->getMessage())];
		}

		return ['id' => $id, 'outcome' => 'done'];
	}//end execute()

	/**
	 * Run one synchronization through its guarded path, never with the deletion override.
	 *
	 * @param string $id The synchronization id.
	 *
	 * @return array<string,mixed> The id, its outcome and the objects it touched.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-106--every-curated-tool-must-run-the-existing-adr-023-action-check-and-delegate-to-the-existing-controller-backed-service-path
	 */
	private function runOneSynchronization(string $id): array {
		$found  = $this->findObject(schema: 'synchronization', id: $id);
		$result = $this->synchronization->synchronize(synchronization: $found, isTest: false, force: false, forceDeletion: false);
		return ['id' => $id, 'outcome' => 'done', 'objects' => ($result['result']['objects'] ?? [])];
	}//end runOneSynchronization()

	/**
	 * Replay or discard one dead letter through its store's audited path, as the granting user.
	 *
	 * @param AgentToolBatch $batch The admitted batch.
	 * @param string         $id    The dead letter id.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-106--every-curated-tool-must-run-the-existing-adr-023-action-check-and-delegate-to-the-existing-controller-backed-service-path
	 */
	private function handleDeadLetter(AgentToolBatch $batch, string $id): void {
		$service = $this->syncDeadLetters;
		if ($batch->store === 'event') {
			$service = $this->events;
		}

		$actorUid = (string)$batch->record['grantingUser'];
		if ($batch->tool === 'replayDeadLetters') {
			$service->replayMessage(id: $id, actorUid: $actorUid);
			return;
		}

		$service->discardMessage(id: $id, actorUid: $actorUid);
	}//end handleDeadLetter()

	/**
	 * The ADR-023 check, recorded when it denies.
	 *
	 * @param string            $tool    The tool name.
	 * @param string|null       $agentId The acting agent.
	 * @param array<int,string> $ids     The target ids.
	 *
	 * @return IUser The granting user.
	 *
	 * @throws OCSForbiddenException When the matrix denies; unchanged.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-106--every-curated-tool-must-run-the-existing-adr-023-action-check-and-delegate-to-the-existing-controller-backed-service-path
	 */
	private function authorize(string $tool, ?string $agentId, array $ids): IUser {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new OCSForbiddenException('Not signed in');
		}

		if (isset(self::ACTIONS[$tool]) === false) {
			return $user;
		}

		try {
			$this->actionAuth->requireAction(user: $user, action: self::ACTIONS[$tool]);
		} catch (OCSForbiddenException $e) {
			$this->recordSingle(tool: $tool, user: $user, agentId: $agentId, ids: $ids, outcome: 'denied', reason: self::ACTIONS[$tool]);
			throw $e;
		}

		return $user;
	}//end authorize()

	/**
	 * Write one record for a single-phase call or a refusal.
	 *
	 * @param string            $tool    The tool name.
	 * @param IUser             $user    The granting user.
	 * @param string|null       $agentId The acting agent.
	 * @param array<int,string> $ids     The target ids.
	 * @param string            $outcome The outcome.
	 * @param string            $reason  Why, when there is a reason.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-108--every-invocation-including-refusals-must-be-attributed-to-the-agent-principal-in-the-audit-trail
	 */
	private function recordSingle(string $tool, IUser $user, ?string $agentId, array $ids, string $outcome, string $reason): void {
		$call = new AgentToolCall(tool: $tool, user: $user);
		$call->agentId = $agentId;
		$call->ids = $ids;
		$record = $this->record(call: $call, outcome: $outcome);
		if ($reason !== '') {
			$record['reason'] = $reason;
		}

		$this->store->record(record: $record);
	}//end recordSingle()

	/**
	 * The fields every record carries.
	 *
	 * @param AgentToolCall $call    The tool, the granting user, the acting agent and the target ids.
	 * @param string        $outcome The outcome.
	 *
	 * @return array<string,mixed> The agent_action object.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-108--every-invocation-including-refusals-must-be-attributed-to-the-agent-principal-in-the-audit-trail
	 */
	private function record(AgentToolCall $call, string $outcome): array {
		return [
			'tool'         => 'integriq.' . $call->tool,
			'agent'        => $this->agent(agentId: $call->agentId),
			'grantingUser' => $call->user->getUID(),
			'outcome'      => $outcome,
			'targetIds'    => array_values($call->ids),
			'at'           => (new DateTimeImmutable())->format(DATE_ATOM),
		];
	}//end record()

	/**
	 * The acting agent, or the marker for a caller that named none.
	 *
	 * @param string|null $agentId The argument.
	 *
	 * @return string The agent.
	 */
	private function agent(?string $agentId): string {
		if ($agentId === null || trim($agentId) === '') {
			return self::UNIDENTIFIED;
		}

		return trim($agentId);
	}//end agent()

	/**
	 * Ids only: short, plain, unique, and at most BATCH_CAP of them.
	 *
	 * @param array<int,mixed> $ids The ids as passed.
	 *
	 * @return array<int,string> The ids.
	 *
	 * @throws InvalidArgumentException When a value is not an id.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-109--the-dead-letter-read-must-be-payload-free-and-no-tool-may-return-or-accept-payload-content
	 */
	private function validIds(array $ids): array {
		if (count($ids) === 0 || count($ids) > self::BATCH_CAP) {
			throw new InvalidArgumentException('Pass between 1 and ' . self::BATCH_CAP . ' ids.');
		}

		$valid = [];
		foreach ($ids as $id) {
			if (is_string($id) === false || preg_match('/^[A-Za-z0-9-]{1,64}$/', $id) !== 1) {
				throw new InvalidArgumentException('Only ids are accepted, never content.');
			}

			$valid[$id] = $id;
		}

		return array_values($valid);
	}//end validIds()

	/**
	 * The dead-letter store an argument names.
	 *
	 * @param string $store The argument.
	 *
	 * @return string `sync` or `event`.
	 *
	 * @throws InvalidArgumentException For anything else.
	 */
	private function deadLetterStore(string $store): string {
		if (in_array($store, ['sync', 'event'], true) === false) {
			throw new InvalidArgumentException('store is sync or event.');
		}

		return $store;
	}//end deadLetterStore()

	/**
	 * Read one integriq object, or refuse the id.
	 *
	 * @param string $schema The schema slug.
	 * @param string $id     The object id.
	 *
	 * @return \OCA\OpenRegister\Db\ObjectEntity The object.
	 *
	 * @throws InvalidArgumentException When it does not exist.
	 */
	private function findObject(string $schema, string $id): \OCA\OpenRegister\Db\ObjectEntity {
		try {
			// The agent acts for the session user: another organisation's object is not found (REQ-TEN-001).
			$found = $this->objectService->find(id: $id, options: new ObjectFindOptions(register: 'integriq', schema: $schema), _rbac: false);
		} catch (Throwable $e) {
			$found = null;
		}

		if ($found === null) {
			throw new InvalidArgumentException('Not found: ' . $id);
		}

		return $found;
	}//end findObject()
}//end class
