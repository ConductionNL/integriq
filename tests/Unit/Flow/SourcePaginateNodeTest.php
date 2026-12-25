<?php

/**
 * Unit tests for SourcePaginateNode (`openconnector.source-paginate`).
 *
 * The core semantics under test: ONE item per page with truthful page numbers
 * and counts, the engine's completeness verdict riding on every page, a
 * ceiling that refuses rather than truncates, and a rate limit that leaves the
 * node as a SUSPENSION rather than as an empty success.
 *
 * The service double is a real subclass rather than a PHPUnit mock: it serves
 * a scripted list of source pages through `fetchSourcePage()` and records the
 * cursor of every page read, so a test can follow the read page by page.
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

use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowNodeSupport;
use OCA\Integriq\Flow\FlowOwner;
use OCA\Integriq\Flow\SourcePaginateNode;
use OCA\Integriq\Service\Synchronization\SourceReadScope;
use OCA\Integriq\Service\SynchronizationService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\FlowPageCursor;
use OCA\OpenRegister\Service\Flow\FlowStepReport;
use OCA\OpenRegister\Service\Flow\FlowSuspension;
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
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;
use UnexpectedValueException;

/**
 * Tests for the source-paginate flow node.
 */
class SourcePaginateNodeTest extends TestCase {

	/**
	 * The engine double, a real subclass (see file docblock).
	 *
	 * @var SynchronizationService
	 */
	private SynchronizationService $synchronizationService;

	/**
	 * The user manager double.
	 *
	 * @var IUserManager&MockObject
	 */
	private $userManager;

	/**
	 * The node under test.
	 *
	 * @var SourcePaginateNode
	 */
	private SourcePaginateNode $node;

	/**
	 * The cursor ledger double, recording every proposal.
	 *
	 * @var RecordingCursorLedger
	 */
	private RecordingCursorLedger $ledger;

	/**
	 * Build the node over the subclass double.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->synchronizationService = $this->serviceDouble();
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

		$this->node = new SourcePaginateNode(
			synchronizationService: $this->synchronizationService,
			flowOwner: new FlowOwner(
				userManager: $this->userManager,
				userSession: $this->createMock(IUserSession::class),
				l10n: $l10n
			),
			l10n: $l10n,
			urlGenerator: $urlGenerator,
			logger: $this->createMock(LoggerInterface::class),
			cursorLedger: $this->ledger = new RecordingCursorLedger()
		);

	}//end setUp()

	/**
	 * The palette metadata is present and app-namespaced.
	 *
	 * @return void
	 */
	public function testPaletteMetadata(): void {
		$this->assertSame('openconnector.source-paginate', $this->node->getId());
		$this->assertNotSame('', $this->node->getDisplayName());
		$this->assertNotSame('', $this->node->getDescription());
		$this->assertNotSame('', $this->node->getIcon());
		$this->assertTrue($this->node->isAvailableForScope(IManager::SCOPE_ADMIN));
		$this->assertTrue($this->node->isAvailableForScope(IManager::SCOPE_USER));
		$this->assertFalse($this->node->isAvailableForScope(-1));

	}//end testPaletteMetadata()

	/**
	 * The config vocabulary is pinned exactly.
	 *
	 * Pinned with assertSame rather than assertContains because the point of
	 * `configKeys()` is that the node reads EVERY key it accepts. A key added
	 * here without a reader is a knob an operator turns for nothing.
	 *
	 * @return void
	 */
	public function testConfigVocabularyIsPinned(): void {
		$this->assertSame(
			['synchronization', 'pageSize', 'maxPages', 'output', 'onError', 'variables', 'cursorKey'],
			$this->node->configKeys()
		);

	}//end testConfigVocabularyIsPinned()

	/**
	 * The node declares no `concurrency` key, because it bounds no fetch.
	 *
	 * Pages are read one at a time, each from the cursor the page before it
	 * answered, so there is nothing here for `FlowConcurrency` to bound. A key
	 * the node accepted and never read would read as a working control and
	 * change nothing.
	 *
	 * @return void
	 */
	public function testNoConcurrencyKnobIsAdvertisedInV1(): void {
		$this->assertNotContains('concurrency', $this->node->configKeys());

		foreach ($this->node->configForm() as $field) {
			$this->assertNotSame('concurrency', $field['key']);
		}

	}//end testNoConcurrencyKnobIsAdvertisedInV1()

	/**
	 * The form describes only keys the node reads, and the synchronization
	 * field is a real picker rather than a bare uuid box.
	 *
	 * @return void
	 */
	public function testConfigFormDescribesOnlyKnownKeys(): void {
		$byKey = [];
		foreach ($this->node->configForm() as $field) {
			$this->assertContains($field['key'], $this->node->configKeys());
			$this->assertNotSame('', (string)($field['label'] ?? ''));
			$this->assertNotSame('', (string)($field['help'] ?? ''));
			$byKey[$field['key']] = $field;
		}

		$this->assertSame('select', $byKey['synchronization']['type']);
		$this->assertTrue($byKey['synchronization']['required']);
		$this->assertNotSame('', (string)($byKey['synchronization']['optionsFrom'] ?? ''));

	}//end testConfigFormDescribesOnlyKnownKeys()

	/**
	 * A step naming no synchronization is rejected at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsMissingSynchronization(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/synchronization/');

		$this->node->validateConfig(['pageSize' => 10]);

	}//end testValidateRejectsMissingSynchronization()

	/**
	 * An inline synchronization definition is rejected: this step names an
	 * already-configured synchronization and never creates one.
	 *
	 * @return void
	 */
	public function testValidateRejectsInlineSynchronization(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/inline definition/');

		$this->node->validateConfig(['synchronization' => ['name' => 'invented here']]);

	}//end testValidateRejectsInlineSynchronization()

	/**
	 * A page size that is not a whole number is rejected at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsMalformedPageSize(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/pageSize/');

		$this->node->validateConfig(['synchronization' => 'demo-sync', 'pageSize' => '100']);

	}//end testValidateRejectsMalformedPageSize()

	/**
	 * A zero page ceiling is rejected: it would emit nothing while reporting
	 * success.
	 *
	 * @return void
	 */
	public function testValidateRejectsNonPositiveMaxPages(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/maxPages/');

		$this->node->validateConfig(['synchronization' => 'demo-sync', 'maxPages' => 0]);

	}//end testValidateRejectsNonPositiveMaxPages()

