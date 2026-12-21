<?php

/**
 * Integriq Flow Node Listener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Contributes Integriq's node types to OpenRegister's flow palette when
 * OpenRegister dispatches `RegisterFlowNodesEvent`.
 *
 * This is Nextcloud's own discovery pattern — the same listener an app writes
 * for `RegisterOperationsEvent` in core's workflow engine — and it is the
 * reason Integriq contributes NODES rather than running a graph of its
 * own. The fleet has one flow engine (ADR-065); apps contribute steps to it.
 *
 * The listener is registered from `Application::register()` behind a
 * `class_exists()` guard on the EVENT class, and registration is a lazy
 * SERVICE listener. Together that means neither this class nor the node
 * classes are ever loaded on an instance whose OpenRegister has no flow engine
 * — which matters, because every node `implements IFlowNode` and a
 * compile-time reference to an absent interface is a fatal error, not a
 * missing feature. The guard is not a caught-and-ignored error at call time;
 * it prevents the reference from being resolved at all.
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

use OCA\OpenRegister\Service\Flow\RegisterFlowNodesEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Registers Integriq's flow nodes when OpenRegister builds its palette.
 *
 * @template-implements IEventListener<RegisterFlowNodesEvent>
 *
 * @SuppressWarnings(PHPMD.ExcessiveParameterList) One constructor parameter
 * per contributed node is the whole job of this class: it is the single
 * registration fan-in, and hiding the nodes behind a collection would trade
 * a visible list for an invisible one.
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The same fan-in: the class
 * depends on one type per contributed node and does nothing else with them
 * than hand each to the registry.
 *
 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/tasks.md#task-1-flow-node-scaffolding-guarded-registration-shared-helpers
 */
class FlowNodeListener implements IEventListener {
	/**
	 * Constructor.
	 *
	 * @param SourceCallNode $sourceCallNode The governed outbound-call node.
	 * @param SynchronizationRunNode $synchronizationRunNode The synchronisation-run node.
	 * @param SourcePaginateNode $sourcePaginateNode The page-level source-fetch node.
	 * @param ApplyMappingNode $applyMappingNode The page-level mapping node.
	 * @param ContractMatchNode $contractMatchNode The page-level contract-decision node.
	 * @param ContractCommitNode $contractCommitNode The page-level contract-upsert node.
	 * @param ContractSweepNode $contractSweepNode The guarded stale-object sweep node.
	 * @param FetchFileNode $fetchFileNode The fetch-file rule node.
	 * @param ExtendExternalInputNode $extendExternalInputNode The extend-external-input rule node.
	 * @param DownloadNode $downloadNode The download rule node.
	 * @param FilePartsCreateNode $filePartsCreateNode The fileparts_create rule node.
	 * @param FilePartUploadNode $filePartUploadNode The filepart_upload rule node.
	 * @param CompositeFanoutNode $compositeFanoutNode The composite_fanout rule node.
	 * @param ReferenceNumberNode $referenceNumberNode The referentienummer rule node.
	 * @param AvgBsnPolicyNode $avgBsnPolicyNode The avg_bsn_policy rule node.
	 * @param SelfUrlHalNode $selfUrlHalNode The self-URL / HAL links node.
	 * @param ApprovalRequestNode $approvalRequestNode The HITL approval step (retire-integriq-flow-schema).
	 * @param EventEmitNode $eventEmitNode The CloudEvent emit step (retire-integriq-flow-schema).
	 * @param IBabsAgendaItemNode $ibabsAgendaItemNode Places a document on an iBabs agenda (#1497).
	 * @param DsoAdviesverzoekNode $dsoAdviesverzoekNode Sends a DSO-SWF adviesverzoek (#1536).
	 * @param ResolveReferencesNode $resolveReferencesNode Rewrites embedded origin ids into target ids (#1968).
	 * @param SourceProbeNode $sourceProbeNode Checks whether a source answers, and its certificate end.
	 * @param ContentScrubNode $contentScrubNode Scrubs secrets and personal data from item fields.
	 * @param ContractMergeNode $contractMergeNode Merges source and target per field against the contract's hashes.
	 * @param SourceWebhookEnsureNode $sourceWebhookEnsureNode Keeps a source's webhook registration in step.
	 */
	public function __construct(
		private readonly SourceCallNode $sourceCallNode,
		private readonly SynchronizationRunNode $synchronizationRunNode,
		private readonly SourcePaginateNode $sourcePaginateNode,
		private readonly ApplyMappingNode $applyMappingNode,
		private readonly ContractMatchNode $contractMatchNode,
		private readonly ContractCommitNode $contractCommitNode,
		private readonly ContractSweepNode $contractSweepNode,
		private readonly FetchFileNode $fetchFileNode,
		private readonly ExtendExternalInputNode $extendExternalInputNode,
		private readonly DownloadNode $downloadNode,
		private readonly FilePartsCreateNode $filePartsCreateNode,
		private readonly FilePartUploadNode $filePartUploadNode,
		private readonly CompositeFanoutNode $compositeFanoutNode,
		private readonly ReferenceNumberNode $referenceNumberNode,
		private readonly AvgBsnPolicyNode $avgBsnPolicyNode,
		private readonly SelfUrlHalNode $selfUrlHalNode,
		private readonly ApprovalRequestNode $approvalRequestNode,
		private readonly EventEmitNode $eventEmitNode,
		private readonly IBabsAgendaItemNode $ibabsAgendaItemNode,
		private readonly DsoAdviesverzoekNode $dsoAdviesverzoekNode,
		private readonly ResolveReferencesNode $resolveReferencesNode,
		private readonly SourceProbeNode $sourceProbeNode,
		private readonly ContentScrubNode $contentScrubNode,
		private readonly ContractMergeNode $contractMergeNode,
		private readonly SourceWebhookEnsureNode $sourceWebhookEnsureNode,
	) {

	}//end __construct()

