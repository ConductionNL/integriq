<?php

/**
 * Unit tests for ContractMatchNode (`openconnector.contract`).
 *
 * The core semantics under test: ONE bulk lookup for the whole page (its
 * filter carries the collected origin ids), the create/update/skip decision
 * per item — where `skip` demands an equal hash AND a completed target side —
 * and `invalid` for an item without an origin id, which is never sent to the
 * lookup.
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

use DateTime;
use OCA\Integriq\Flow\ContractCursorHold;
use OCA\Integriq\Flow\ContractMatchNode;
use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowOwner;
use OCA\Integriq\Service\MappingServiceInterface;
use OCA\Integriq\Service\Synchronization\IncrementalCursorLedger;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\FlowStepReport;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCA\Integriq\Flow\FlowNodeSupport;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\WorkflowEngine\IManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use UnexpectedValueException;

/**
 * Tests for the contract-match flow node.
 */
class ContractMatchNodeTest extends TestCase {

	/**
	 * Warnings the node logged.
	 *
	 * @var string[]
	 */
	private array $warnings = [];

	/**
	 * The contract store double.
	 *
	 * @var SynchronizationContractService&MockObject
	 */
	private $contractService;

	/**
	 * The user manager double.
	 *
	 * @var IUserManager&MockObject
	 */
	private $userManager;

	/**
	 * The node under test.
	 *
	 * @var ContractMatchNode
	 */
	private ContractMatchNode $node;

	/**
	 * Translations double, kept to rebuild the node with a mapping service.
	 *
	 * @var IL10N&MockObject
	 */
	private $l10n;

	/**
	 * Build the node with doubles for everything it delegates to.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->contractService = $this->createMock(SynchronizationContractService::class);
		$this->userManager = $this->createMock(IUserManager::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, $parameters = []): string {
				if (is_array($parameters) === false || $parameters === []) {
					return $text;
				}

				return vsprintf($text, $parameters);
			}
		);

		$this->l10n = $l10n;
		$this->node = $this->nodeWith(mappingService: null);

	}//end setUp()

	/**
	 * Build the node, optionally with a mapping service for `hashMapping`.
	 *
	 * @param MappingServiceInterface|null $mappingService The mapping service double.
	 *
	 * @return ContractMatchNode The node.
	 */
	private function nodeWith(?MappingServiceInterface $mappingService, ?ContractCursorHold $cursorHold=null): ContractMatchNode {
		$l10n = $this->l10n;
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('imagePath')->willReturn('/apps/integriq/img/flow-synchronization-run.svg');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(
			function (string $message): void {
				$this->warnings[] = $message;
			}
		);

		return new ContractMatchNode(
			synchronizationContractService: $this->contractService,
			flowOwner: new FlowOwner(
				userManager: $this->userManager,
				userSession: $this->createMock(IUserSession::class),
				l10n: $l10n
			),
			l10n: $l10n,
			urlGenerator: $urlGenerator,
			logger: $logger,
			mappingService: $mappingService,
			cursorHold: $cursorHold
		);

	}//end nodeWith()

	/**
	 * The palette metadata is present and app-namespaced.
	 *
	 * @return void
	 */
	public function testPaletteMetadata(): void {
		$this->assertSame('openconnector.contract', $this->node->getId());
		$this->assertNotSame('', $this->node->getDisplayName());
		$this->assertNotSame('', $this->node->getDescription());
		$this->assertNotSame('', $this->node->getIcon());
		$this->assertTrue($this->node->isAvailableForScope(IManager::SCOPE_ADMIN));
		$this->assertTrue($this->node->isAvailableForScope(IManager::SCOPE_USER));
		$this->assertFalse($this->node->isAvailableForScope(-1));

	}//end testPaletteMetadata()

	/**
	 * The config vocabulary is pinned, and the form describes only known keys.
	 *
	 * @return void
	 */
	public function testConfigVocabularyIsPinned(): void {
		$this->assertSame(
			['synchronization', 'idPosition', 'hashPosition', 'hashMapping', 'mapping', 'matchByOriginIdOnly', 'output', 'onError'],
			$this->node->configKeys()
		);

		foreach ($this->node->configForm() as $field) {
			$this->assertContains($field['key'], $this->node->configKeys());
			$this->assertNotSame('', (string)($field['label'] ?? ''));
		}

	}//end testConfigVocabularyIsPinned()

