<?php

/**
 * Tests for the generic accounting-source pull and its listener.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\AccountingSource
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\AccountingSource;

use OCA\Integriq\Event\AccountingSourcePullRequestedEvent;
use OCA\Integriq\EventListener\AccountingSourcePullRequestedListener;
use OCA\Integriq\EventListener\ConnectionCallService;
use OCA\Integriq\Service\AccountingSource\AccountingSourcePullService;
use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCA\Integriq\Service\FlowReferenceResolver;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The pull resolves the connection, runs the source's pull flow and answers with the run's token answer.
 *
 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
 */
class AccountingSourcePullServiceTest extends TestCase {

	/**
	 * The flow runner double.
	 *
	 * @var EngineFlowRunnerInterface&MockObject
	 */
	private EngineFlowRunnerInterface $flows;

	/**
	 * A pull service whose connection resolves to a source with the given data.
	 *
	 * @param array<string,mixed>|null $sourceData The source's data; null: the connection is not linked.
	 *
	 * @return AccountingSourcePullService
	 */
	private function service(?array $sourceData): AccountingSourcePullService {
		$connections = $this->createMock(originalClassName: ConnectionCallService::class);
		$linked      = ['refusal' => ['code' => 'not-linked', 'reason' => 'not linked']];
		if ($sourceData !== null) {
			$source = new ObjectEntity();
			$source->setObject($sourceData);
			$linked = ['source' => $source, 'title' => 'Books', 'declaration' => []];
		}

		$connections->method('linkedSource')->willReturn($linked);
		$this->flows = $this->createMock(originalClassName: EngineFlowRunnerInterface::class);

		$references = $this->createMock(originalClassName: FlowReferenceResolver::class);
		$references->method('resolve')->willReturnCallback(static fn (string $reference): ?string => match ($reference) {
			'eboekhouden-pull' => 'flow-uuid-2',
			'ghost-slug'       => null,
			default            => $reference,
		});

		return new AccountingSourcePullService(connections: $connections, flows: $this->flows, references: $references);
	}//end service()

	/**
	 * An enabled source with a pull flow.
	 *
	 * @return array<string,mixed>
	 */
	private static function source(): array {
		return ['isEnabled' => true, 'configuration' => ['pullFlow' => 'flow-uuid-1']];
	}//end source()

	/**
	 * The run gets the pull in its context; its token answer is the answer.
	 *
	 * @return void
	 */
	public function testThePullAnswersWithWhatTheFlowLeftOnItsToken(): void {
		$service = $this->service(sourceData: self::source());
		$answer  = ['mutations' => [['id' => 11]], 'nextCursor' => 11, 'complete' => true];
		$this->flows->expects($this->once())->method('run')->with(
			'flow-uuid-1',
			AccountingSourcePullService::TRIGGER,
			['pull' => ['app' => 'shillinq', 'connection' => 'books', 'cursor' => 10, 'periodFrom' => '2026-01-01', 'periodTo' => '2026-01-31']]
		)->willReturn(['status' => 200, 'data' => ['context' => ['token' => ['answer' => $answer]]]]);

		$result = $service->pull(app: 'shillinq', page: ['connection' => 'books', 'cursor' => 10, 'periodFrom' => '2026-01-01', 'periodTo' => '2026-01-31']);

		$this->assertSame(expected: $answer, actual: $result);
	}//end testThePullAnswersWithWhatTheFlowLeftOnItsToken()

	/**
	 * A bounded pull hands its page limit to the flow in context.pull.
	 *
	 * @return void
	 */
	public function testABoundedPullHandsItsPageLimitToTheFlow(): void {
		$service = $this->service(sourceData: self::source());
		$pull    = ['app' => 'shillinq', 'connection' => 'books', 'cursor' => 500, 'periodFrom' => '', 'periodTo' => '', 'pageLimit' => 25];
		$this->flows->expects($this->once())->method('run')->with('flow-uuid-1', AccountingSourcePullService::TRIGGER, ['pull' => $pull])
			->willReturn(['status' => 200, 'data' => ['items' => [['json' => ['answer' => ['complete' => false]]]]]]);

		$answer = $service->pull(app: 'shillinq', page: ['connection' => 'books', 'cursor' => 500, 'pageLimit' => 25]);
		$this->assertSame(expected: ['complete' => false], actual: $answer);
	}//end testABoundedPullHandsItsPageLimitToTheFlow()