	/**
	 * Contribute every node type.
	 *
	 * Node ids are app-namespaced, so `FlowNodeRegistry` refuses a collision at
	 * registration rather than resolving it by load order — a clash is a
	 * boot-time diagnosis, never a silently displaced node.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function handle(Event $event): void {
		if (($event instanceof RegisterFlowNodesEvent) === false) {
			return;
		}

		$event->registerNode(node: $this->sourceCallNode);
		$event->registerNode(node: $this->synchronizationRunNode);
		$event->registerNode(node: $this->sourcePaginateNode);
		$event->registerNode(node: $this->applyMappingNode);
		$event->registerNode(node: $this->contractMatchNode);
		$event->registerNode(node: $this->contractCommitNode);
		$event->registerNode(node: $this->contractSweepNode);
		$event->registerNode(node: $this->fetchFileNode);
		$event->registerNode(node: $this->extendExternalInputNode);
		$event->registerNode(node: $this->downloadNode);
		$event->registerNode(node: $this->filePartsCreateNode);
		$event->registerNode(node: $this->filePartUploadNode);
		$event->registerNode(node: $this->compositeFanoutNode);
		$event->registerNode(node: $this->referenceNumberNode);
		$event->registerNode(node: $this->avgBsnPolicyNode);
		$event->registerNode(node: $this->selfUrlHalNode);
		$event->registerNode(node: $this->approvalRequestNode);
		$event->registerNode(node: $this->eventEmitNode);
		$event->registerNode(node: $this->ibabsAgendaItemNode);
		$event->registerNode(node: $this->dsoAdviesverzoekNode);
		$event->registerNode(node: $this->resolveReferencesNode);
		$event->registerNode(node: $this->sourceProbeNode);
		$event->registerNode(node: $this->contentScrubNode);
		$event->registerNode(node: $this->contractMergeNode);
		$event->registerNode(node: $this->sourceWebhookEnsureNode);

	}//end handle()
}//end class
