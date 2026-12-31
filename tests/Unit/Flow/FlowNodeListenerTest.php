<?php

/**
 * Unit tests for FlowNodeListener.
 *
 * Asserts the palette contribution itself: every node id appears with
 * non-empty metadata, and a colliding id is REFUSED by the registry rather
 * than silently displacing the node already registered under it.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\ApplyMappingNode;
use OCA\Integriq\Flow\ApprovalRequestNode;
use OCA\Integriq\Flow\AvgBsnPolicyNode;
use OCA\Integriq\Flow\CompositeFanoutNode;
use OCA\Integriq\Flow\ContentScrubNode;
use OCA\Integriq\Flow\ContractCommitNode;
use OCA\Integriq\Flow\ContractMergeNode;
use OCA\Integriq\Service\OutboundContentGuard\OutboundContentGuard;
use OCA\OpenRegister\Kernel\Contracts\ObjectActivityAuditInterface;
use OCA\Integriq\Flow\ContractMatchNode;
use OCA\Integriq\Flow\ContractSweepNode;
use OCA\Integriq\Flow\DownloadNode;
use OCA\Integriq\Flow\EventEmitNode;
use OCA\Integriq\Flow\IBabsAgendaItemNode;
use OCA\Integriq\Flow\DsoAdviesverzoekNode;
use OCA\Integriq\Service\Security\RawSourceResolver;
use OCA\Integriq\Flow\ExtendExternalInputNode;
use OCA\Integriq\Flow\FetchFileNode;
use OCA\Integriq\Flow\FilePartsCreateNode;
use OCA\Integriq\Flow\FilePartUploadNode;
use OCA\Integriq\Flow\FlowRuleLookup;
use OCA\Integriq\Flow\ReferenceNumberNode;
use OCA\Integriq\Flow\SelfUrlHalNode;
use OCA\Integriq\Service\EndpointServiceInterface;
use OCA\Integriq\Rule\AvgBsnPolicyRule;
use OCA\Integriq\Rule\CompositeFanoutRule;
use OCA\Integriq\Rule\ReferenceNumberRule;
use OCA\Integriq\Flow\FlowNodeListener;
use OCA\Integriq\Flow\FlowOwner;
use OCA\Integriq\Flow\SourceCallNode;
use OCA\Integriq\Flow\SourcePaginateNode;
use OCA\Integriq\Flow\ResolveReferencesNode;
use OCA\Integriq\Flow\SourceProbeNode;
use OCA\Integriq\Flow\SourceWebhookEnsureNode;
use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\Integriq\Service\SourceWebhook\SourceRequests;
use OCA\Integriq\Service\SourceWebhook\WebhookFlows;
use OCA\Integriq\Service\SourceWebhook\WebhookRegistration;
use OCA\Integriq\Service\SourceWebhook\WebhookSecrets;
use OCA\Integriq\Service\SourceWebhook\WebhookStateWrites;
use OCA\Integriq\Service\SourceWebhook\WebhookTemplates;
use OCA\Integriq\Service\PeerCertificateReader;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Integriq\Flow\SynchronizationRunNode;
use OCA\Integriq\Service\ApprovalService;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\DownloadRuleFile;
use OCA\Integriq\Service\FilePartRules;
use OCA\Integriq\Service\ResponseDecoder;
use OCA\Integriq\Service\RuleService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\OpenRegister\Service\Flow\FlowConcurrency;
use OCA\OpenRegister\Service\Flow\FlowNodeRegistry;
use OCA\OpenRegister\Service\Flow\RegisterFlowNodesEvent;
use OCA\OpenRegister\Service\ObjectService as OpenRegisterObjectService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Tests for the flow node registration listener.
 */
class FlowNodeListenerTest extends TestCase {

	/**
	 * The listener under test.
	 *
	 * @var FlowNodeListener
	 */
	private FlowNodeListener $listener;

	/**
	 * The source-call node.
	 *
	 * @var SourceCallNode
	 */
	private SourceCallNode $sourceCallNode;