	/**
	 * A later page of a batch tells the flow it already holds the ledgers and relations.
	 *
	 * @return void
	 */
	public function testALaterPageSaysItHoldsTheMasterData(): void {
		$service = $this->service(sourceData: self::source());
		$pull    = ['app' => 'shillinq', 'connection' => 'books', 'cursor' => 7, 'periodFrom' => '', 'periodTo' => '', 'masterData' => false];
		$this->flows->expects($this->once())->method('run')->with('flow-uuid-1', AccountingSourcePullService::TRIGGER, ['pull' => $pull])
			->willReturn(['status' => 200, 'data' => ['items' => [['json' => ['answer' => ['complete' => true]]]]]]);

		$answer = $service->pull(app: 'shillinq', page: ['connection' => 'books', 'cursor' => 7, 'masterData' => false]);
		$this->assertSame(expected: ['complete' => true], actual: $answer);
	}//end testALaterPageSaysItHoldsTheMasterData()

	/**
	 * The records the caller holds reach the flow as `pull.known`; malformed entries and an empty map add nothing.
	 *
	 * @return void
	 */
	public function testThePullCarriesTheRecordsTheCallerHolds(): void {
		$service = $this->service(sourceData: self::source());
		$known   = ['e-boekhouden:adm:relation:201' => 'abc'];
		$pull    = ['app' => 'shillinq', 'connection' => 'books', 'cursor' => 0, 'periodFrom' => '', 'periodTo' => '', 'known' => $known];
		$this->flows->expects($this->exactly(2))->method('run')
			->willReturnCallback(static fn (string $flow, string $trigger, array $context): array => ['status' => 200, 'data' => ['items' => [['json' => ['answer' => $context]]]]]);

		$held = $service->pull(app: 'shillinq', page: ['connection' => 'books', 'known' => $known + ['e-boekhouden:adm:relation:202' => '', 3 => 'x']]);
		$none = $service->pull(app: 'shillinq', page: ['connection' => 'books', 'known' => []]);
		$this->assertSame(expected: ['pull' => $pull], actual: $held);
		$this->assertArrayNotHasKey(key: 'known', array: $none['pull']);
	}//end testThePullCarriesTheRecordsTheCallerHolds()

	/**
	 * The linked source's pull settings reach the flow as `pull.sourceSettings`.
	 *
	 * @return void
	 */
	public function testThePullCarriesTheLinkedSourcesPullSettings(): void {
		$data    = ['isEnabled' => true, 'configuration' => ['pullFlow' => 'flow-uuid-1', 'pullSettings' => ['administration' => '4711']]];
		$service = $this->service(sourceData: $data);
		$pull    = ['app' => 'shillinq', 'connection' => 'books', 'cursor' => 0, 'periodFrom' => '', 'periodTo' => '', 'sourceSettings' => ['administration' => '4711']];
		$this->flows->expects($this->once())->method('run')->with('flow-uuid-1', AccountingSourcePullService::TRIGGER, ['pull' => $pull])
			->willReturn(['status' => 200, 'data' => ['items' => [['json' => ['answer' => ['complete' => true]]]]]]);

		$this->assertSame(expected: ['complete' => true], actual: $service->pull(app: 'shillinq', page: ['connection' => 'books']));
	}//end testThePullCarriesTheLinkedSourcesPullSettings()

	/**
	 * A flow that cannot write its token answers through `answer` on its last item.
	 *
	 * @return void
	 */
	public function testThePullAnswersWithTheRunsLastItem(): void {
		$service = $this->service(sourceData: self::source());
		$answer  = ['ledgerAccounts' => [], 'nextCursor' => 0, 'complete' => true];
		$this->flows->method('run')->willReturn(['status' => 200, 'data' => ['context' => ['token' => []], 'items' => [['json' => ['answer' => $answer]]]]]);

		$this->assertSame(expected: $answer, actual: $service->pull(app: 'shillinq', page: ['connection' => 'books']));
	}//end testThePullAnswersWithTheRunsLastItem()

