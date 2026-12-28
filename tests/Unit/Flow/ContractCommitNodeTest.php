<?php

/**
 * Unit tests for ContractCommitNode (`openconnector.contract-commit`).
 *
 * The core semantics under test: `skip` / `invalid` / undecided items pass
 * through untouched, `create` and `update` build correctly-stamped contract
 * payloads, the whole page persists in ONE `persistBulk()` call — none at all
 * for an empty batch — and an `update` without its contract uuid follows the
 * step's `onError` policy instead of quietly creating a duplicate.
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

use OCA\Integriq\Flow\ContractCommitNode;
use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowNodeSupport;
use OCA\Integriq\Flow\FlowOwner;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\FlowStepReport;
use OCA\OpenRegister\Service\Flow\IFlowWriteSimulation;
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
use UnexpectedValueException;

/**
 * Tests for the contract-commit flow node.
 */
class ContractCommitNodeTest extends TestCase {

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
	 * @var ContractCommitNode
	 */
	private ContractCommitNode $node;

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

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('imagePath')->willReturn('/apps/integriq/img/flow-synchronization-run.svg');

		$this->node = new ContractCommitNode(
			synchronizationContractService: $this->contractService,
			flowOwner: new FlowOwner(
				userManager: $this->userManager,
				userSession: $this->createMock(IUserSession::class),
				l10n: $l10n
			),
			l10n: $l10n,
			urlGenerator: $urlGenerator,
			logger: $this->createMock(LoggerInterface::class)
		);

	}//end setUp()

	/**
	 * The palette metadata is present and app-namespaced.
	 *
	 * @return void
	 */
	public function testPaletteMetadata(): void {
		$this->assertSame('openconnector.contract-commit', $this->node->getId());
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
			[
				'synchronization',
				'contractPosition',
				'targetIdPosition',
				'targetHashPosition',
				'notePosition',
				'fieldHashesPosition',
				'originKeyPosition',
				'originUrlPosition',
				'onError',
			],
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

		$this->node->validateConfig([]);

	}//end testValidateRejectsMissingSynchronization()

	/**
	 * An empty decision path is rejected at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsEmptyContractPosition(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/contractPosition/');

		$this->node->validateConfig(['synchronization' => 'demo-sync', 'contractPosition' => ' ']);

	}//end testValidateRejectsEmptyContractPosition()

	/**
	 * An empty input list persists nothing and returns nothing.
	 *
	 * @return void
	 */
	public function testEmptyInputCommitsNothing(): void {
		$this->contractService->expects($this->never())->method('persistBulk');

		$this->assertSame([], $this->node->execute(new FlowNodeCall([], ['synchronization' => 'demo-sync'], $this->context())));

	}//end testEmptyInputCommitsNothing()

	/**
	 * A failed bulk upsert raises — a half-persisted page must never report
	 * itself committed.
	 *
	 * @return void
	 */
	public function testFailedBulkUpsertRaises(): void {
		$this->givenOwner();

		$this->contractService->method('persistBulk')
			->willThrowException(new RuntimeException('database gone'));

		// The bulk call fails, so does the retry of the one contract; under the
		// default `stop` policy the step raises, naming the source object.
		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessageMatches('/"o-1".*could not be committed: database gone/');

		$this->node->execute(new FlowNodeCall(
			[
				[
					'json' => [
						'uuid' => 'obj-1',
						'contract' => ['outcome' => 'create', 'originId' => 'o-1', 'originHash' => 'h-1'],
					],
				],
			],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

	}//end testFailedBulkUpsertRaises()

	/**
	 * A failed bulk commit no longer fails the page: the contracts are retried
	 * one by one, the rest of the page commits, and only the contract that
	 * still fails is stamped with its reason.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-a-failed-contract-commit-does-not-stop-the-page
	 */
	public function testAFailedBulkCommitRetriesPerContractAndContinues(): void {
		$this->givenOwner();

		$calls = [];
		$this->contractService->method('persistBulk')->willReturnCallback(
			static function (array $contracts) use (&$calls): array {
				$calls[] = count($contracts);
				if (count($contracts) > 1 || $contracts[0]['originId'] === 'o-2') {
					throw new RuntimeException('Incorrect datetime value');
				}

				return $contracts;
			}
		);

		$out = $this->node->execute(new FlowNodeCall(
			[
				['json' => ['uuid' => 'obj-1', 'contract' => ['outcome' => 'create', 'originId' => 'o-1', 'originHash' => 'h-1', 'contractUuid' => 'c-1']]],
				['json' => ['uuid' => 'obj-2', 'contract' => ['outcome' => 'create', 'originId' => 'o-2', 'originHash' => 'h-2', 'contractUuid' => 'c-2']]],
			],
			['synchronization' => 'demo-sync', 'onError' => 'continue'],
			$this->context()
		));

		$this->assertSame([2, 1, 1], $calls);
		$this->assertTrue($out[0]['json']['contract']['committed']);
		$this->assertSame('c-1', $out[0]['json']['contract']['contractUuid']);
		$this->assertArrayNotHasKey('committed', $out[1]['json']['contract']);
		$this->assertStringContainsString('"o-2"', $out[1]['json'][FlowNodeSupport::ERROR_KEY]['message']);
		$this->assertStringContainsString('Incorrect datetime value', $out[1]['json'][FlowNodeSupport::ERROR_KEY]['message']);

	}//end testAFailedBulkCommitRetriesPerContractAndContinues()

	/**
	 * A create commits the contract the match step claimed, not a new one.
	 *
	 * @return void
	 */
	/**
	 * Without a written uuid (the write was skipped) the planned target is kept.
	 *
	 * @return void
	 */
	public function testThePlannedTargetIsKeptWhenNothingWasWritten(): void {
		$this->givenOwner();

		$batches = [];
		$this->contractService->method('persistBulk')->willReturnCallback(
			static function (array $contracts) use (&$batches): array {
				$batches[] = $contracts;
				return $contracts;
			}
		);

		$this->node->execute(new FlowNodeCall(
			[['json' => ['contract' => ['outcome' => 'update', 'originId' => 'o-1', 'originHash' => 'h-1', 'contractUuid' => 'c-1', 'targetId' => 't-1']]]],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		$this->assertSame('t-1', $batches[0][0]['targetId']);

	}//end testThePlannedTargetIsKeptWhenNothingWasWritten()

	/**
	 * An item the write failed on is not committed: its contract stays claimed
	 * so the next run retries it, and its error reaches the run log unchanged.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-an-item-an-earlier-step-failed-on-is-not-committed
	 */
	public function testAnItemAnEarlierStepFailedOnIsNotCommitted(): void {
		$this->givenOwner();

		$batches = [];
		$this->contractService->method('persistBulk')->willReturnCallback(
			static function (array $contracts) use (&$batches): array {
				$batches[] = $contracts;
				return $contracts;
			}
		);

		$error = ['step' => 'write', 'message' => 'invalid object'];
		$items = $this->node->execute(new FlowNodeCall(
			[
				['json' => ['contract' => ['outcome' => 'create', 'originId' => 'o-1', 'originHash' => 'h-1', 'contractUuid' => 'c-1', 'targetId' => 't-1'], '__error' => $error]],
				['json' => ['contract' => ['outcome' => 'create', 'originId' => 'o-2', 'originHash' => 'h-2', 'contractUuid' => 'c-2', 'targetId' => 't-2']]],
			],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		// The failed item records its error on its claimed contract, without
		// any hash, so the next run neither skips it nor loses its target id.
		$this->assertCount(2, $batches[0]);
		$byUuid = array_column($batches[0], null, 'uuid');
		$this->assertSame('invalid object', $byUuid['c-1']['lastError']);
		$this->assertSame('t-1', $byUuid['c-1']['targetId']);
		$this->assertSame('o-1', $byUuid['c-1']['originId']);
		$this->assertArrayNotHasKey('originHash', $byUuid['c-1']);
		$this->assertArrayNotHasKey('targetHash', $byUuid['c-1']);
		$this->assertNotEmpty($byUuid['c-1']['lastErrorAt']);

		// The written item is committed and its error is cleared.
		$this->assertSame('h-2', $byUuid['c-2']['originHash']);
		$this->assertNull($byUuid['c-2']['lastError']);
		$this->assertNull($byUuid['c-2']['lastErrorAt']);

		$this->assertCount(2, $items);
		$this->assertSame($error, $items[0]['json']['__error']);
		$this->assertArrayNotHasKey('committed', $items[0]['json']['contract']);

	}//end testAnItemAnEarlierStepFailedOnIsNotCommitted()

	/**
	 * A refused item is not committed; its reason becomes the contract's lastError.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-a-refused-item-reaches-the-contracts-last-error-req-fng-004
	 */
	public function testARejectedItemRecordsItsReasonAsTheLastError(): void {
		$this->givenOwner();

		$batches = [];
		$this->contractService->method('persistBulk')->willReturnCallback(
			static function (array $contracts) use (&$batches): array {
				$batches[] = $contracts;
				return $contracts;
			}
		);

		$items = $this->node->execute(new FlowNodeCall(
			[
				['json' => ['contract' => ['outcome' => 'update', 'originId' => 'o-1', 'originHash' => 'h-1', 'contractUuid' => 'c-1', 'targetId' => 't-1'], '_rejected' => ['reason' => 'no project key', 'mapping' => 'm', 'step' => 's']]],
				['json' => ['contract' => ['outcome' => 'create', 'originId' => 'o-2', 'originHash' => 'h-2', 'contractUuid' => 'c-2', 'targetId' => 't-2'], '_rejected' => []]],
			],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		$byUuid = array_column($batches[0], null, 'uuid');
		$this->assertSame('Rejected: no project key', $byUuid['c-1']['lastError']);
		$this->assertArrayNotHasKey('originHash', $byUuid['c-1'], 'a refused item is never recorded as unchanged');
		$this->assertSame('t-1', $byUuid['c-1']['targetId']);
		$this->assertSame('Rejected without a reason.', $byUuid['c-2']['lastError']);
		$this->assertArrayNotHasKey('committed', $items[0]['json']['contract']);

	}//end testARejectedItemRecordsItsReasonAsTheLastError()

	/**
	 * A failed item without a claimed contract has nothing to record on; a skip records nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-sync-generics/specs/flow-sync-steps/spec.md#requirement-a-contract-records-the-last-error-and-a-field-merge-base-req-fss-005
	 */
	public function testAFailureWithoutAContractRecordsNothing(): void {
		$this->givenOwner();

		$batches = [];
		$this->contractService->method('persistBulk')->willReturnCallback(
			static function (array $contracts) use (&$batches): array {
				$batches[] = $contracts;
				return $contracts;
			}
		);

		$report = new FlowStepReport();
		$this->node->execute(new FlowNodeCall(
			[
				['json' => ['contract' => ['outcome' => 'create', 'originId' => 'o-1'], '__error' => ['message' => 'x']]],
				['json' => ['contract' => ['outcome' => 'skip', 'originId' => 'o-2', 'contractUuid' => 'c-2'], '__error' => ['message' => 'y']]],
			],
			['synchronization' => 'demo-sync'],
			$this->context() + [FlowStepReport::CONTEXT_KEY => $report]
		));

		$this->assertSame([], $batches);
		$this->assertSame(['commit' => ['committed' => 0, 'skipped' => 2, 'failed' => 0, 'errorsRecorded' => 0]], $report->take());
	}//end testAFailureWithoutAContractRecordsNothing()

	/**
	 * The note and the field hashes travel from the decision, or from configured paths, onto the contract.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-sync-generics/specs/flow-sync-steps/spec.md#requirement-a-contract-records-the-last-error-and-a-field-merge-base-req-fss-005
	 */
	public function testNoteAndFieldHashesAreStored(): void {
		$this->givenOwner();

		$batches = [];
		$this->contractService->method('persistBulk')->willReturnCallback(
			static function (array $contracts) use (&$batches): array {
				$batches[] = $contracts;
				return $contracts;
			}
		);

		$hashes = ['title' => hash('sha256', 'A'), 'body' => hash('sha256', 'B')];
		$this->node->execute(new FlowNodeCall(
			[
				['json' => ['uuid' => 'obj-1', 'contract' => ['outcome' => 'update', 'originId' => 'o-1', 'originHash' => 'h', 'contractUuid' => 'c-1', 'note' => 'identifier kept', 'fieldHashes' => $hashes]]],
				['json' => ['uuid' => 'obj-2', 'contract' => ['outcome' => 'create', 'originId' => 'o-2', 'originHash' => 'h', 'contractUuid' => 'c-2', 'note' => '  ']]],
			],
			['synchronization' => 'demo-sync'],
			$this->context()
		));
		$byUuid = array_column($batches[0], null, 'uuid');
		$this->assertSame('identifier kept', $byUuid['c-1']['note']);
		$this->assertSame($hashes, $byUuid['c-1']['fieldHashes']);
		$this->assertArrayNotHasKey('note', $byUuid['c-2']);
		$this->assertArrayNotHasKey('fieldHashes', $byUuid['c-2']);

		$batches = [];
		$this->node->execute(new FlowNodeCall(
			[['json' => ['uuid' => 'obj-1', 'write' => ['note' => 'kept 2026-4899', 'hashes' => $hashes], 'contract' => ['outcome' => 'update', 'originId' => 'o-1', 'originHash' => 'h', 'contractUuid' => 'c-1']]]],
			['synchronization' => 'demo-sync', 'notePosition' => 'write.note', 'fieldHashesPosition' => 'write.hashes'],
			$this->context()
		));
		$this->assertSame('kept 2026-4899', $batches[0][0]['note']);
		$this->assertSame($hashes, $batches[0][0]['fieldHashes']);

		// contract-merge's result on the item wins over the stored base in the decision.
		$merged = ['title' => hash('sha256', 'A2')];
		$batches = [];
		$this->node->execute(new FlowNodeCall(
			[['json' => ['uuid' => 'obj-1', '_merge' => ['fieldHashes' => $merged], 'contract' => ['outcome' => 'update', 'originId' => 'o-1', 'originHash' => 'h', 'contractUuid' => 'c-1', 'fieldHashes' => $hashes]]]],
			['synchronization' => 'demo-sync'],
			$this->context()
		));
		$this->assertSame($merged, $batches[0][0]['fieldHashes']);
	}//end testNoteAndFieldHashesAreStored()

	/**
	 * The origin record's key and URL are read from the configured paths onto the contract.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/contract-origin-key-url/specs/flow-sync-steps/spec.md#requirement-a-contract-keeps-the-origin-records-key-and-url-req-fss-008
	 */
	public function testOriginKeyAndUrlAreReadFromTheirPaths(): void {
		$batches = $this->commitCapturing(
			[['json' => ['uuid' => 'obj-1', 'issue' => ['key' => ' CX-123 ', 'url' => 'https://jira.example/browse/CX-123'], 'contract' => ['outcome' => 'create', 'originId' => '10001', 'originHash' => 'h', 'contractUuid' => 'c-1']]]],
			['synchronization' => 'jira-issues', 'originKeyPosition' => 'issue.key', 'originUrlPosition' => 'issue.url']
		);

		$this->assertSame('CX-123', $batches[0][0]['originKey']);
		$this->assertSame('https://jira.example/browse/CX-123', $batches[0][0]['originUrl']);
		$this->assertSame('10001', $batches[0][0]['originId']);
	}//end testOriginKeyAndUrlAreReadFromTheirPaths()

	/**
	 * A path that reads nothing keeps the key and URL the contract already holds.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/contract-origin-key-url/specs/flow-sync-steps/spec.md#requirement-a-contract-keeps-the-origin-records-key-and-url-req-fss-008
	 */
	public function testAStoredOriginKeyAndUrlAreKept(): void {
		$stored = ['outcome' => 'update', 'originId' => '10001', 'originHash' => 'h', 'contractUuid' => 'c-1', 'originKey' => 'CX-123', 'originUrl' => 'https://jira.example/browse/CX-123'];

		$withEmptyPath = $this->commitCapturing(
			[['json' => ['uuid' => 'obj-1', 'issue' => ['key' => ''], 'contract' => $stored]]],
			['synchronization' => 'jira-issues', 'originKeyPosition' => 'issue.key', 'originUrlPosition' => 'issue.missing']
		);
		$this->assertSame('CX-123', $withEmptyPath[0][0]['originKey']);
		$this->assertSame('https://jira.example/browse/CX-123', $withEmptyPath[0][0]['originUrl']);
	}//end testAStoredOriginKeyAndUrlAreKept()

	/**
	 * A step without the new options keeps the key and URL the contract already holds.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/contract-origin-key-url/specs/flow-sync-steps/spec.md#requirement-a-contract-keeps-the-origin-records-key-and-url-req-fss-008
	 */
	public function testAStepWithoutTheOptionsKeepsTheStoredKeyAndUrl(): void {
		$stored = ['outcome' => 'update', 'originId' => '10001', 'originHash' => 'h', 'contractUuid' => 'c-1', 'originKey' => 'CX-123', 'originUrl' => 'https://jira.example/browse/CX-123'];

		$withoutPaths = $this->commitCapturing(
			[['json' => ['uuid' => 'obj-1', 'contract' => $stored]]],
			['synchronization' => 'jira-issues']
		);
		$this->assertSame('CX-123', $withoutPaths[0][0]['originKey']);
		$this->assertSame('https://jira.example/browse/CX-123', $withoutPaths[0][0]['originUrl']);
	}//end testAStepWithoutTheOptionsKeepsTheStoredKeyAndUrl()

	/**
	 * A step without the new options, on a contract without a key or URL, writes neither.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/contract-origin-key-url/specs/flow-sync-steps/spec.md#requirement-a-contract-keeps-the-origin-records-key-and-url-req-fss-008
	 */
	public function testNoOriginLinkWithoutPathsOrStoredValues(): void {
		$batches = $this->commitCapturing(
			[['json' => ['uuid' => 'obj-1', 'contract' => ['outcome' => 'create', 'originId' => 'o-1', 'originHash' => 'h', 'contractUuid' => 'c-1']]]],
			['synchronization' => 'demo-sync']
		);

		$this->assertArrayNotHasKey('originKey', $batches[0][0]);
		$this->assertArrayNotHasKey('originUrl', $batches[0][0]);
	}//end testNoOriginLinkWithoutPathsOrStoredValues()

	/**
	 * A blank origin key path is refused, like the other paths.
	 *
	 * @return void
	 */
	public function testABlankOriginKeyPathIsRefused(): void {
		$this->expectException(\UnexpectedValueException::class);
		$this->node->validateConfig(config: ['synchronization' => 'demo-sync', 'originKeyPosition' => ' ']);
	}//end testABlankOriginKeyPathIsRefused()

	/**
	 * Run the node on the items and return the batches it handed to the bulk upsert.
	 *
	 * @param array<int, array<string, mixed>> $items  The input items.
	 * @param array<string, mixed>             $config The step's configuration.
	 *
	 * @return array<int, array<int, array<string, mixed>>> The batches, in call order.
	 */
	private function commitCapturing(array $items, array $config): array {
		$this->givenOwner();

		$batches = [];
		$this->contractService->method('persistBulk')->willReturnCallback(
			static function (array $contracts) use (&$batches): array {
				$batches[] = $contracts;
				return $contracts;
			}
		);

		$this->node->execute(new FlowNodeCall($items, $config, $this->context()));

		return $batches;
	}//end commitCapturing()

	/**
	 * A blank note or field-hashes path is refused, like the other paths.
	 *
	 * @return void
	 */
	public function testABlankNotePathIsRefused(): void {
		$this->expectException(\UnexpectedValueException::class);
		$this->node->validateConfig(config: ['synchronization' => 'demo-sync', 'notePosition' => ' ']);
	}//end testABlankNotePathIsRefused()

	public function testACreateCommitsTheClaimedContract(): void {
		$this->givenOwner();

		$batches = [];
		$this->contractService->method('persistBulk')->willReturnCallback(
			static function (array $contracts) use (&$batches): array {
				$batches[] = $contracts;
				return $contracts;
			}
		);

		$this->node->execute(new FlowNodeCall(
			[['json' => ['uuid' => 'obj-1', 'contract' => ['outcome' => 'create', 'originId' => 'o-1', 'originHash' => 'h-1', 'contractUuid' => 'c-claimed', 'targetId' => 't-1']]]],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		$this->assertSame('c-claimed', $batches[0][0]['uuid']);
		// The uuid the object was written under wins over the planned one, so
		// an OpenRegister that still inserts under a random uuid cannot leave
		// the contract pointing at an object that does not exist.
		$this->assertSame('obj-1', $batches[0][0]['targetId']);
		$this->assertSame('created', $batches[0][0]['targetLastAction']);

	}//end testACreateCommitsTheClaimedContract()

	/**
	 * Custom positions are honoured, and a create with no written uuid anywhere
	 * commits a null targetId rather than an empty string.
	 *
	 * @return void
	 */
	public function testCustomPositionsAndMissingTargetId(): void {
		$this->givenOwner();

		$batches = [];
		$this->contractService->expects($this->once())
			->method('persistBulk')
			->willReturnCallback(
				static function (array $contracts) use (&$batches): array {
					$batches[] = $contracts;

					return $contracts;
				}
			);

		$out = $this->node->execute(new FlowNodeCall(
			[
				[
					'json' => [
						'written' => ['id' => 'obj-9'],
						'decision' => ['outcome' => 'create', 'originId' => 'o-1', 'originHash' => 'h-1'],
					],
				],
				[
					'json' => [
						'decision' => ['outcome' => 'create', 'originId' => 'o-2', 'originHash' => 'h-2'],
					],
				],
			],
			[
				'synchronization' => 'demo-sync',
				'contractPosition' => 'decision',
				'targetIdPosition' => 'written.id',
			],
			$this->context()
		));

		$this->assertCount(1, $batches);
		$this->assertSame('obj-9', $batches[0][0]['targetId']);
		$this->assertNull($batches[0][1]['targetId']);
		$this->assertSame('created', $batches[0][1]['targetLastAction']);

		$this->assertTrue($out[0]['json']['decision']['committed']);
		$this->assertTrue($out[1]['json']['decision']['committed']);
		$this->assertArrayNotHasKey('contract', $out[0]['json']);

	}//end testCustomPositionsAndMissingTargetId()

	/**
	 * Creates and updates commit in ONE bulk call; skips pass through untouched.
	 *
	 * @return void
	 */
	public function testCommitsThePageInOneBulkCall(): void {
		$this->givenOwner();

		$batches = [];
		$this->contractService->expects($this->once())
			->method('persistBulk')
			->willReturnCallback(
				static function (array $contracts) use (&$batches): array {
					$batches[] = $contracts;

					return $contracts;
				}
			);

		$out = $this->node->execute(new FlowNodeCall(
			[
				[
					'json' => [
						'uuid' => 'obj-1',
						'contract' => ['outcome' => 'create', 'originId' => 'o-1', 'originHash' => 'h-1'],
					],
				],
				[
					'json' => [
						'uuid' => 'obj-2',
						'contract' => [
							'outcome' => 'update',
							'originId' => 'o-2',
							'originHash' => 'h-2',
							'contractUuid' => 'c-2',
							'targetId' => 't-2',
						],
					],
				],
				[
					'json' => [
						'uuid' => 'obj-3',
						'contract' => ['outcome' => 'skip', 'originId' => 'o-3', 'originHash' => 'h-3'],
					],
				],
				['json' => ['uuid' => 'obj-4']],
			],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		$this->assertCount(1, $batches);
		$this->assertCount(2, $batches[0]);

		$create = $batches[0][0];
		$this->assertNotSame('', (string)$create['uuid']);
		$this->assertSame('demo-sync', $create['synchronizationId']);
		$this->assertSame('o-1', $create['originId']);
		$this->assertSame('h-1', $create['originHash']);
		$this->assertSame('obj-1', $create['targetId']);
		$this->assertSame('created', $create['targetLastAction']);
		$this->assertNotSame('', (string)$create['sourceLastChecked']);
		$this->assertNotSame('', (string)$create['sourceLastSynced']);
		$this->assertNotSame('', (string)$create['targetLastSynced']);

		$update = $batches[0][1];
		$this->assertSame('c-2', $update['uuid']);
		// The written uuid wins over the decision's planned target.
		$this->assertSame('obj-2', $update['targetId']);
		$this->assertSame('updated', $update['targetLastAction']);

		$this->assertCount(4, $out);
		$this->assertTrue($out[0]['json']['contract']['committed']);
		$this->assertSame($create['uuid'], $out[0]['json']['contract']['contractUuid']);
		$this->assertTrue($out[1]['json']['contract']['committed']);
		$this->assertSame('c-2', $out[1]['json']['contract']['contractUuid']);
		$this->assertArrayNotHasKey('committed', $out[2]['json']['contract']);
		$this->assertArrayNotHasKey('contract', $out[3]['json']);

	}//end testCommitsThePageInOneBulkCall()

	/**
	 * The same page reports its committed/skipped/failed tally onto the run log.
	 *
	 * Mirrors ContractSweepNodeTest's assertion of the context's report handle:
	 * the counts go through `FlowStepReport`, never the emitted items, so a
	 * flow run's Logs tab shows them independently of what any single item's
	 * `json.contract` carries.
	 *
	 * `skipped` is one bucket for three different reasons an item was never
	 * committable (a deliberate `skip`, an `invalid` outcome, and no decision
	 * at all, obj-3/obj-5/obj-4 below) by design, per `commitCounts()`'s own
	 * docblock: this test pins all three into the same count rather than
	 * expecting them split out.
	 *
	 * @return void
	 */
	public function testReportsCommittedAndSkippedCounts(): void {
		$this->givenOwner();

		$this->contractService->method('persistBulk')->willReturnArgument(0);

		$report = new FlowStepReport();
		$this->node->execute(new FlowNodeCall(
			[
				[
					'json' => [
						'uuid' => 'obj-1',
						'contract' => ['outcome' => 'create', 'originId' => 'o-1', 'originHash' => 'h-1'],
					],
				],
				[
					'json' => [
						'uuid' => 'obj-2',
						'contract' => [
							'outcome' => 'update',
							'originId' => 'o-2',
							'originHash' => 'h-2',
							'contractUuid' => 'c-2',
							'targetId' => 't-2',
						],
					],
				],
				['json' => ['uuid' => 'obj-3', 'contract' => ['outcome' => 'skip', 'originId' => 'o-3', 'originHash' => 'h-3']]],
				['json' => ['uuid' => 'obj-4']],
				['json' => ['uuid' => 'obj-5', 'contract' => ['outcome' => 'invalid', 'originId' => 'o-5', 'originHash' => 'h-5']]],
			],
			['synchronization' => 'demo-sync'],
			$this->context() + [FlowStepReport::CONTEXT_KEY => $report]
		));

		$this->assertSame(
			['commit' => ['committed' => 2, 'skipped' => 3, 'failed' => 0, 'errorsRecorded' => 0]],
			$report->take()
		);
	}//end testReportsCommittedAndSkippedCounts()

	/**
	 * A page of skips makes no service call and passes every item through.
	 *
	 * @return void
	 */
	public function testEmptyBatchMakesNoServiceCall(): void {
		$this->givenOwner();

		$this->contractService->expects($this->never())->method('persistBulk');

		$out = $this->node->execute(new FlowNodeCall(
			[
				['json' => ['uuid' => 'obj-1', 'contract' => ['outcome' => 'skip']]],
				['json' => ['uuid' => 'obj-2', 'contract' => ['outcome' => 'invalid']]],
			],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		$this->assertCount(2, $out);
		$this->assertArrayNotHasKey('committed', $out[0]['json']['contract']);
		$this->assertArrayNotHasKey('committed', $out[1]['json']['contract']);

	}//end testEmptyBatchMakesNoServiceCall()

	/**
	 * An update without its contract uuid raises under the default `stop`.
	 *
	 * @return void
	 */
	public function testUpdateWithoutContractUuidRaisesUnderStop(): void {
		$this->givenOwner();

		$this->contractService->expects($this->never())->method('persistBulk');

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessageMatches('/duplicate/');

		$this->node->execute(new FlowNodeCall(
			[['json' => ['uuid' => 'obj-1', 'contract' => ['outcome' => 'update', 'originId' => 'o-1']]]],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

	}//end testUpdateWithoutContractUuidRaisesUnderStop()

	/**
	 * Under `continue` that same item carries error state while the rest commit.
	 *
	 * @return void
	 */
	public function testUpdateWithoutContractUuidContinuesWithErrorState(): void {
		$this->givenOwner();

		$batches = [];
		$this->contractService->expects($this->once())
			->method('persistBulk')
			->willReturnCallback(
				static function (array $contracts) use (&$batches): array {
					$batches[] = $contracts;

					return $contracts;
				}
			);

		$out = $this->node->execute(new FlowNodeCall(
			[
				['json' => ['uuid' => 'obj-1', 'contract' => ['outcome' => 'update', 'originId' => 'o-1']]],
				[
					'json' => [
						'uuid' => 'obj-2',
						'contract' => ['outcome' => 'create', 'originId' => 'o-2', 'originHash' => 'h-2'],
					],
				],
			],
			['synchronization' => 'demo-sync', 'onError' => 'continue'],
			$this->context()
		));

		$this->assertCount(1, $batches);
		$this->assertCount(1, $batches[0]);
		$this->assertSame('o-2', $batches[0][0]['originId']);

		$this->assertSame('contract', $out[0]['json'][FlowNodeSupport::ERROR_KEY]['kind']);
		$this->assertArrayNotHasKey('committed', $out[0]['json']['contract']);
		$this->assertTrue($out[1]['json']['contract']['committed']);

	}//end testUpdateWithoutContractUuidContinuesWithErrorState()

	/**
	 * A payload-build failure under `continue` reports as `failed`, not silently dropped.
	 *
	 * Same fixture as testUpdateWithoutContractUuidContinuesWithErrorState(): the
	 * caught {@see FlowNodeException} must still be visible on the run log, even
	 * though the item itself carries on with error state instead of raising.
	 *
	 * @return void
	 */
	public function testReportsFailedCountOnCaughtPayloadError(): void {
		$this->givenOwner();

		$this->contractService->method('persistBulk')->willReturnArgument(0);

		$report = new FlowStepReport();
		$this->node->execute(new FlowNodeCall(
			[
				['json' => ['uuid' => 'obj-1', 'contract' => ['outcome' => 'update', 'originId' => 'o-1']]],
				[
					'json' => [
						'uuid' => 'obj-2',
						'contract' => ['outcome' => 'create', 'originId' => 'o-2', 'originHash' => 'h-2'],
					],
				],
			],
			['synchronization' => 'demo-sync', 'onError' => 'continue'],
			$this->context() + [FlowStepReport::CONTEXT_KEY => $report]
		));

		$this->assertSame(
			['commit' => ['committed' => 1, 'skipped' => 0, 'failed' => 1, 'errorsRecorded' => 0]],
			$report->take()
		);
	}//end testReportsFailedCountOnCaughtPayloadError()

	/**
	 * An empty `targetHashPosition` is rejected at save, like its siblings.
	 *
	 * @return void
	 */
	public function testValidateRejectsEmptyTargetHashPosition(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/targetHashPosition/');

		$this->node->validateConfig(['synchronization' => 'demo-sync', 'targetHashPosition' => ' ']);

	}//end testValidateRejectsEmptyTargetHashPosition()

	/**
	 * With a `targetHashPosition` set, the committed contract carries the
	 * legacy engine's hash of the MAPPED object — and nothing else.
	 *
	 * The expected value is built the way `SynchronizationService::updateTarget()`
	 * builds it: `md5(serialize(...))` over the value AS IT STANDS. The test
	 * also pins that the recipe does NOT key-sort, by asserting the stored hash
	 * differs from the sorted variant — without that second assertion the first
	 * one passes for either recipe, and the whole point is byte parity with
	 * contracts the legacy engine wrote.
	 *
	 * @return void
	 */
	public function testTargetHashIsTheLegacyHashOfTheMappedObject(): void {
		$this->givenOwner();

		// Deliberately NOT in key order, so sorted and unsorted differ.
		$mapped = ['title' => 'A tender', 'cycle' => '8.5', 'archived' => false];
		$sorted = $mapped;
		ksort($sorted);

		$batches = [];
		$this->contractService->expects($this->once())
			->method('persistBulk')
			->willReturnCallback(
				static function (array $contracts) use (&$batches): array {
					$batches[] = $contracts;

					return $contracts;
				}
			);

		$this->node->execute(new FlowNodeCall(
			[
				[
					'json' => [
						'uuid' => 'obj-1',
						'target' => $mapped,
						'contract' => ['outcome' => 'create', 'originId' => 'o-1', 'originHash' => 'h-1'],
					],
				],
			],
			[
				'synchronization' => 'demo-sync',
				'targetHashPosition' => 'target',
			],
			$this->context()
		));

		$this->assertSame(md5(serialize($mapped)), $batches[0][0]['targetHash']);
		$this->assertNotSame(md5(serialize($sorted)), $batches[0][0]['targetHash']);

	}//end testTargetHashIsTheLegacyHashOfTheMappedObject()

	/**
	 * A nested `targetHashPosition` resolves, and hashing the WRITTEN object
	 * instead of the mapped one is what the key exists to avoid.
	 *
	 * The second assertion is the guard rail: a written object carries
	 * `@self.updated`, so its hash moves on every pass. Pinning that the two
	 * hashes differ keeps a future edit from quietly repointing the path at
	 * `written` and reintroducing the never-skips defect.
	 *
	 * @return void
	 */
	public function testNestedPathResolvesAndDiffersFromTheWrittenObject(): void {
		$this->givenOwner();

		$mapped = ['title' => 'A tender'];
		$written = ['title' => 'A tender', '@self' => ['updated' => '2026-08-19T17:27:50+00:00']];

		$batches = [];
		$this->contractService->expects($this->once())
			->method('persistBulk')
			->willReturnCallback(
				static function (array $contracts) use (&$batches): array {
					$batches[] = $contracts;

					return $contracts;
				}
			);

		$this->node->execute(new FlowNodeCall(
			[
				[
					'json' => [
						'uuid' => 'obj-1',
						'payload' => ['mapped' => $mapped],
						'written' => $written,
						'contract' => ['outcome' => 'create', 'originId' => 'o-1', 'originHash' => 'h-1'],
					],
				],
			],
			[
				'synchronization' => 'demo-sync',
				'targetHashPosition' => 'payload.mapped',
			],
			$this->context()
		));

		$this->assertSame(md5(serialize($mapped)), $batches[0][0]['targetHash']);
		$this->assertNotSame(md5(serialize($written)), $batches[0][0]['targetHash']);

	}//end testNestedPathResolvesAndDiffersFromTheWrittenObject()

	/**
	 * No `targetHashPosition` means no `targetHash` key at all — the behaviour
	 * every flow authored before this key existed keeps.
	 *
	 * @return void
	 */
	public function testNoTargetHashPositionCommitsNoTargetHash(): void {
		$this->givenOwner();

		$batches = [];
		$this->contractService->expects($this->once())
			->method('persistBulk')
			->willReturnCallback(
				static function (array $contracts) use (&$batches): array {
					$batches[] = $contracts;

					return $contracts;
				}
			);

		$this->node->execute(new FlowNodeCall(
			[
				[
					'json' => [
						'uuid' => 'obj-1',
						'target' => ['title' => 'A tender'],
						'contract' => ['outcome' => 'create', 'originId' => 'o-1', 'originHash' => 'h-1'],
					],
				],
			],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		$this->assertArrayNotHasKey('targetHash', $batches[0][0]);

	}//end testNoTargetHashPositionCommitsNoTargetHash()

	/**
	 * A path that resolves to nothing, or to a scalar, stores NO hash.
	 *
	 * Storing `md5(serialize(null))` would be a constant every item shares, so
	 * the match step would read "unchanged" off objects it has never compared.
	 * Omitting the key is the honest answer.
	 *
	 * @return void
	 */
	public function testUnresolvableOrScalarTargetHashPathStoresNoHash(): void {
		$this->givenOwner();

		$batches = [];
		$this->contractService->expects($this->once())
			->method('persistBulk')
			->willReturnCallback(
				static function (array $contracts) use (&$batches): array {
					$batches[] = $contracts;

					return $contracts;
				}
			);

		$this->node->execute(new FlowNodeCall(
			[
				[
					'json' => [
						'uuid' => 'obj-1',
						'contract' => ['outcome' => 'create', 'originId' => 'o-1', 'originHash' => 'h-1'],
					],
				],
				[
					'json' => [
						'uuid' => 'obj-2',
						'target' => 'not-an-array',
						'contract' => ['outcome' => 'create', 'originId' => 'o-2', 'originHash' => 'h-2'],
					],
				],
			],
			['synchronization' => 'demo-sync', 'targetHashPosition' => 'target'],
			$this->context()
		));

		$this->assertArrayNotHasKey('targetHash', $batches[0][0]);
		$this->assertArrayNotHasKey('targetHash', $batches[0][1]);

	}//end testUnresolvableOrScalarTargetHashPathStoresNoHash()

	/**
	 * A run context naming an owner and a step.
	 *
	 * @return array<string, mixed> The context.
	 */
	private function context(): array {
		return ['triggeredBy' => 'alice', 'stepId' => 'step-commit'];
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
	 * A dry run plans the page and commits nothing: no bulk upsert, decisions stamped uncommitted.
	 *
	 * Simulated twice on one node: the withholding writer is restored after each page.
	 *
	 * @return void
	 */
	public function testADryRunCommitsNoContract(): void {
		$this->contractService->expects($this->never())->method('persistBulk');
		$this->contractService->expects($this->never())->method('persist');

		$items = [
			['json' => ['uuid' => 'obj-1', 'contract' => ['outcome' => 'create', 'originId' => 'o-1', 'originHash' => 'h-1']]],
			['json' => ['uuid' => 'obj-2', 'contract' => ['outcome' => 'update', 'originId' => 'o-2', 'originHash' => 'h-2', 'contractUuid' => 'c-2']]],
			['json' => ['uuid' => 'obj-3', 'contract' => ['outcome' => 'skip', 'originId' => 'o-3']]],
		];
		foreach ([1, 2] as $round) {
			$report = new FlowStepReport();
			$out    = $this->node->simulate(new FlowNodeCall($items, ['synchronization' => 'demo-sync'], ['mode' => 'dry-run', FlowStepReport::CONTEXT_KEY => $report]));

			$this->assertInstanceOf(IFlowWriteSimulation::class, $this->node);
			$this->assertFalse($out[0]['json']['contract']['committed']);
			$this->assertNotSame('', (string)$out[0]['json']['contract']['contractUuid']);
			$this->assertSame('c-2', $out[1]['json']['contract']['contractUuid']);
			$this->assertSame(['commit' => ['committed' => 2, 'skipped' => 1, 'failed' => 0, 'errorsRecorded' => 0, 'simulated' => true]], $report->take(), 'round ' . $round);
		}
	}//end testADryRunCommitsNoContract()

	/**
	 * A second commit after an optional read records the read's failure on the contract the first commit wrote.
	 *
	 * As the Jira package's issue children do for a watchers read that still
	 * fails after its retries: the item arrives committed, carrying the call's
	 * error, and the contract gets the error and keeps its target.
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#scenario-a-failed-optional-read-is-recorded-on-the-contract
	 *
	 * @return void
	 */
	public function testAFailedOptionalReadAfterTheCommitIsRecordedOnTheContract(): void {
		$this->givenOwner();
		$flow   = json_decode((string)file_get_contents(dirname(__DIR__, 3).'/configurations/atlassian-jira-tempo/flows/jira-issue-children.json'), true);
		$config = array_values(array_filter($flow['nodes'], static fn (array $node): bool => $node['id'] === 'watchers-error-commit'))[0]['config'];

		$batches = [];
		$this->contractService->method('persistBulk')->willReturnCallback(
			static function (array $contracts) use (&$batches): array {
				$batches[] = $contracts;
				return $contracts;
			}
		);

		$error = ['step' => 'watchers-call', 'node' => 'openconnector.source-call', 'status' => 503, 'message' => 'Service Unavailable'];
		$this->node->execute(new FlowNodeCall(
			[['json' => ['contract' => ['outcome' => 'update', 'originId' => 'o-1', 'originHash' => 'h-1', 'contractUuid' => 'c-1', 'targetId' => 't-1', 'committed' => true], '__error' => $error]]],
			$config,
			$this->context()
		));

		$this->assertCount(1, $batches[0]);
		$this->assertSame('c-1', $batches[0][0]['uuid']);
		$this->assertSame('Service Unavailable', $batches[0][0]['lastError']);
		$this->assertSame('t-1', $batches[0][0]['targetId']);
		$this->assertArrayNotHasKey('originHash', $batches[0][0], 'no hash: the next run never takes the issue as unchanged');
	}//end testAFailedOptionalReadAfterTheCommitIsRecordedOnTheContract()

}//end class