	/**
	 * A step naming no synchronization is rejected at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsMissingSynchronization(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/synchronization/');

		$this->node->validateConfig(['output' => 'contract']);

	}//end testValidateRejectsMissingSynchronization()

	/**
	 * An inline synchronization definition is rejected at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsInlineDefinition(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/inline definition/');

		$this->node->validateConfig(['synchronization' => ['name' => 'inline']]);

	}//end testValidateRejectsInlineDefinition()

	/**
	 * A credential-bearing field is rejected at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsForbiddenFields(): void {
		$this->expectException(UnexpectedValueException::class);

		$this->node->validateConfig(['synchronization' => 'demo-sync', 'apiKey' => 'nope']);

	}//end testValidateRejectsForbiddenFields()

	/**
	 * A blank `idPosition` is rejected at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsEmptyIdPosition(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/idPosition/');

		$this->node->validateConfig(['synchronization' => 'demo-sync', 'idPosition' => ' ']);

	}//end testValidateRejectsEmptyIdPosition()

	/**
	 * An empty input list performs no lookup and returns nothing.
	 *
	 * @return void
	 */
	public function testEmptyInputMatchesNothing(): void {
		$this->contractService->expects($this->never())->method('findAllObjects');

		$this->assertSame([], $this->node->execute(new FlowNodeCall([], ['synchronization' => 'demo-sync'], $this->context())));

	}//end testEmptyInputMatchesNothing()

	/**
	 * A failed bulk lookup raises and stamps NO decisions — a page decided
	 * against a half-read contract set would stamp `create` on rows that
	 * have contracts.
	 *
	 * @return void
	 */
	public function testFailedBulkLookupRaisesAndStampsNothing(): void {
		$this->givenOwner();

		$this->contractService->method('findAllObjects')
			->willThrowException(new RuntimeException('database gone'));

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessageMatches('/No decisions were stamped/');

		$this->node->execute(new FlowNodeCall(
			[['json' => ['id' => 'o-1']]],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

	}//end testFailedBulkLookupRaisesAndStampsNothing()

	/**
	 * The index keeps the FIRST contract per origin id and drops an id-less one.
	 *
	 * @return void
	 */
	public function testFirstContractPerOriginWinsAndIdlessOnesAreDropped(): void {
		$this->givenOwner();

		$this->contractService->method('findAllObjects')->willReturn(
			[
				$this->contractObject(
					uuid: 'c-idless',
					payload: ['uuid' => 'c-idless', 'originHash' => 'x']
				),
				$this->contractObject(
					uuid: 'c-first',
					payload: [
						'uuid' => 'c-first',
						'originId' => 'o-1',
						'originHash' => 'stale-hash',
						'targetId' => 't-1',
						'targetHash' => 'th-1',
					]
				),
				$this->contractObject(
					uuid: 'c-second',
					payload: [
						'uuid' => 'c-second',
						'originId' => 'o-1',
						'originHash' => 'other-stale-hash',
						'targetId' => 't-9',
						'targetHash' => 'th-9',
					]
				),
			]
		);

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['id' => 'o-1', 'value' => 'new']]],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		$this->assertSame('update', $out[0]['json']['contract']['outcome']);
		$this->assertSame('c-first', $out[0]['json']['contract']['contractUuid']);
		$this->assertSame('t-1', $out[0]['json']['contract']['targetId']);

	}//end testFirstContractPerOriginWinsAndIdlessOnesAreDropped()