	/**
	 * An output key claiming a reserved item key is rejected at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsReservedOutputKey(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/reserved/');

		$this->node->validateConfig(['synchronization' => 'demo-sync', 'output' => 'binary']);

	}//end testValidateRejectsReservedOutputKey()

	/**
	 * An unknown `onError` policy is rejected at save.
	 *
	 * @return void
	 */
	public function testValidateRejectsUnknownOnErrorPolicy(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/onError/');

		$this->node->validateConfig(['synchronization' => 'demo-sync', 'onError' => 'shrug']);

	}//end testValidateRejectsUnknownOnErrorPolicy()

	/**
	 * A step naming a URL instead of a synchronization is refused by the
	 * shared guard.
	 *
	 * @return void
	 */
	public function testValidateRejectsAForbiddenTargetField(): void {
		$this->expectException(UnexpectedValueException::class);

		$this->node->validateConfig(['synchronization' => 'demo-sync', 'url' => 'https://example.test/api']);

	}//end testValidateRejectsAForbiddenTargetField()

	/**
	 * The fetch is chunked into pages: one item per page, truthful numbers.
	 *
	 * Five objects at a page size of two is three pages of 2/2/1 — the last
	 * page is deliberately short rather than padded, and `count` reports what
	 * the page actually carries.
	 *
	 * @return void
	 */
	public function testEmitsOneItemPerPageWithTruthfulCounts(): void {
		$this->givenOwner();
		$this->synchronizationService->objects = $this->objects(5);

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['trigger' => 'manual'], 'binary' => ['file' => 'x']]],
			['synchronization' => 'demo-sync', 'pageSize' => 2, 'output' => 'page'],
			$this->context()
		));

		$this->assertCount(3, $out);
		$this->assertSame([1, 2, 3], array_map(static fn (array $item): int => $item['json']['page']['page'], $out));
		$this->assertSame([2, 2, 1], array_map(static fn (array $item): int => $item['json']['page']['count'], $out));
		$this->assertSame([3, 3, 3], array_map(static fn (array $item): int => $item['json']['page']['pages'], $out));

		$first = $out[0]['json']['page'];
		$this->assertSame([['id' => 'obj-0'], ['id' => 'obj-1']], $first['results']);
		$this->assertSame(2, $first['pageSize']);
		$this->assertSame('demo-sync', $first['synchronization']);

		// The trigger's own record and binaries survive beside the page.
		$this->assertSame('manual', $out[0]['json']['trigger']);
		$this->assertSame(['file' => 'x'], $out[0]['binary']);
		$this->assertSame(['item' => 0], $out[2]['pairedItem']);

		// The seam is addressed exactly as its signature declares it.
		$this->assertSame('demo-sync', $this->synchronizationService->received['getSynchronization']);
		$received = $this->synchronizationService->received['fetchSourcePage'];
		$this->assertNull($received['cursor'], 'the first page is read without a cursor');
		$this->assertSame('Demo synchronization', $received['synchronization']['name']);

	}//end testEmitsOneItemPerPageWithTruthfulCounts()

	/**
	 * Regression coverage: the per-page object/page counts used to be
	 * scattered across the emitted items (`page.count`, `page.pages`) with no
	 * single run-level total, so a flow run's log carried no way to know how
	 * many objects or pages this hop fetched overall.
	 *
	 * `pages` and `sourcePages` are deliberately different numbers here (3 vs
	 * 2): `pages` is this node's OWN re-chunking of the fetched objects for
	 * downstream item emission (`pageSize` 2 over 5 objects is 3 chunks),
	 * while `sourcePages` is the engine's own count of pages it actually
	 * fetched from the source. Conflating them previously made the Logboek
	 * report a page count the source never saw.
	 *
	 * @return void
	 */
	public function testItReportsTheTotalObjectsAndPagesFetched(): void {
		$this->givenOwner();
		$this->synchronizationService->pages = [
			['objects' => $this->objects(3), 'next' => ['page' => 2]],
			['objects' => $this->objects(2), 'page' => 2],
		];

		$report = new FlowStepReport();

		$this->node->execute(new FlowNodeCall(
			[['json' => ['trigger' => 'manual']]],
			['synchronization' => 'demo-sync', 'pageSize' => 2, 'output' => 'page'],
			$this->context() + [FlowStepReport::CONTEXT_KEY => $report]
		));

		$this->assertSame(
			[
				'objects' => ['count' => 5],
				'pages' => ['count' => 3],
				'sourcePages' => ['count' => 2],
				'errors' => ['count' => 0],
			],
			$report->take()['fetch']
		);

	}//end testItReportsTheTotalObjectsAndPagesFetched()

	/**
	 * Every source page is a sub-step of the step: its number, endpoint, object count and duration.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-every-source-page-is-a-sub-step-of-its-step-req-spp-003
	 */
	public function testEverySourcePageIsASubStep(): void {
		$this->givenOwner();
		$this->synchronizationService->pages = [
			['objects' => $this->objects(2), 'endpoint' => '/search', 'next' => ['page' => 2]],
			['objects' => $this->objects(1), 'endpoint' => '/search', 'page' => 2],
		];

		$report = new FlowStepReport();
		$items = $this->node->execute(new FlowNodeCall(
			[['json' => ['trigger' => 'manual']]],
			['synchronization' => 'demo-sync', 'output' => 'page'],
			$this->context() + [FlowStepReport::CONTEXT_KEY => $report]
		));
		$substeps = $report->take()['substeps'];

		$this->assertSame(['Source page 1', 'Source page 2'], array_column($substeps, 'name'));
		$this->assertSame(['page' => 1, 'endpoint' => '/search'], $substeps[0]['input']);
		$this->assertSame(['objects' => 2], $substeps[0]['counts']);
		$this->assertSame(['more' => true], $substeps[0]['output']);
		$this->assertSame(['more' => false], $substeps[1]['output']);
		$this->assertSame(['completed', 'completed'], array_column($substeps, 'status'));
		$this->assertSame([null, ['page' => 2]], $this->synchronizationService->cursors, 'page two is read from the cursor page one answered');
		$this->assertSame([1, 2], array_map(static fn (array $item): int => $item['json']['page']['sourcePage'], $items));
		$this->assertArrayNotHasKey('sourcePageLog', $report->take(), 'the ad-hoc page log is gone');
	}//end testEverySourcePageIsASubStep()

	/**
	 * A failing middle page ends the read: it is a failed sub-step, the pages
	 * before it are kept, and every item says the read is incomplete.
	 *
	 * This is what the stale sweep downstream refuses to delete without: a
	 * partial pass that looked complete would let it delete every object it
	 * simply did not reach.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-at-a-time-req-spp-004
	 */
	public function testAFailingMiddlePageEndsTheReadIncomplete(): void {
		$this->givenOwner();
		$this->synchronizationService->pages = [
			['objects' => $this->objects(3), 'next' => ['page' => 2]],
			['failed' => true, 'status' => 502, 'page' => 2, 'complete' => false, 'failureReason' => 'page_fetch_failed'],
			['objects' => $this->objects(1), 'page' => 3],
		];

		$report = new FlowStepReport();
		$out = $this->node->execute(new FlowNodeCall(
			[['json' => []]],
			['synchronization' => 'demo-sync', 'pageSize' => 2],
			$this->context() + [FlowStepReport::CONTEXT_KEY => $report]
		));
		$substeps = $report->take()['substeps'];

		$this->assertCount(2, $this->synchronizationService->cursors, 'no page is read after the failed one');
		$this->assertCount(2, $out);
		foreach ($out as $item) {
			$this->assertFalse($item['json']['fetchInfo']['complete']);
			$this->assertSame(2, $item['json']['fetchInfo']['pagesFetched']);
			$this->assertSame('page_fetch_failed', $item['json']['fetchInfo']['failureReason']);
			$this->assertSame(502, $item['json']['fetchInfo']['failureStatus']);
		}

		$this->assertSame(['completed', 'failed'], array_column($substeps, 'status'));
		$this->assertStringContainsString('502', $substeps[1]['error']);

	}//end testAFailingMiddlePageEndsTheReadIncomplete()

	/**
	 * A source with a next page past its page limit is read up to the limit and marked incomplete.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-at-a-time-req-spp-004
	 */
	public function testTheSourcePageLimitMakesTheReadIncomplete(): void {
		$this->givenOwner();
		$this->synchronizationService->synchronizationExtra = ['sourceConfig' => ['maxPages' => 2]];
		$this->synchronizationService->pages = [
			['objects' => $this->objects(1), 'next' => ['page' => 2]],
			['objects' => $this->objects(1), 'page' => 2, 'next' => ['page' => 3]],
			['objects' => $this->objects(1), 'page' => 3],
		];

		$out = $this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'demo-sync'], $this->context()));

		$this->assertCount(2, $this->synchronizationService->cursors);
		$this->assertFalse($out[0]['json']['fetchInfo']['complete']);
		$this->assertSame('max_pages_reached', $out[0]['json']['fetchInfo']['failureReason']);

	}//end testTheSourcePageLimitMakesTheReadIncomplete()

	/**
	 * A read whose every page answered is complete.
	 *
	 * @return void
	 */
	public function testAWholeReadIsComplete(): void {
		$this->givenOwner();
		$this->synchronizationService->objects = $this->objects(1);

		$out = $this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'demo-sync'], $this->context()));

		$this->assertTrue($out[0]['json']['fetchInfo']['complete']);
		$this->assertSame(1, $out[0]['json']['fetchInfo']['pagesFetched']);
		$this->assertNull($out[0]['json']['fetchInfo']['failureReason']);

	}//end testAWholeReadIsComplete()

	/**
	 * Inside a cursor loop the step reads ONE page per pass, tells the loop
	 * where the next page starts, and says the read is complete only on the
	 * last page.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-per-pass-of-a-cursor-loop-req-spp-002
	 */
	public function testInACursorLoopItReadsOnePagePerPass(): void {
		$this->givenOwner();
		$this->synchronizationService->pages = [
			['objects' => $this->objects(2), 'next' => ['page' => 2, 'token' => 't-2']],
			['objects' => $this->objects(1), 'page' => 2],
		];

		$passes = [];
		$current = null;
		do {
			$cursor = new FlowPageCursor(current: $current);
			$report = new FlowStepReport();
			$out = $this->node->execute(new FlowNodeCall(
				[['json' => ['iteration' => ['index' => count($passes)]]]],
				['synchronization' => 'demo-sync', 'output' => 'page'],
				$this->context() + [FlowPageCursor::CONTEXT_KEY => $cursor, FlowStepReport::CONTEXT_KEY => $report]
			));
			$passes[] = ['items' => $out, 'substeps' => $report->take()['substeps']];
			$current = $cursor->nextCursor();
		} while ($cursor->hasNext() === true && count($passes) < 5);

		$this->assertCount(2, $passes, 'two pages, two passes');
		$this->assertSame(expected: [null, ['page' => 2, 'token' => 't-2']], actual: $this->synchronizationService->cursors, message: 'one page per pass');
		$this->assertCount(1, $passes[0]['items']);
		$this->assertSame(2, $passes[0]['items'][0]['json']['page']['count']);
		$this->assertFalse($passes[0]['items'][0]['json']['page']['fetchInfo']['complete'], 'an unfinished read is never complete');
		$this->assertSame('read_continues', $passes[0]['items'][0]['json']['page']['fetchInfo']['failureReason']);
		$this->assertTrue($passes[1]['items'][0]['json']['page']['fetchInfo']['complete'], 'the last page completes the read');
		$this->assertSame(['Source page 1'], array_column($passes[0]['substeps'], 'name'));
		$this->assertSame(['Source page 2'], array_column($passes[1]['substeps'], 'name'));

	}//end testInACursorLoopItReadsOnePagePerPass()

	/**
	 * In a cursor loop the input items are read one after the other, one page per pass, each with its own cursor key.
	 *
	 * The loop's cursor names the item and its page, so a slice that ends between
	 * two pages of the second repository goes on at that page.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-per-pass-of-a-cursor-loop-req-spp-002
	 */
	public function testInACursorLoopTheItemsAreReadOneAfterTheOther(): void {
		$this->givenOwner();
		$this->givenIncremental();
		$this->synchronizationService->pages = [
			['objects' => [['id' => 'a', 'updated' => '2026-12-01T00:00:00Z']], 'next' => ['page' => 2]],
			['objects' => [['id' => 'b', 'updated' => '2026-12-02T00:00:00Z']], 'page' => 2],
			['objects' => []],
			['objects' => [['id' => 'c', 'updated' => '2026-12-03T00:00:00Z']]],
		];
		$items = [['json' => ['repository' => 'acme/one']], ['json' => ['repository' => 'acme/two']], ['json' => ['repository' => 'acme/three']]];

		$current = null;
		$passes = [];
		do {
			$cursor = new FlowPageCursor(current: $current);
			$out = $this->node->execute(
				new FlowNodeCall(
					items: $items,
					config: ['synchronization' => 'demo-sync', 'output' => 'page', 'cursorKey' => '{{ repository }}'],
					context: ($this->runContext() + [FlowPageCursor::CONTEXT_KEY => $cursor])
				)
			);
			$passes[] = array_map(static fn (array $item): string => $item['json']['repository'], $out);
			$current = $cursor->nextCursor();
		} while ($cursor->hasNext() === true && count($passes) < 10);

		$keys = array_map(static fn (array $p): string => $p['read']->key, $this->ledger->proposals);
		$complete = array_map(static fn (array $p): bool => $p['read']->complete, $this->ledger->proposals);
		$this->assertSame(expected: [['acme/one'], ['acme/one'], ['acme/two'], ['acme/three']], actual: $passes, message: 'next item after a last page');
		$this->assertSame(expected: [null, ['page' => 2], null, null], actual: $this->synchronizationService->cursors, message: 'each item from page 1');
		$this->assertSame(expected: ['acme/one', 'acme/one', 'acme/two', 'acme/three'], actual: $keys);
		$this->assertSame(expected: [false, true, true, true], actual: $complete, message: 'each item\'s last page completes that item\'s read');

	}//end testInACursorLoopTheItemsAreReadOneAfterTheOther()

	/**
	 * In a cursor loop over several items, the loop's cursor names the item and its page.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-per-pass-of-a-cursor-loop-req-spp-002
	 */
	public function testInACursorLoopOverSeveralItemsTheCursorNamesTheItemAndItsPage(): void {
		$this->givenOwner();
		$this->synchronizationService->pages = [
			['objects' => $this->objects(count: 1), 'next' => ['page' => 3, 'token' => 't-3']],
		];
		$cursor = new FlowPageCursor(current: ['item' => 1, 'page' => ['page' => 2, 'token' => 't-2']]);

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['repository' => 'acme/one']], ['json' => ['repository' => 'acme/two']]],
			['synchronization' => 'demo-sync', 'output' => 'page'],
			$this->context() + [FlowPageCursor::CONTEXT_KEY => $cursor]
		));

		$this->assertSame(expected: [['page' => 2, 'token' => 't-2']], actual: $this->synchronizationService->cursors, message: 'resumes at its page');
		$this->assertSame(expected: 'acme/two', actual: $out[0]['json']['repository']);
		$this->assertSame(expected: ['item' => 1, 'page' => ['page' => 3, 'token' => 't-3']], actual: $cursor->nextCursor());

	}//end testInACursorLoopOverSeveralItemsTheCursorNamesTheItemAndItsPage()

	/**
	 * In a cursor loop over several items, a failed read under `continue` moves on to the next item.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-per-pass-of-a-cursor-loop-req-spp-002
	 */
	public function testInACursorLoopAFailedItemUnderContinueMovesOnToTheNext(): void {
		$this->givenOwner();
		$this->synchronizationService->pages = [
			['failed' => true, 'status' => 500, 'complete' => false, 'failureReason' => 'page_fetch_failed'],
		];
		$cursor = new FlowPageCursor(current: null);

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['repository' => 'acme/one']], ['json' => ['repository' => 'acme/two']]],
			['synchronization' => 'demo-sync', 'onError' => 'continue'],
			$this->context() + [FlowPageCursor::CONTEXT_KEY => $cursor]
		));

		$this->assertCount(expectedCount: 1, haystack: $out);
		$this->assertArrayHasKey(key: FlowNodeSupport::ERROR_KEY, array: $out[0]['json']);
		$this->assertSame(expected: ['item' => 1, 'page' => null], actual: $cursor->nextCursor());

	}//end testInACursorLoopAFailedItemUnderContinueMovesOnToTheNext()

	/**
	 * In a cursor loop a failed page ends the loop and fails the step under `stop`.
	 *
	 * @return void
	 */
	public function testInACursorLoopAFailedPageEndsTheLoopAndFails(): void {
		$this->givenOwner();
		$this->synchronizationService->pages = [
			['failed' => true, 'status' => 500, 'complete' => false, 'failureReason' => 'page_fetch_failed'],
		];
		$cursor = new FlowPageCursor(current: null);

		try {
			$this->node->execute(new FlowNodeCall(
				[['json' => []]],
				['synchronization' => 'demo-sync'],
				$this->context() + [FlowPageCursor::CONTEXT_KEY => $cursor]
			));
			$this->fail('A failed page must fail the step under stop.');
		} catch (FlowNodeException $exception) {
			$this->assertSame('page', $exception->getDetails()['kind']);
			$this->assertSame(500, $exception->getDetails()['status']);
		}

		$this->assertTrue($cursor->answered());
		$this->assertFalse($cursor->hasNext(), 'the loop ends at the failed page');

	}//end testInACursorLoopAFailedPageEndsTheLoopAndFails()

	/**
	 * With no output key the page REPLACES the record — the shape the
	 * downstream page steps read directly.
	 *
	 * @return void
	 */
	public function testWithoutAnOutputKeyThePageIsTheItem(): void {
		$this->givenOwner();
		$this->synchronizationService->objects = $this->objects(2);

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['trigger' => 'schedule']]],
			['synchronization' => 'demo-sync'],
			$this->context()
		));

		$this->assertCount(1, $out);
		$this->assertArrayNotHasKey('trigger', $out[0]['json']);
		$this->assertSame(2, $out[0]['json']['count']);
		$this->assertSame(1, $out[0]['json']['page']);
		$this->assertSame(SourcePaginateNode::DEFAULT_PAGE_SIZE, $out[0]['json']['pageSize']);

	}//end testWithoutAnOutputKeyThePageIsTheItem()

	/**
	 * A source that returned nothing still emits exactly one page.
	 *
	 * Emitting nothing would make "fetched, and the source is empty"
	 * indistinguishable from "never fetched" — and the stale sweep downstream
	 * turns exactly that distinction into a decision about deleting objects.
	 *
	 * @return void
	 */
	public function testAnEmptySourceStillEmitsOnePage(): void {
		$this->givenOwner();
		$this->synchronizationService->objects = [];

		$out = $this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'demo-sync'], $this->context()));

		$this->assertCount(1, $out);
		$this->assertSame(1, $out[0]['json']['page']);
		$this->assertSame(1, $out[0]['json']['pages']);
		$this->assertSame(0, $out[0]['json']['count']);
		$this->assertSame([], $out[0]['json']['results']);
		$this->assertTrue($out[0]['json']['fetchInfo']['complete']);

	}//end testAnEmptySourceStillEmitsOnePage()

	/**
	 * A fetch above the page ceiling RAISES and returns no items at all.
	 *
	 * A shortened page list is indistinguishable from a complete one at every
	 * downstream step, and the step after this one deletes what it did not
	 * see.
	 *
	 * @return void
	 */
	public function testAFetchAboveTheCeilingRaisesRatherThanTruncating(): void {
		$this->givenOwner();
		$this->synchronizationService->objects = $this->objects(10);

		try {
			$this->node->execute(new FlowNodeCall(
				[['json' => []]],
				['synchronization' => 'demo-sync', 'pageSize' => 1, 'maxPages' => 4],
				$this->context()
			));
			$this->fail('A fetch above the ceiling must raise.');
		} catch (FlowNodeException $exception) {
			$details = $exception->getDetails();
			$this->assertSame('ceiling', $details['kind']);
			$this->assertSame(10, $details['pageCount']);
			$this->assertSame(4, $details['maxPages']);
			$this->assertStringContainsString('step-paginate', $exception->getMessage());
			$this->assertStringContainsString('No truncated list is returned', $exception->getMessage());
		}

	}//end testAFetchAboveTheCeilingRaisesRatherThanTruncating()

	/**
	 * A failed fetch raises under the default `stop` policy, naming the
	 * synchronization and the underlying cause.
	 *
	 * @return void
	 */
	public function testAFailedFetchRaisesUnderStop(): void {
		$this->givenOwner();
		$this->synchronizationService->throwOnFetch = new RuntimeException('connection refused');

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessageMatches('/connection refused/');

		$this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'demo-sync'], $this->context()));

	}//end testAFailedFetchRaisesUnderStop()

	/**
	 * An unresolvable synchronization is a fetch failure too — the node never
	 * invents one.
	 *
	 * @return void
	 */
	public function testAnUnresolvableSynchronizationFails(): void {
		$this->givenOwner();
		$this->synchronizationService->throwOnResolve = new RuntimeException('no such synchronization');

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessageMatches('/no such synchronization/');

		$this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'ghost'], $this->context()));

	}//end testAnUnresolvableSynchronizationFails()

	/**
	 * Under `continue` a failed fetch lands as ONE explicit error item, and
	 * that item is NOT shaped like a page.
	 *
	 * @return void
	 */
	public function testAFailedFetchContinuesWithAnErrorItem(): void {
		$this->givenOwner();
		$this->synchronizationService->throwOnFetch = new RuntimeException('gateway timeout');

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['trigger' => 'manual'], 'binary' => ['f' => 1]]],
			['synchronization' => 'demo-sync', 'onError' => 'continue'],
			$this->context()
		));

		$this->assertCount(1, $out);
		$this->assertArrayNotHasKey('results', $out[0]['json']);
		$this->assertSame('manual', $out[0]['json']['trigger']);
		$this->assertSame(['f' => 1], $out[0]['binary']);

		$error = $out[0]['json'][FlowNodeSupport::ERROR_KEY];
		$this->assertSame('fetch', $error['kind']);
		$this->assertSame('step-paginate', $error['step']);
		$this->assertSame('openconnector.source-paginate', $error['node']);
		$this->assertSame('demo-sync', $error['synchronization']);
		$this->assertStringContainsString('gateway timeout', $error['message']);

	}//end testAFailedFetchContinuesWithAnErrorItem()

	/**
	 * Under `continue` every failed fetch is counted in the hop report.
	 *
	 * Without the `errors` bucket a run whose every fetch failed reported
	 * `objects 0 / pages 0`, the same summary as a source that is empty.
	 *
	 * @return void
	 */
	public function testItReportsEachFailedFetchUnderContinue(): void {
		$this->givenOwner();
		$this->synchronizationService->throwOnFetch = new RuntimeException('gateway timeout');

		$report = new FlowStepReport();

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['n' => 1]], ['json' => ['n' => 2]]],
			['synchronization' => 'demo-sync', 'onError' => 'continue'],
			$this->context() + [FlowStepReport::CONTEXT_KEY => $report]
		));

		$this->assertCount(expectedCount: 2, haystack: $out);
		$detail = $report->take();
		$this->assertSame(
			expected: [
				'objects' => ['count' => 0],
				'pages' => ['count' => 0],
				'sourcePages' => ['count' => 0],
				'errors' => ['count' => 2],
			],
			actual: $detail['fetch']
		);
		$this->assertSame(expected: ['failed', 'failed'], actual: array_column($detail['substeps'], 'status'));

	}//end testItReportsEachFailedFetchUnderContinue()

	/**
	 * `dead_letter` is absorbed like `continue`: the item carries explicit
	 * error state and the capture itself is engine-side wiring.
	 *
	 * @return void
	 */
	public function testDeadLetterIsAbsorbedLikeContinue(): void {
		$this->givenOwner();
		$this->synchronizationService->throwOnFetch = new RuntimeException('boom');

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => []]],
			['synchronization' => 'demo-sync', 'onError' => 'dead_letter'],
			$this->context()
		));

		$this->assertCount(1, $out);
		$this->assertArrayHasKey(FlowNodeSupport::ERROR_KEY, $out[0]['json']);

	}//end testDeadLetterIsAbsorbedLikeContinue()

	/**
	 * A rate limit SUSPENDS the run — it is never absorbed into an empty
	 * success, not even under `onError: continue`.
	 *
	 * This is the assertion that keeps the node out of the class of bug where
	 * a refused shard reads as "this source had nothing". The bounds are the
	 * shared ones (`FlowRateLimit`), so a source-supplied reset is honoured
	 * and a reset in the past is floored rather than spun on.
	 *
	 * @return void
	 */
	public function testARateLimitSuspendsTheRunEvenUnderContinue(): void {
		$this->givenOwner();
		$reset = (time() + 300);
		$this->synchronizationService->throwOnFetch = new TooManyRequestsHttpException(
			message: 'Rate Limit on Source has been exceeded.',
			headers: ['X-RateLimit-Reset' => $reset]
		);

		try {
			$this->node->execute(new FlowNodeCall(
				[['json' => []]],
				['synchronization' => 'demo-sync', 'onError' => 'continue'],
				$this->context()
			));
			$this->fail('A rate limit must suspend the run, not produce items.');
		} catch (FlowSuspension $suspension) {
			$resumeAt = $suspension->getResumeAt();
			$this->assertNotNull($resumeAt, 'A suspension with no resumeAt is one nothing can wake.');
			$this->assertEqualsWithDelta($reset, $resumeAt->getTimestamp(), 2);
			$this->assertStringContainsString('rate limited', $suspension->getMessage());
			$this->assertStringContainsString('demo-sync', $suspension->getMessage());
		}

	}//end testARateLimitSuspendsTheRunEvenUnderContinue()

	/**
	 * Every input item gets its own fetch and its own pages, paired back to
	 * the item that caused them.
	 *
	 * @return void
	 */
	public function testEachInputItemFansOutIntoItsOwnPages(): void {
		$this->givenOwner();
		$this->synchronizationService->objects = $this->objects(3);

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['n' => 1]], ['json' => ['n' => 2]]],
			['synchronization' => 'demo-sync', 'pageSize' => 2],
			$this->context()
		));

		$this->assertCount(4, $out);
		$this->assertSame([0, 0, 1, 1], array_map(
			static fn (array $item): int => $item['pairedItem']['item'],
			$out
		));
		$this->assertSame([1, 2, 1, 2], array_map(
			static fn (array $item): int => $item['json']['page'],
			$out
		));

	}//end testEachInputItemFansOutIntoItsOwnPages()

	/**
	 * An empty branch fetches nothing and produces nothing — the filter
	 * contract, not a failure. It short-circuits before the owner is resolved.
	 *
	 * @return void
	 */
	public function testAnEmptyBranchFetchesNothing(): void {
		$this->assertSame([], $this->node->execute(new FlowNodeCall([], ['synchronization' => 'demo-sync'], $this->context())));
		$this->assertArrayNotHasKey('fetchSourcePage', $this->synchronizationService->received);

	}//end testAnEmptyBranchFetchesNothing()

	/**
	 * A run that cannot be attributed to an owner never reaches the source.
	 *
	 * @return void
	 */
	public function testAnUnattributedRunNeverFetches(): void {
		$this->userManager->method('get')->willReturn(null);

		$this->expectException(Throwable::class);

		try {
			$this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'demo-sync'], $this->context()));
		} finally {
			$this->assertArrayNotHasKey('fetchSourcePage', $this->synchronizationService->received);
		}

	}//end testAnUnattributedRunNeverFetches()

	/**
	 * A complete read of an incremental synchronization proposes the highest cursor value it read, for its run.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
	 */
	public function testACompleteReadProposesTheHighestCursorForItsRun(): void {
		$this->givenOwner();
		$this->givenIncremental();
		$this->synchronizationService->pages = [
			['objects' => [['id' => 'a', 'updated' => '2026-12-01T10:00:00Z'], ['id' => 'b', 'updated' => '2026-12-03T10:00:00Z']], 'next' => ['page' => 2]],
			['objects' => [['id' => 'c', 'updated' => '2026-12-02T10:00:00Z']], 'page' => 2],
		];

		$this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'demo-sync'], $this->runContext()));

		$this->assertCount(1, $this->ledger->proposals);
		$proposal = $this->ledger->proposals[0];
		$this->assertSame('run-1', $proposal['run']);
		$this->assertSame('', $proposal['read']->key);
		$this->assertSame('2026-12-03T10:00:00Z', $proposal['read']->watermark);
		$this->assertTrue($proposal['read']->complete);
		$this->assertFalse($proposal['read']->failed);

	}//end testACompleteReadProposesTheHighestCursorForItsRun()

	/**
	 * An incomplete read (a failed page) proposes nothing that can be applied: it holds the key.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
	 */
	public function testAnIncompleteReadHoldsTheCursor(): void {
		$this->givenOwner();
		$this->givenIncremental();
		$this->synchronizationService->pages = [
			['objects' => [['id' => 'a', 'updated' => '2026-12-05T00:00:00Z']], 'next' => ['page' => 2]],
			['failed' => true, 'status' => 502, 'page' => 2, 'complete' => false, 'failureReason' => 'page_fetch_failed'],
		];

		$this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'demo-sync'], $this->runContext()));

		$this->assertCount(1, $this->ledger->proposals);
		$this->assertFalse($this->ledger->proposals[0]['read']->complete);
		$this->assertTrue($this->ledger->proposals[0]['read']->failed);

	}//end testAnIncompleteReadHoldsTheCursor()

	/**
	 * A read cut short by the source's page limit is incomplete as well.
	 *
	 * @return void
	 */
	public function testAReadCutShortByThePageLimitHoldsTheCursor(): void {
		$this->givenOwner();
		$this->givenIncremental(extra: ['maxPages' => 1]);
		$this->synchronizationService->pages = [
			['objects' => [['id' => 'a', 'updated' => '2026-12-05T00:00:00Z']], 'next' => ['page' => 2]],
		];

		$this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'demo-sync'], $this->runContext()));

		$this->assertFalse($this->ledger->proposals[0]['read']->complete);
		$this->assertTrue($this->ledger->proposals[0]['read']->failed);

	}//end testAReadCutShortByThePageLimitHoldsTheCursor()

	/**
	 * A fetch that fails under `continue` holds the key, so an earlier page's proposal is never applied.
	 *
	 * @return void
	 */
	public function testAFailedFetchHoldsTheCursor(): void {
		$this->givenOwner();
		$this->givenIncremental();
		$this->synchronizationService->throwOnFetch = new RuntimeException('connection refused');

		$out = $this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'demo-sync', 'onError' => 'continue'], $this->runContext()));

		$this->assertArrayHasKey(FlowNodeSupport::ERROR_KEY, $out[0]['json']);
		$this->assertCount(1, $this->ledger->proposals);
		$this->assertTrue($this->ledger->proposals[0]['read']->failed);
		$this->assertNull($this->ledger->proposals[0]['read']->watermark);

	}//end testAFailedFetchHoldsTheCursor()

	/**
	 * A dry run reads but never proposes a cursor.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
	 */
	public function testADryRunNeverProposesACursor(): void {
		$this->givenOwner();
		$this->givenIncremental();
		$this->synchronizationService->objects = [['id' => 'a', 'updated' => '2026-12-05T00:00:00Z']];

		$this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'demo-sync'], $this->runContext() + ['dryRun' => true]));
		$this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'demo-sync'], $this->runContext() + ['mode' => 'dry-run']));

		$this->assertCount(2, $this->synchronizationService->cursors, 'a dry run still reads');
		$this->assertSame([], $this->ledger->proposals);

	}//end testADryRunNeverProposesACursor()

	/**
	 * A full synchronization, or a step outside a run, proposes nothing.
	 *
	 * @return void
	 */
	public function testOnlyAnIncrementalReadInARunProposes(): void {
		$this->givenOwner();
		$this->synchronizationService->objects = [['id' => 'a', 'updated' => '2026-12-05T00:00:00Z']];
		$this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'demo-sync'], $this->runContext()));

		$this->givenIncremental();
		$this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'demo-sync'], $this->context()));

		$this->assertSame([], $this->ledger->proposals);

	}//end testOnlyAnIncrementalReadInARunProposes()

	/**
	 * A record without the cursor field fails the step loudly and holds the key.
	 *
	 * @return void
	 */
	public function testARecordWithoutTheCursorFieldFailsAndHolds(): void {
		$this->givenOwner();
		$this->givenIncremental();
		$this->synchronizationService->objects = [['id' => 'a']];

		try {
			$this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'demo-sync'], $this->runContext()));
			$this->fail('A record without the cursor field must fail the step.');
		} catch (FlowNodeException $exception) {
			$this->assertSame('cursor', $exception->getDetails()['kind']);
		}

		$this->assertTrue($this->ledger->proposals[0]['read']->failed);

	}//end testARecordWithoutTheCursorFieldFailsAndHolds()

	/**
	 * In a cursor loop every page proposes; only the last page says the read is complete.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
	 */
	public function testInACursorLoopEveryPageProposesAndTheLastCompletes(): void {
		$this->givenOwner();
		$this->givenIncremental();
		$this->synchronizationService->pages = [
			['objects' => [['id' => 'a', 'updated' => '2026-12-01T00:00:00Z']], 'next' => ['page' => 2]],
			['objects' => [['id' => 'b', 'updated' => '2026-12-02T00:00:00Z']], 'page' => 2],
		];

		$current = null;
		$passes = 0;
		do {
			$cursor = new FlowPageCursor(current: $current);
			$this->node->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'demo-sync'], $this->runContext() + [FlowPageCursor::CONTEXT_KEY => $cursor]));
			$current = $cursor->nextCursor();
			$passes++;
		} while ($cursor->hasNext() === true && $passes < 5);

		$this->assertCount(2, $this->ledger->proposals);
		$this->assertSame(['2026-12-01T00:00:00Z', '2026-12-02T00:00:00Z'], array_map(static fn (array $p): ?string => $p['read']->watermark, $this->ledger->proposals));
		$this->assertSame([false, true], array_map(static fn (array $p): bool => $p['read']->complete, $this->ledger->proposals));
		$this->assertSame([false, false], array_map(static fn (array $p): bool => $p['read']->failed, $this->ledger->proposals), 'a page that is not the last is not a failure');

	}//end testInACursorLoopEveryPageProposesAndTheLastCompletes()

	/**
	 * One synchronization reads many repositories: each item renders its own variables and its own cursor key.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-one-synchronization-reads-many-scopes-each-with-its-own-cursor-req-fng-002
	 */
	public function testOneSynchronizationReadsManyRepositoriesEachWithItsOwnCursor(): void {
		$this->givenOwner();
		$this->givenIncremental();
		$this->synchronizationService->pages = [
			['objects' => [['id' => 'a', 'updated' => '2026-12-01T00:00:00Z']]],
			['objects' => [['id' => 'b', 'updated' => '2026-12-09T00:00:00Z']]],
		];

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['repository' => 'acme/one', 'settings' => ['zone' => 'Europe/Amsterdam']]], ['json' => ['repository' => 'acme/two', 'settings' => ['zone' => 'Europe/Amsterdam']]]],
			[
				'synchronization' => 'demo-sync',
				'output' => 'page',
				'variables' => ['repository' => '{{ repository }}', 'timeZone' => '{{ settings.zone }}'],
				'cursorKey' => '{{ repository }}',
			],
			$this->runContext()
		));

		$this->assertSame(
			[['repository' => 'acme/one', 'timeZone' => 'Europe/Amsterdam'], ['repository' => 'acme/two', 'timeZone' => 'Europe/Amsterdam']],
			array_map(static fn (?SourceReadScope $scope): array => $scope->variables, $this->synchronizationService->scopes)
		);
		$this->assertSame(['acme/one', 'acme/two'], array_map(static fn (array $p): string => $p['read']->key, $this->ledger->proposals));
		$this->assertSame(['2026-12-01T00:00:00Z', '2026-12-09T00:00:00Z'], array_map(static fn (array $p): ?string => $p['read']->watermark, $this->ledger->proposals));
		$this->assertSame(['acme/one', 'acme/two'], array_map(static fn (array $item): string => $item['json']['repository'], $out), 'each page stays with its repository');

	}//end testOneSynchronizationReadsManyRepositoriesEachWithItsOwnCursor()

	/**
	 * Variables must be an object and a cursor key text.
	 *
	 * @return void
	 */
	public function testValidateRejectsListVariablesAndANonTextCursorKey(): void {
		foreach ([['variables' => ['a', 'b']], ['variables' => 'x'], ['cursorKey' => ['x']]] as $bad) {
			try {
				$this->node->validateConfig(['synchronization' => 'demo-sync'] + $bad);
				$this->fail('Refused: ' . json_encode($bad));
			} catch (UnexpectedValueException $exception) {
				$this->assertMatchesRegularExpression('/variables|cursorKey/', $exception->getMessage());
			}
		}

		$this->node->validateConfig(['synchronization' => 'demo-sync', 'variables' => [], 'cursorKey' => '']);
		$this->addToAssertionCount(1);

	}//end testValidateRejectsListVariablesAndANonTextCursorKey()

	/**
	 * Make the synchronization incremental on `updated`.
	 *
	 * @param array<string, mixed> $extra More sourceConfig.
	 *
	 * @return void
	 */
	private function givenIncremental(array $extra=[]): void {
		$this->synchronizationService->synchronizationExtra = [
			'syncMode' => 'incremental',
			'sourceConfig' => ['cursorField' => 'updated'] + $extra,
		];
	}//end givenIncremental()

	/**
	 * A context inside a flow run.
	 *
	 * @return array<string, mixed> The context.
	 */
	private function runContext(): array {
		return $this->context() + [FlowNodeSupport::RUN_CONTEXT_KEY => 'run-1'];
	}//end runContext()

	/**
	 * A run context naming an owner and a step.
	 *
	 * @return array<string, mixed> The context.
	 */
	private function context(): array {
		return ['triggeredBy' => 'alice', 'stepId' => 'step-paginate'];
	}//end context()

	/**
	 * A list of distinguishable source objects.
	 *
	 * @param int $count How many to build.
	 *
	 * @return array<int, array<string, string>> The objects.
	 */
	private function objects(int $count): array {
		$objects = [];
		for ($index = 0; $index < $count; $index++) {
			$objects[] = ['id' => 'obj-' . $index];
		}

		return $objects;
	}//end objects()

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
	 * A source answering with ONE object (`resultsPosition: "_object"`) yields
	 * that one object, wrapped as the legacy run wraps it, not its fields (#1968).
	 *
	 * @return void
	 */
	public function testASingleObjectSourceYieldsTheObjectNotItsFields(): void {
		$this->givenOwner();
		$this->synchronizationService->synchronizationExtra = ['sourceConfig' => ['resultsPosition' => '_object']];
		$this->synchronizationService->objects = ['id' => 'only', 'name' => 'The one object'];

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => ['trigger' => 'manual']]],
			['synchronization' => 'demo-sync', 'output' => 'page'],
			$this->context()
		));

		$this->assertCount(1, $out);
		$this->assertSame([['id' => 'only', 'name' => 'The one object']], $out[0]['json']['page']['results']);

	}//end testASingleObjectSourceYieldsTheObjectNotItsFields()

	/**
	 * A list-shaped source is unaffected by the single-object rule.
	 *
	 * @return void
	 */
	public function testAListSourceWithObjectPositionStaysAList(): void {
		$this->givenOwner();
		$this->synchronizationService->synchronizationExtra = ['sourceConfig' => ['resultsPosition' => '_object']];
		$this->synchronizationService->objects = [['id' => 'a'], ['id' => 'b']];

		$out = $this->node->execute(new FlowNodeCall(
			[['json' => []]],
			['synchronization' => 'demo-sync', 'output' => 'page'],
			$this->context()
		));

		$this->assertSame([['id' => 'a'], ['id' => 'b']], $out[0]['json']['page']['results']);

	}//end testAListSourceWithObjectPositionStaysAList()

	/**
	 * Build the recording subclass double.
	 *
	 * @return SynchronizationService The double.
	 */
	private function serviceDouble(): SynchronizationService {
		return new class extends SynchronizationService {
			/**
			 * The calls this double received, keyed by method.
			 *
			 * @var array<string, mixed>
			 */
			public array $received = [];

			/**
			 * The objects of the one page `fetchSourcePage()` answers when no pages are scripted.
			 *
			 * @var array<int, mixed>
			 */
			public array $objects = [];

			/**
			 * The pages `fetchSourcePage()` answers, in order; null for one page of `$objects`.
			 *
			 * @var list<array<string, mixed>>|null
			 */
			public ?array $pages = null;

			/**
			 * The cursor of every page read, in order.
			 *
			 * @var list<array|null>
			 */
			public array $cursors = [];

			/**
			 * The scope of every page read, in order.
			 *
			 * @var list<SourceReadScope|null>
			 */
			public array $scopes = [];

			/**
			 * When set, `fetchSourcePage()` throws this instead.
			 *
			 * @var Throwable|null
			 */
			public ?Throwable $throwOnFetch = null;

			/**
			 * When set, `getSynchronization()` throws this instead.
			 *
			 * @var Throwable|null
			 */
			public ?Throwable $throwOnResolve = null;

			/**
			 * Extra fields of the resolved synchronization record.
			 *
			 * @var array<string, mixed>
			 */
			public array $synchronizationExtra = [];

			/**
			 * Bypass the real constructor: nothing the overridden methods
			 * touch needs the real dependencies.
			 */
			public function __construct() {

			}//end __construct()

			/**
			 * Resolve a fixed synchronization object, recording the id.
			 *
			 * @param string|int|null $id The requested id.
			 * @param array $filters Unused here.
			 *
			 * @return ObjectEntity The synchronization object.
			 *
			 * @throws Throwable When the test configured a failure.
			 */
			public function getSynchronization(null|string|int $id = null, array $filters = []): ObjectEntity {
				$this->received['getSynchronization'] = $id;

				if ($this->throwOnResolve !== null) {
					throw $this->throwOnResolve;
				}

				$entity = new ObjectEntity();
				$entity->setUuid('44444444-4444-4444-4444-444444444444');
				$entity->setObject(['name' => 'Demo synchronization', 'sourceType' => 'api'] + $this->synchronizationExtra);

				return $entity;
			}//end getSynchronization()

			/**
			 * Record the cursor and answer the next scripted page.
			 *
			 * @param array      $synchronization The synchronization payload.
			 * @param array|null $cursor          The page's cursor.
			 * @param SourceReadScope|null $scope The read's variables and cursor key.
			 *
			 * @return array The page answer.
			 *
			 * @throws Throwable When the test configured a failure.
			 */
			public function fetchSourcePage(array $synchronization, ?array $cursor=null, ?SourceReadScope $scope=null): array {
				$this->received['fetchSourcePage'] = ['synchronization' => $synchronization, 'cursor' => $cursor, 'scope' => $scope];
				$this->scopes[] = $scope;
				$this->cursors[] = $cursor;

				if ($this->throwOnFetch !== null) {
					throw $this->throwOnFetch;
				}

				$page = ['objects' => $this->objects];
				if ($this->pages !== null) {
					$page = (array)array_shift($this->pages);
				}

				return array_merge(
					['objects' => [], 'page' => 1, 'endpoint' => '/items', 'failed' => false, 'status' => null, 'complete' => true, 'failureReason' => null, 'next' => null],
					$page
				);
			}//end fetchSourcePage()
		};
	}//end serviceDouble()
}//end class