	/**
	 * Build the listener over real node instances with doubled dependencies.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, $parameters = []): string {
				if (is_array($parameters) === false || $parameters === []) {
					return $text;
				}

				return vsprintf($text, $parameters);
			}
		);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('imagePath')->willReturn('/apps/integriq/img/icon.svg');

		$flowOwner = new FlowOwner(
			userManager: $this->createMock(IUserManager::class),
			userSession: $this->createMock(IUserSession::class),
			l10n: $l10n
		);

		$this->sourceCallNode = new SourceCallNode(
			callService: $this->createMock(CallService::class),
			concurrency: new FlowConcurrency(),
			objectService: $this->createMock(OpenRegisterObjectService::class),
			flowOwner: $flowOwner,
			l10n: $l10n,
			urlGenerator: $urlGenerator,
			logger: $this->createMock(LoggerInterface::class),
			decoder: new ResponseDecoder()
		);

		$this->listener = new FlowNodeListener(
			sourceCallNode: $this->sourceCallNode,
			syncRunNode: new SynchronizationRunNode(
				syncService: $this->createMock(SynchronizationService::class),
				flowOwner: $flowOwner,
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			sourcePaginateNode: new SourcePaginateNode(
				syncService: $this->createMock(SynchronizationService::class),
				flowOwner: $flowOwner,
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class),
				cursorLedger: $this->createMock(\OCA\Integriq\Service\Synchronization\IncrementalCursorLedger::class)
			),
			applyMappingNode: new ApplyMappingNode(
				mappingService: $this->createMock(MappingService::class),
				flowOwner: $flowOwner,
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			contractMatchNode: new ContractMatchNode(
				contractStore: $this->createMock(SynchronizationContractService::class),
				flowOwner: $flowOwner,
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			contractCommitNode: new ContractCommitNode(
				contractStore: $this->createMock(SynchronizationContractService::class),
				flowOwner: $flowOwner,
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			contractSweepNode: new ContractSweepNode(
				syncService: $this->createMock(SynchronizationService::class),
				flowOwner: $flowOwner,
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			fetchFileNode: new FetchFileNode(
				synchronizations: $this->createMock(SynchronizationService::class),
				flowOwner: $flowOwner,
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			extendInputNode: new ExtendExternalInputNode(
				ruleService: $this->createMock(RuleService::class),
				objects: $this->createMock(OpenRegisterObjectService::class),
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			downloadNode: new DownloadNode(
				downloadFile: $this->createMock(DownloadRuleFile::class),
				objects: $this->createMock(OpenRegisterObjectService::class),
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			filePartsCreateNode: new FilePartsCreateNode(
				fileParts: $this->createMock(FilePartRules::class),
				rules: $this->createMock(FlowRuleLookup::class),
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			filePartUploadNode: new FilePartUploadNode(
				fileParts: $this->createMock(FilePartRules::class),
				rules: $this->createMock(FlowRuleLookup::class),
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			compositeFanoutNode: new CompositeFanoutNode(
				compositeFanout: $this->createMock(CompositeFanoutRule::class),
				rules: $this->createMock(FlowRuleLookup::class),
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			referenceNumberNode: new ReferenceNumberNode(
				referenceNumber: $this->createMock(ReferenceNumberRule::class),
				rules: $this->createMock(FlowRuleLookup::class),
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			avgBsnPolicyNode: new AvgBsnPolicyNode(
				avgBsnPolicy: $this->createMock(AvgBsnPolicyRule::class),
				rules: $this->createMock(FlowRuleLookup::class),
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			selfUrlHalNode: new SelfUrlHalNode(
				endpoints: $this->createMock(EndpointServiceInterface::class),
				objects: $this->createMock(OpenRegisterObjectService::class),
				l10n: $l10n,
				urlGenerator: $urlGenerator
			),
			approvalRequestNode: new ApprovalRequestNode(
				approvalService: $this->createMock(ApprovalService::class),
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			eventEmitNode: new EventEmitNode(
				container: $this->createMock(ContainerInterface::class),
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			ibabsAgendaItemNode: new IBabsAgendaItemNode(
				container: $this->createMock(ContainerInterface::class),
				rawSources: $this->createMock(RawSourceResolver::class),
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			dsoAdviesverzoekNode: new DsoAdviesverzoekNode(
				container: $this->createMock(ContainerInterface::class),
				rawSources: $this->createMock(RawSourceResolver::class),
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			resolveRefsNode: new ResolveReferencesNode(
				syncService: $this->createMock(SynchronizationService::class),
				flowOwner: $flowOwner,
				l10n: $l10n,
				urlGenerator: $urlGenerator,
				logger: $this->createMock(LoggerInterface::class)
			),
			sourceProbeNode: new SourceProbeNode(
				sourceCallNode: $this->sourceCallNode,
				certificates: $this->createMock(PeerCertificateReader::class),
				objectService: $this->createMock(OpenRegisterObjectService::class),
				timeFactory: $this->createMock(ITimeFactory::class),
				l10n: $l10n,
				urlGenerator: $urlGenerator
			),
			contentScrubNode: new ContentScrubNode(
				guard: $this->createMock(OutboundContentGuard::class),
				l10n: $l10n
			),
			contractMergeNode: new ContractMergeNode(
				contracts: $this->createMock(SynchronizationContractService::class),
				audit: $this->createMock(ObjectActivityAuditInterface::class),
				l10n: $l10n,
				logger: $this->createMock(LoggerInterface::class)
			),
			webhookEnsureNode: new SourceWebhookEnsureNode(
				registration: new WebhookRegistration(
					requests: $this->createMock(SourceRequests::class),
					secrets: $this->createMock(WebhookSecrets::class),
					flows: $this->createMock(WebhookFlows::class),
					templates: new WebhookTemplates(),
					store: $this->createMock(ConnectionStoreInterface::class),
					writes: new WebhookStateWrites()
				),
				store: $this->createMock(ConnectionStoreInterface::class),
				l10n: $l10n,
				urlGenerator: $urlGenerator
			)
		);

	}//end setUp()

	/**
	 * Every node appears in the palette with non-empty metadata.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-nodes/spec.md#scenario-nodes-appear-in-the-flow-palette
	 * @spec openspec/specs/flow-orchestration/spec.md#scenario-every-former-step-type-has-a-node
	 */
	public function testEveryNodeAppearsInThePalette(): void {
		$registry = new FlowNodeRegistry($this->createMock(IEventDispatcher::class), new NullLogger());

		$this->listener->handle(new RegisterFlowNodesEvent(registry: $registry));

		$nodes = $registry->all();

		$this->assertArrayHasKey('openconnector.source-call', $nodes);
		$this->assertArrayHasKey('openconnector.synchronization-run', $nodes);
		$this->assertArrayHasKey('openconnector.source-paginate', $nodes);
		$this->assertArrayHasKey('openconnector.apply-mapping', $nodes);
		$this->assertArrayHasKey('openconnector.contract', $nodes);
		$this->assertArrayHasKey('openconnector.contract-commit', $nodes);
		$this->assertArrayHasKey('openconnector.contract-sweep', $nodes);
		$this->assertArrayHasKey('openconnector.fetch-file', $nodes);
		$this->assertArrayHasKey('openconnector.extend-external-input', $nodes);
		$this->assertArrayHasKey('openconnector.download', $nodes);
		$this->assertArrayHasKey('openconnector.fileparts-create', $nodes);
		$this->assertArrayHasKey('openconnector.filepart-upload', $nodes);
		$this->assertArrayHasKey('openconnector.composite-fanout', $nodes);
		$this->assertArrayHasKey('openconnector.reference-number', $nodes);
		$this->assertArrayHasKey('openconnector.avg-bsn-policy', $nodes);
		$this->assertArrayHasKey('openconnector.selfurl-hal', $nodes);
		$this->assertArrayHasKey('openconnector.approval-request', $nodes);
		$this->assertArrayHasKey('openconnector.event-emit', $nodes);
		$this->assertArrayHasKey('openconnector.ibabs-agenda-item', $nodes);
		$this->assertArrayHasKey('openconnector.dso-adviesverzoek', $nodes);
		$this->assertArrayHasKey('openconnector.resolve-references', $nodes);
		$this->assertArrayHasKey('openconnector.source-probe', $nodes);
		$this->assertArrayHasKey('integriq.content-scrub', $nodes);
		$this->assertArrayHasKey('integriq.contract-merge', $nodes);
		$this->assertArrayHasKey('integriq.source-webhook-ensure', $nodes);
		$this->assertCount(25, $nodes);

		foreach ($nodes as $node) {
			$this->assertNotSame('', $node->getDisplayName());
			$this->assertNotSame('', $node->getDescription());
			$this->assertNotSame('', $node->getIcon());
		}

	}//end testEveryNodeAppearsInThePalette()

	/**
	 * A colliding node id is refused, not silently displaced.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-nodes/spec.md#scenario-duplicate-node-id-is-refused-at-registration
	 */
	public function testCollidingNodeIdIsRefused(): void {
		$registry = new FlowNodeRegistry($this->createMock(IEventDispatcher::class), new NullLogger());
		$registry->register(node: $this->sourceCallNode);

		$this->listener->handle(new RegisterFlowNodesEvent(registry: $registry));

		$this->assertSame(['openconnector.source-call'], $registry->refused);
		$this->assertSame($this->sourceCallNode, $registry->all()['openconnector.source-call']);

	}//end testCollidingNodeIdIsRefused()

	/**
	 * An unrelated event is ignored.
	 *
	 * @return void
	 */
	public function testUnrelatedEventIsIgnored(): void {
		$this->listener->handle(new Event());

		$this->addToAssertionCount(1);

	}//end testUnrelatedEventIsIgnored()

}//end class