	/**
	 * ONE lookup for the page; create/update/skip/invalid decided per item.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-the-flow-steps-claim-the-contract-before-the-write
	 */
	public function testOneBulkLookupDecidesTheWholePage(): void {
		$this->givenOwner();

		$unchangedJson = ['id' => 'o-1', 'b' => 2, 'a' => 1];
		$changedJson = ['id' => 'o-2', 'value' => 'new'];
		$newJson = ['id' => 'o-3', 'value' => 'fresh'];

		$claimed = [];
		$this->contractService->method('claim')->willReturnCallback(
			static function (array $contract) use (&$claimed): array {
				$claimed[] = $contract;
				return $contract;
			}
		);

		$filtersSeen = [];
		$this->contractService->expects($this->once())
			->method('findAllObjects')
			->willReturnCallback(
				function (array $filters) use (&$filtersSeen, $unchangedJson): array {
					$filtersSeen[] = $filters;

					return [
						$this->contractObject(
							uuid: 'c-1',
							payload: [
								'uuid' => 'c-1',
								'originId' => 'o-1',
								'originHash' => $this->hashOf($unchangedJson),
								'targetId' => 't-1',
								'targetHash' => 'th-1',
							]
						),
						$this->contractObject(
							uuid: 'c-2',
							payload: [
								'uuid' => 'c-2',
								'originId' => 'o-2',
								'originHash' => 'stale-hash',
								'targetId' => 't-2',
								'targetHash' => 'th-2',
							]
						),
					];
				}
			);

		$out = $this->node->execute(new FlowNodeCall(
			[
				['json' => $unchangedJson],
				['json' => $changedJson],
				['json' => $newJson],
				['json' => ['value' => 'no id here']],
			],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		// The single lookup carried the page's collected origin ids — and NOT
		// the id-less item.
		$this->assertSame(
			[['synchronizationId' => 'demo-sync', 'originId' => ['o-1', 'o-2', 'o-3']]],
			$filtersSeen
		);

		// The id-less item is left out: written without a contract it would
		// become a new object on every run.
		$this->assertCount(3, $out);

		$this->assertSame('skip', $out[0]['json']['contract']['outcome']);
		$this->assertSame('c-1', $out[0]['json']['contract']['contractUuid']);
		$this->assertSame('t-1', $out[0]['json']['contract']['targetId']);
		$this->assertSame($this->hashOf($unchangedJson), $out[0]['json']['contract']['originHash']);

		$this->assertSame('update', $out[1]['json']['contract']['outcome']);
		$this->assertSame('c-2', $out[1]['json']['contract']['contractUuid']);

		// The new item's contract is claimed BEFORE the write, carrying the
		// random target uuid the write will create the object under.
		$this->assertSame('create', $out[2]['json']['contract']['outcome']);
		$this->assertSame('o-3', $out[2]['json']['contract']['originId']);
		$this->assertCount(1, $claimed);
		$this->assertSame(SynchronizationContractService::deriveContractUuid('demo-sync', 'o-3'), $out[2]['json']['contract']['contractUuid']);
		$this->assertSame($claimed[0]['uuid'], $out[2]['json']['contract']['contractUuid']);
		$this->assertSame($claimed[0]['targetId'], $out[2]['json']['contract']['targetId']);
		$this->assertTrue(Uuid::isValid($out[2]['json']['contract']['targetId']));
		$this->assertSame('claimed', $claimed[0]['targetLastAction']);
		$this->assertSame('o-3', $claimed[0]['originId']);

	}//end testOneBulkLookupDecidesTheWholePage()

	/**
	 * Regression coverage: every item already gets a decision stamped on it
	 * (`outcome`), but nothing tallied the page's split, so a flow run's log
	 * carried no way to know how many records were valid versus skipped or
	 * invalid.
	 *
	 * @return void
	 */
	public function testItReportsTheOutcomeTallyForThePage(): void {
		$this->givenOwner();

		$unchangedJson = ['id' => 'o-1', 'b' => 2, 'a' => 1];

		$this->contractService->method('findAllObjects')->willReturn(
			[
				$this->contractObject(
					uuid: 'c-1',
					payload: [
						'uuid' => 'c-1',
						'originId' => 'o-1',
						'originHash' => $this->hashOf($unchangedJson),
						'targetId' => 't-1',
						'targetHash' => 'th-1',
					]
				),
				$this->contractObject(
					uuid: 'c-2',
					payload: [
						'uuid' => 'c-2',
						'originId' => 'o-2',
						'originHash' => 'stale-hash',
						'targetId' => 't-2',
						'targetHash' => 'th-2',
					]
				),
			]
		);

		$report = new FlowStepReport();

		$this->node->execute(new FlowNodeCall(
			[
				['json' => $unchangedJson],
				['json' => ['id' => 'o-2', 'value' => 'new']],
				['json' => ['id' => 'o-3', 'value' => 'fresh']],
				['json' => ['value' => 'no id here']],
			],
			['synchronization' => 'demo-sync'],
			$this->context() + [FlowStepReport::CONTEXT_KEY => $report]
		));

		$this->assertSame(
			[
				'contract' => [
					'create' => ['count' => 1],
					'update' => ['count' => 1],
					'skip' => ['count' => 1],
					'invalid' => ['count' => 1],
				],
			],
			$report->take()
		);

	}//end testItReportsTheOutcomeTallyForThePage()

	/**
	 * An equal hash on a contract without a completed target side is `update`.
	 *
	 * @return void
	 */
	public function testEqualHashWithoutTargetIsUpdateNotSkip(): void {
		$this->givenOwner();

		$json = ['id' => 'o-1', 'value' => 'same'];

		$this->contractService->method('findAllObjects')->willReturn(
			[
				$this->contractObject(
					uuid: 'c-1',
					payload: [
						'uuid' => 'c-1',
						'originId' => 'o-1',
						'originHash' => $this->hashOf($json),
						'targetId' => null,
						'targetHash' => null,
					]
				),
			]
		);

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => $json]],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		$this->assertSame('update', $out[0]['json']['contract']['outcome']);

	}//end testEqualHashWithoutTargetIsUpdateNotSkip()