	/**
	 * No pull flow, a disabled source and an unlinked connection refuse without running anything.
	 *
	 * @return void
	 */
	public function testRefusalsRunNoFlow(): void {
		$cases = [
			'no-pull-flow'    => ['isEnabled' => true],
			'source-disabled' => ['isEnabled' => false, 'configuration' => ['pullFlow' => 'f']],
			'not-linked'      => null,
		];
		foreach ($cases as $code => $data) {
			$service = $this->service(sourceData: $data);
			$this->flows->expects($this->never())->method('run');
			$this->assertSame(expected: $code, actual: $service->pull(app: 'shillinq', page: ['connection' => 'books'])['refusal']['code']);
		}
	}//end testRefusalsRunNoFlow()

	/**
	 * A package names its pull flow by slug; the pull runs the flow that slug resolves to.
	 *
	 * @return void
	 */
	public function testAPackageNamesItsPullFlowBySlug(): void {
		$service = $this->service(sourceData: ['isEnabled' => true, 'configuration' => ['pullFlow' => 'eboekhouden-pull']]);
		$this->flows->expects($this->once())->method('run')->with('flow-uuid-2')->willReturn(['status' => 200, 'data' => ['items' => [['json' => ['answer' => ['complete' => true]]]]]]);

		$this->assertSame(expected: ['complete' => true], actual: $service->pull(app: 'shillinq', page: ['connection' => 'books']));
	}//end testAPackageNamesItsPullFlowBySlug()

	/**
	 * A slug that resolves to no flow runs no flow of its own: the run gets an empty flow id and the pull refuses.
	 *
	 * @return void
	 */
	public function testASlugThatResolvesToNoFlowEndsThePullWithPullFailed(): void {
		$service = $this->service(sourceData: ['isEnabled' => true, 'configuration' => ['pullFlow' => 'ghost-slug']]);
		$this->flows->expects($this->once())->method('run')->with('')->willReturn(['status' => 404, 'data' => [], 'reason' => 'no such flow']);

		$this->assertSame(expected: 'pull-failed', actual: $service->pull(app: 'shillinq', page: ['connection' => 'books'])['refusal']['code']);
	}//end testASlugThatResolvesToNoFlowEndsThePullWithPullFailed()

	/**
	 * A failed run refuses with pull-failed, a run without an answer with no-answer.
	 *
	 * @return void
	 */
	public function testAFailedRunRefuses(): void {
		$service = $this->service(sourceData: self::source());
		$this->flows->method('run')->willReturnOnConsecutiveCalls(
			['status' => 500, 'data' => [], 'reason' => 'boom'],
			['status' => 200, 'data' => ['context' => ['token' => []]]]
		);

		$this->assertSame(expected: 'pull-failed', actual: $service->pull(app: 'shillinq', page: ['connection' => 'books'])['refusal']['code']);
		$this->assertSame(expected: 'no-answer', actual: $service->pull(app: 'shillinq', page: ['connection' => 'books'])['refusal']['code']);
	}//end testAFailedRunRefuses()

	/**
	 * The listener answers the command with the page, a refusal, or pull-failed when the pull throws.
	 *
	 * @return void
	 */
	public function testTheListenerAnswersTheCommand(): void {
		$service = $this->createMock(originalClassName: AccountingSourcePullService::class);
		$service->method('pull')->willReturnOnConsecutiveCalls(
			['mutations' => [], 'nextCursor' => 0],
			['refusal' => ['code' => 'no-pull-flow', 'reason' => 'none']],
			$this->throwException(exception: new RuntimeException(message: 'down'))
		);
		$listener = new AccountingSourcePullRequestedListener(service: $service, logger: $this->createMock(originalClassName: LoggerInterface::class));

		$events = [];
		for ($i = 0; $i < 3; $i++) {
			$event = new AccountingSourcePullRequestedEvent(sourceApp: 'shillinq', connectionKey: 'books');
			$listener->handle(event: $event);
			$events[] = $event;
		}

		$this->assertSame(expected: ['mutations' => [], 'nextCursor' => 0], actual: $events[0]->getResult());
		$this->assertSame(expected: 'no-pull-flow', actual: $events[1]->getRefusal()['code']);
		$this->assertSame(expected: AccountingSourcePullRequestedListener::PULL_FAILED, actual: $events[2]->getRefusal()['code']);
	}//end testTheListenerAnswersTheCommand()
}//end class