	/**
	 * `targetHash` ALONE decides between `skip` and `update`.
	 *
	 * This is the pair that names the defect. Everything else about the two
	 * contracts is identical — same origin hash, same targetId — and only the
	 * presence of a `targetHash` moves the verdict. Until
	 * `ContractCommitNode` learned to write one, the second half of this pair
	 * was unreachable for any contract the decomposed pipeline produced, so
	 * every re-run rewrote every object.
	 *
	 * @return void
	 */
	public function testTargetHashAloneDecidesSkipVersusUpdate(): void {
		$this->givenOwner();

		$json = ['id' => 'o-1', 'value' => 'same'];

		$payload = [
			'uuid' => 'c-1',
			'originId' => 'o-1',
			'originHash' => $this->hashOf($json),
			'targetId' => 't-1',
		];

		$this->contractService->method('findAllObjects')->willReturnOnConsecutiveCalls(
			[$this->contractObject(uuid: 'c-1', payload: ($payload + ['targetHash' => null]))],
			[$this->contractObject(uuid: 'c-1', payload: ($payload + ['targetHash' => 'th-1']))]
		);

		$withoutHash = $this->node->execute(new FlowNodeCall(
			[['json' => $json]],
			['synchronization' => 'demo-sync'],
			$this->context()
		));
		$withHash = $this->node->execute(new FlowNodeCall(
			[['json' => $json]],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		$this->assertSame('update', $withoutHash[0]['json']['contract']['outcome']);
		$this->assertSame('skip', $withHash[0]['json']['contract']['outcome']);

	}//end testTargetHashAloneDecidesSkipVersusUpdate()

	/**
	 * A contract whose last write failed is updated even when nothing changed, and hands on its field hashes.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-sync-generics/specs/flow-sync-steps/spec.md#requirement-a-contract-records-the-last-error-and-a-field-merge-base-req-fss-005
	 */
	public function testAContractWithALastErrorIsNeverSkipped(): void {
		$this->givenOwner();

		$json = ['id' => 'o-1', 'value' => 'same'];
		$hashes = ['title' => hash('sha256', 'T')];
		$payload = [
			'uuid' => 'c-1',
			'originId' => 'o-1',
			'originHash' => $this->hashOf($json),
			'targetId' => 't-1',
			'targetHash' => 'th-1',
			'fieldHashes' => $hashes,
		];

		$this->contractService->method('findAllObjects')->willReturnOnConsecutiveCalls(
			[$this->contractObject(uuid: 'c-1', payload: ($payload + ['lastError' => 'write refused']))],
			[$this->contractObject(uuid: 'c-1', payload: ($payload + ['lastError' => null]))]
		);

		$failed = $this->node->execute(new FlowNodeCall([['json' => $json]], ['synchronization' => 'demo-sync'], $this->context()));
		$cleared = $this->node->execute(new FlowNodeCall([['json' => $json]], ['synchronization' => 'demo-sync'], $this->context()));

		$this->assertSame('update', $failed[0]['json']['contract']['outcome']);
		$this->assertSame($hashes, $failed[0]['json']['contract']['fieldHashes']);
		$this->assertSame('skip', $cleared[0]['json']['contract']['outcome']);
	}//end testAContractWithALastErrorIsNeverSkipped()

	/**
	 * The decision hands on the origin key and URL the contract holds, so a later commit keeps them.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/contract-origin-key-url/specs/flow-sync-steps/spec.md#requirement-a-contract-keeps-the-origin-records-key-and-url-req-fss-008
	 */
	public function testTheDecisionCarriesTheStoredOriginKeyAndUrl(): void {
		$this->givenOwner();

		$json = ['id' => 'o-1', 'value' => 'changed'];
		$payload = [
			'uuid' => 'c-1',
			'originId' => 'o-1',
			'originHash' => 'an-older-hash',
			'targetId' => 't-1',
			'targetHash' => 'th-1',
			'originKey' => 'CX-123',
			'originUrl' => 'https://jira.example/browse/CX-123',
		];
		$this->contractService->method('findAllObjects')->willReturn([$this->contractObject(uuid: 'c-1', payload: $payload)]);

		$out = $this->node->execute(new FlowNodeCall([['json' => $json]], ['synchronization' => 'demo-sync'], $this->context()));

		$this->assertSame('update', $out[0]['json']['contract']['outcome']);
		$this->assertSame('CX-123', $out[0]['json']['contract']['originKey']);
		$this->assertSame('https://jira.example/browse/CX-123', $out[0]['json']['contract']['originUrl']);
	}//end testTheDecisionCarriesTheStoredOriginKeyAndUrl()

	/**
	 * An EMPTY-string `targetHash` is as good as a missing one.
	 *
	 * A contract whose target hash is `''` never completed either, and the
	 * predicate must not read the empty string as "present".
	 *
	 * @return void
	 */
	public function testEmptyTargetHashIsUpdateNotSkip(): void {
		$this->givenOwner();

		$json = ['id' => 'o-1', 'value' => 'same'];

		$this->contractService->method('findAllObjects')->willReturn(
			[
				$this->contractObject(
					uuid: 'c-1',
					payload: [
						'uuid' => 'c-1',
						'originId' => 'o-1',
						'originHash' => $this->hashOf($json),
						'targetId' => 't-1',
						'targetHash' => '',
					]
				),
			]
		);

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => $json]],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		$this->assertSame('update', $out[0]['json']['contract']['outcome']);

	}//end testEmptyTargetHashIsUpdateNotSkip()

	/**
	 * `hashPosition` scopes the hash so volatile siblings cannot force updates.
	 *
	 * @return void
	 */
	public function testHashPositionScopesTheHash(): void {
		$this->givenOwner();

		$this->contractService->method('findAllObjects')->willReturn(
			[
				$this->contractObject(
					uuid: 'c-1',
					payload: [
						'uuid' => 'c-1',
						'originId' => 'o-1',
						'originHash' => $this->hashOf(['x' => 1]),
						'targetId' => 't-1',
						'targetHash' => 'th-1',
					]
				),
			]
		);

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['id' => 'o-1', 'data' => ['x' => 1], 'fetchedAt' => 'just now']]],
			['synchronization' => 'demo-sync', 'hashPosition' => 'data', 'output' => 'decision'],
			$this->context()
		));

		$this->assertSame('skip', $out[0]['json']['decision']['outcome']);
		$this->assertSame($this->hashOf(['x' => 1]), $out[0]['json']['decision']['originHash']);

	}//end testHashPositionScopesTheHash()

	/**
	 * `hashMapping` hashes the mapping's OUTPUT, as the legacy `mapHashObject()`
	 * does: a field the mapping drops cannot force an update, and a contract
	 * whose hash the legacy engine wrote compares equal.
	 *
	 * @return void
	 */
	public function testHashMappingHashesTheMappedValue(): void {
		$this->givenOwner();

		$mapping = new ObjectEntity();
		$mappings = $this->createMock(MappingServiceInterface::class);
		$mappings->expects($this->once())->method('findMapping')->with('tender-hash')->willReturn($mapping);
		$mappings->method('executeMapping')->willReturnCallback(
			static function ($used, array $input) use ($mapping): array {
				TestCase::assertSame($mapping, $used);
				unset($input['daysLeft']);
				return $input;
			}
		);

		$this->contractService->method('findAllObjects')->willReturn(
			[
				$this->contractObject(
					uuid: 'c-1',
					payload: [
						'uuid' => 'c-1',
						'originId' => 'o-1',
						'originHash' => $this->hashOf(['id' => 'o-1', 'x' => 1]),
						'targetId' => 't-1',
						'targetHash' => 'th-1',
					]
				),
			]
		);

		// o-2 is new: its contract is claimed before the write.
		$this->contractService->method('claim')->willReturnArgument(0);

		$out = $this->nodeWith(mappingService: $mappings)->execute(new FlowNodeCall(
			[
				['json' => ['source' => ['id' => 'o-1', 'x' => 1, 'daysLeft' => 6]]],
				['json' => ['source' => ['id' => 'o-2', 'x' => 2, 'daysLeft' => 3]]],
			],
			['synchronization' => 'demo-sync', 'idPosition' => 'source.id', 'hashPosition' => 'source', 'hashMapping' => 'tender-hash'],
			$this->context()
		));

		$this->assertSame('skip', $out[0]['json']['contract']['outcome']);
		$this->assertSame('create', $out[1]['json']['contract']['outcome']);
		$this->assertSame($this->hashOf(['id' => 'o-2', 'x' => 2]), $out[1]['json']['contract']['originHash']);

	}//end testHashMappingHashesTheMappedValue()

	/**
	 * An edited target mapping re-maps an unchanged object: a contract last
	 * checked before the mapping's `updated` decides `update`, one checked
	 * after it still skips.
	 *
	 * @return void
	 */
	public function testAnEditedTargetMappingForcesAnUpdate(): void {
		$this->givenOwner();

		$mapping = new ObjectEntity();
		$mapping->setUpdated(new \DateTime('2026-12-05T12:00:00+00:00'));
		$mappings = $this->createMock(MappingServiceInterface::class);
		$mappings->method('findMapping')->with('tender-map')->willReturn($mapping);

		$contract = static function (string $origin, string $checked): array {
			return [
				'uuid' => 'c-' . $origin,
				'originId' => $origin,
				'targetId' => 't-' . $origin,
				'targetHash' => 'th',
				'sourceLastChecked' => $checked,
			];
		};
		$before = $contract('o-1', '2026-12-05T11:00:00+00:00');
		$after = $contract('o-2', '2026-12-05T13:00:00+00:00');
		$before['originHash'] = $this->hashOf(['id' => 'o-1']);
		$after['originHash'] = $this->hashOf(['id' => 'o-2']);

		$this->contractService->method('findAllObjects')->willReturn(
			[
				$this->contractObject(uuid: 'c-o-1', payload: $before),
				$this->contractObject(uuid: 'c-o-2', payload: $after),
			]
		);

		$out = $this->nodeWith(mappingService: $mappings)->execute(new FlowNodeCall(
			[['json' => ['id' => 'o-1']], ['json' => ['id' => 'o-2']]],
			['synchronization' => 'demo-sync', 'mapping' => 'tender-map'],
			$this->context()
		));

		$this->assertSame('update', $out[0]['json']['contract']['outcome']);
		$this->assertSame('skip', $out[1]['json']['contract']['outcome']);

	}//end testAnEditedTargetMappingForcesAnUpdate()

	/**
	 * A hash mapping that does not resolve fails the step instead of hashing
	 * the raw record, which would stamp `update` on every unchanged row.
	 *
	 * @return void
	 */
	public function testAnUnresolvedHashMappingFailsTheStep(): void {
		$this->givenOwner();

		$mappings = $this->createMock(MappingServiceInterface::class);
		$mappings->method('findMapping')->willReturn(null);
		$this->contractService->expects($this->never())->method('findAllObjects');

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('tender-hash');

		$this->nodeWith(mappingService: $mappings)->execute(new FlowNodeCall(
			[['json' => ['id' => 'o-1']]],
			['synchronization' => 'demo-sync', 'hashMapping' => 'tender-hash'],
			$this->context()
		));

	}//end testAnUnresolvedHashMappingFailsTheStep()

	/**
	 * A page with no usable ids performs no lookup at all.
	 *
	 * @return void
	 */
	public function testPageWithoutIdsPerformsNoLookup(): void {
		$this->givenOwner();

		$this->contractService->expects($this->never())->method('findAllObjects');

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['value' => 'no id']]],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		$this->assertSame([], $out);

	}//end testPageWithoutIdsPerformsNoLookup()

	/**
	 * Another run claimed the same new object first and is still writing it:
	 * the item follows that contract's target and is not written twice.
	 */
	public function testANewObjectClaimedByAnotherRunIsSkippedOnItsTarget(): void {
		$this->givenOwner();
		$this->contractService->method('findAllObjects')->willReturn([]);
		$this->contractService->method('claim')->willReturn(null);
		$this->contractService->method('findObject')->willReturn(
			$this->contractObject(
				uuid: 'c-held',
				payload: [
					'uuid' => 'c-held',
					'originId' => 'o-9',
					'targetId' => 't-held',
					'targetLastAction' => 'claimed',
					'sourceLastChecked' => (new DateTime())->format(DateTime::ATOM),
				]
			)
		);

		$out = $this->node->execute(new FlowNodeCall([['json' => ['id' => 'o-9']]], ['synchronization' => 'demo-sync'], $this->context()));

		$this->assertSame('skip', $out[0]['json']['contract']['outcome']);
		$this->assertSame('t-held', $out[0]['json']['contract']['targetId']);
		$this->assertTrue($out[0]['json']['contract']['heldByOtherRun']);

	}//end testANewObjectClaimedByAnotherRunIsSkippedOnItsTarget()

	/**
	 * A claim left by a run that died long ago is taken over as an update of
	 * the same target, never as a new object.
	 */
	public function testAStaleClaimIsTakenOverOnTheSameTarget(): void {
		$this->givenOwner();
		$this->contractService->method('findAllObjects')->willReturn([]);
		$this->contractService->method('claim')->willReturn(null);
		$this->contractService->method('findObject')->willReturn(
			$this->contractObject(
				uuid: 'c-old',
				payload: [
					'uuid' => 'c-old',
					'originId' => 'o-9',
					'targetId' => 't-old',
					'targetLastAction' => 'claimed',
					'sourceLastChecked' => '2020-01-01T00:00:00+00:00',
				]
			)
		);

		$out = $this->node->execute(new FlowNodeCall([['json' => ['id' => 'o-9']]], ['synchronization' => 'demo-sync'], $this->context()));

		$this->assertSame('update', $out[0]['json']['contract']['outcome']);
		$this->assertSame('t-old', $out[0]['json']['contract']['targetId']);
		$this->assertSame('c-old', $out[0]['json']['contract']['contractUuid']);

	}//end testAStaleClaimIsTakenOverOnTheSameTarget()

	/**
	 * An item whose contract cannot be saved is left out of the write, with
	 * its reason, and the rest of the page goes on.
	 */
	public function testAFailedClaimLeavesOnlyThatItemOut(): void {
		$this->givenOwner();
		$this->contractService->method('findAllObjects')->willReturn([]);
		$this->contractService->method('claim')->willReturnCallback(
			static function (array $contract): array {
				if ($contract['originId'] === 'o-bad') {
					throw new RuntimeException('Incorrect datetime value');
				}

				return $contract;
			}
		);

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['id' => 'o-bad']], ['json' => ['id' => 'o-good']]],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		$this->assertCount(1, $out);
		$this->assertSame('o-good', $out[0]['json']['contract']['originId']);
		$this->assertCount(1, $this->warnings);
		$this->assertStringContainsString('"o-bad"', $this->warnings[0]);
		$this->assertStringContainsString('Incorrect datetime value', $this->warnings[0]);

	}//end testAFailedClaimLeavesOnlyThatItemOut()

	/**
	 * A run that leaves an item with an origin id out holds its cursor, so the next poll reads it again.
	 *
	 * An item without an origin id holds nothing: it could never be read back,
	 * and holding for it would stop the synchronization for good. A dry run holds nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
	 */
	public function testALeftOutItemHoldsTheRunsCursor(): void {
		$this->givenOwner();
		$this->contractService->method('findAllObjects')->willReturn([]);
		$this->contractService->method('claim')->willReturnCallback(
			static function (array $contract): array {
				if ($contract['originId'] === 'o-bad') {
					throw new RuntimeException('not found in the object index');
				}

				return $contract;
			}
		);
		$saved = [];
		$node = $this->nodeWith(mappingService: null, cursorHold: $this->cursorHold(saved: $saved));
		$run = [FlowNodeSupport::RUN_CONTEXT_KEY => 'run-7'] + $this->context();

		$node->execute(new FlowNodeCall([['json' => ['name' => 'no id']], ['json' => ['id' => 'o-good']]], ['synchronization' => 'demo-sync'], $run));
		$this->assertSame([], $saved, 'an id-less item holds nothing');

		$node->execute(new FlowNodeCall([['json' => ['id' => 'o-bad']]], ['synchronization' => 'demo-sync'], ['dryRun' => true] + $run));
		$this->assertSame([], $saved, 'a dry run holds nothing');

		$node->execute(new FlowNodeCall([['json' => ['id' => 'o-bad']], ['json' => ['id' => 'o-good']]], ['synchronization' => 'demo-sync'], $run));
		$this->assertCount(1, $saved);
		$this->assertSame('run-7', $saved[0]['pendingCursorRun']);
		$this->assertSame(['@held' => ['held' => true]], $saved[0]['pendingCursor']);

	}//end testALeftOutItemHoldsTheRunsCursor()

	/**
	 * A cursor hold over a synchronization store that records every save.
	 *
	 * @param array $saved The saved synchronization data, by reference.
	 *
	 * @return ContractCursorHold The hold.
	 */
	private function cursorHold(array &$saved): ContractCursorHold {
		$synchronization = new ObjectEntity();
		$synchronization->setUuid('sync-uuid');
		$synchronization->setObject(['slug' => 'demo-sync', 'syncMode' => 'incremental']);
		$service = $this->createMock(SynchronizationServiceInterface::class);
		$service->method('getSynchronization')->willReturn($synchronization);
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('saveObject')->willReturnCallback(
			static function ($object) use (&$saved, $synchronization): ObjectEntity {
				$saved[] = $object;
				return $synchronization;
			}
		);

		return new ContractCursorHold(service: $service, ledger: new IncrementalCursorLedger(objectService: $objects));

	}//end cursorHold()

	/**
	 * On one page, an item without an origin id and an item whose contract cannot be
	 * claimed are both left out of the write, each with its reason in the log, and the
	 * remaining item goes on to the write.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-an-item-the-flow-cannot-secure-is-not-written
	 */
	public function testItemsTheFlowCannotSecureAreLeftOutWithTheirReasonAndTheRestIsWritten(): void {
		$this->givenOwner();
		$this->contractService->method('findAllObjects')->willReturn([]);
		$claimed = [];
		$this->contractService->method('claim')->willReturnCallback(
			static function (array $contract) use (&$claimed): array {
				if ($contract['originId'] === 'o-unsaveable') {
					throw new RuntimeException('Deadlock found when trying to get lock');
				}

				$claimed[] = $contract['originId'];

				return $contract;
			}
		);

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['name' => 'no id here']], ['json' => ['id' => 'o-unsaveable']], ['json' => ['id' => 'o-good']]],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		$this->assertCount(1, $out, 'only the item that could be secured reaches the write');
		$this->assertSame('o-good', $out[0]['json']['contract']['originId']);
		$this->assertSame(['o-good'], $claimed, 'no contract is claimed for the id-less item');
		$this->assertCount(2, $this->warnings, 'each left-out item is logged');
		$this->assertStringContainsString('Item left out of the write', $this->warnings[0]);
		$this->assertStringContainsString('no id at the configured id position', $this->warnings[0]);
		$this->assertStringContainsString('"o-unsaveable"', $this->warnings[1]);
		$this->assertStringContainsString('Deadlock found when trying to get lock', $this->warnings[1]);
	}//end testItemsTheFlowCannotSecureAreLeftOutWithTheirReasonAndTheRestIsWritten()

	/**
	 * A contract without a target uuid gets one saved into it before the write.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-the-flow-steps-claim-the-contract-before-the-write
	 */
	public function testAContractWithoutTargetGetsOneBeforeTheWrite(): void {
		$this->givenOwner();
		$this->contractService->method('findAllObjects')->willReturn(
			[$this->contractObject(uuid: 'c-1', payload: ['uuid' => 'c-1', 'originId' => 'o-1', 'originHash' => 'old'])]
		);
		$persisted = [];
		$this->contractService->expects($this->once())->method('persist')->willReturnCallback(
			static function (array $contract) use (&$persisted): array {
				$persisted[] = $contract;
				return $contract;
			}
		);

		$out = $this->node->execute(new FlowNodeCall([['json' => ['id' => 'o-1']]], ['synchronization' => 'demo-sync'], $this->context()));

		$this->assertSame('update', $out[0]['json']['contract']['outcome']);
		$this->assertTrue(Uuid::isValid($out[0]['json']['contract']['targetId']));
		$this->assertSame($persisted[0]['targetId'], $out[0]['json']['contract']['targetId']);
		$this->assertSame('c-1', $out[0]['json']['contract']['contractUuid']);

	}//end testAContractWithoutTargetGetsOneBeforeTheWrite()

	/**
	 * A run context naming an owner and a step.
	 *
	 * @return array<string, mixed> The context.
	 */
	private function context(): array {
		return ['triggeredBy' => 'alice', 'stepId' => 'step-contract'];
	}//end context()

	/**
	 * Make the user manager resolve the run owner.
	 *
	 * @return IUser The owner double.
	 */
	private function givenOwner(): IUser {
		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('alice');
		$this->userManager->method('get')->willReturn($owner);

		return $owner;
	}//end givenOwner()

	/**
	 * Build a contract ObjectEntity carrying the given payload.
	 *
	 * A real entity rather than a mock: `jsonSerialize()` merges the payload
	 * with entity metadata, and the node reads THAT shape.
	 *
	 * @param string $uuid The contract uuid.
	 * @param array $payload The contract payload.
	 *
	 * @return ObjectEntity The contract object.
	 */
	private function contractObject(string $uuid, array $payload): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($payload);

		return $entity;
	}//end contractObject()

	/**
	 * The node's hash recipe: md5 over a serialised, recursively key-sorted copy.
	 *
	 * @param array $json The hash input.
	 *
	 * @return string The expected origin hash.
	 */
	private function hashOf(array $json): string {
		$sort = static function (array $value) use (&$sort): array {
			ksort($value);
			foreach (array_keys($value) as $key) {
				if (is_array($value[$key]) === true) {
					$value[$key] = $sort($value[$key]);
				}
			}

			return $value;
		};

		return md5(serialize($sort($json)));
	}//end hashOf()

	/**
	 * `matchByOriginIdOnly` drops the synchronization from the lookup, as the
	 * legacy `findContractByOriginIdOnly` does (#1968).
	 *
	 * @return void
	 */
	public function testMatchByOriginIdOnlyLooksAcrossSynchronizations(): void {
		$this->givenOwner();

		$filtersSeen = [];
		$this->contractService->method('findAllObjects')->willReturnCallback(
			function (array $filters) use (&$filtersSeen): array {
				$filtersSeen[] = $filters;

				return [
					$this->contractObject(
						uuid: 'c-other',
						payload: ['uuid' => 'c-other', 'originId' => 'o-1', 'originHash' => 'stale', 'targetId' => 't-1', 'targetHash' => 'th-1']
					),
				];
			}
		);

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['id' => 'o-1', 'value' => 'new']]],
			['synchronization' => 'demo-sync', 'matchByOriginIdOnly' => true],
			$this->context()
		));

		$this->assertSame([['originId' => ['o-1']]], $filtersSeen);
		$this->assertSame('update', $out[0]['json']['contract']['outcome']);
		$this->assertSame('c-other', $out[0]['json']['contract']['contractUuid']);

	}//end testMatchByOriginIdOnlyLooksAcrossSynchronizations()

	/**
	 * `matchByOriginIdOnly` is a literal boolean.
	 *
	 * @return void
	 */
	public function testMatchByOriginIdOnlyMustBeABoolean(): void {
		$this->node->validateConfig(['synchronization' => 'demo-sync', 'matchByOriginIdOnly' => false]);

		$this->expectException(\UnexpectedValueException::class);
		$this->node->validateConfig(['synchronization' => 'demo-sync', 'matchByOriginIdOnly' => 'yes']);

	}//end testMatchByOriginIdOnlyMustBeABoolean()
}//end class
