<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Exchange;

use OCA\Integriq\Service\Exchange\ExchangeJobService;
use OCA\Integriq\Service\Exchange\ExchangeRecordCounts;
use OCA\Integriq\Service\Exchange\ExchangeRunRules;
use OCA\Integriq\Service\Exchange\ExchangeTargetDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The decisions an exchange job run makes: scope, status, counts and refusals.
 */
#[CoversClass(ExchangeRunRules::class)]
#[UsesClass(ExchangeJobService::class)]
#[UsesClass(ExchangeRecordCounts::class)]
#[UsesClass(\OCA\Integriq\Service\Exchange\ExchangeJobOutcome::class)]
final class ExchangeRunRulesTest extends TestCase {

	private function rules(): ExchangeRunRules {
		return new ExchangeRunRules();
	}//end rules()

	public function testTheScopeIsTheStoredArrayOrEmpty(): void {
		$this->assertSame(['recordIds' => ['a']], $this->rules()->scopeOf(['exchangeScope' => ['recordIds' => ['a']]]));
		$this->assertSame([], $this->rules()->scopeOf([]));
		$this->assertSame([], $this->rules()->scopeOf(['exchangeScope' => 'everything']));
	}//end testTheScopeIsTheStoredArrayOrEmpty()

	public function testWithoutRequestedIdsEveryRecordRuns(): void {
		$records = [['recordId' => 'a'], ['recordId' => 'b']];

		$this->assertSame($records, $this->rules()->onlyRequested($records, []));
		$this->assertSame($records, $this->rules()->onlyRequested($records, ['recordIds' => []]));
		$this->assertSame($records, $this->rules()->onlyRequested($records, ['recordIds' => 'a']));
	}//end testWithoutRequestedIdsEveryRecordRuns()

	public function testOnlyTheRequestedRecordsRunAndIdsCompareAsText(): void {
		$records = [['recordId' => 'a'], ['recordId' => 7], ['recordId' => 'c'], ['other' => 1]];

		$kept = $this->rules()->onlyRequested($records, ['recordIds' => ['c', 7]]);

		$this->assertSame([['recordId' => 7], ['recordId' => 'c']], $kept);
	}//end testOnlyTheRequestedRecordsRunAndIdsCompareAsText()

	public function testARefusalNamesTheOwnerAppsAnswerOrTheGenericReason(): void {
		$this->assertSame('The owning app did not take the received records.', $this->rules()->refusalDetail(ExchangeTargetDispatcher::CODE_NO_OWNER_ANSWER));
		$this->assertSame('The target cannot run this job.', $this->rules()->refusalDetail('anything-else'));
	}//end testARefusalNamesTheOwnerAppsAnswerOrTheGenericReason()

	public function testAFailureCarriesItsCodeAndDetail(): void {
		$outcome = $this->rules()->failure('no-target', 'The target is gone.');

		$this->assertSame(ExchangeJobService::STATUS_FAILED, $outcome->status);
		$this->assertSame('no-target: The target is gone.', $outcome->message);
	}//end testAFailureCarriesItsCodeAndDetail()

	public function testTheDeliveredStatusFollowsHowManyWereAccepted(): void {
		$rules = $this->rules();

		$this->assertSame(ExchangeJobService::STATUS_SUCCEEDED, $rules->deliveredStatus(new ExchangeRecordCounts(processed: 3, accepted: 3)));
		$this->assertSame(ExchangeJobService::STATUS_FAILED, $rules->deliveredStatus(new ExchangeRecordCounts(processed: 3, accepted: 0)));
		$this->assertSame(ExchangeJobService::STATUS_PARTIAL, $rules->deliveredStatus(new ExchangeRecordCounts(processed: 3, accepted: 1)));
	}//end testTheDeliveredStatusFollowsHowManyWereAccepted()

	public function testDeliveryCountsUseTheAnnouncedCountOrTheAcceptedList(): void {
		$records = [['recordId' => 'a'], ['recordId' => 'b'], ['recordId' => 'c']];

		$announced = $this->rules()->deliveryCounts($records, ['acceptedCount' => 2, 'accepted' => ['a']]);
		$listed    = $this->rules()->deliveryCounts($records, ['accepted' => ['a', 'b']]);

		$this->assertSame(3, $announced->processed);
		$this->assertSame(2, $announced->accepted);
		$this->assertSame(3, $listed->processed);
		$this->assertSame(2, $listed->accepted);
	}//end testDeliveryCountsUseTheAnnouncedCountOrTheAcceptedList()

	public function testAJobThatIsNotQueuedDoesNotRunAgain(): void {
		$this->assertNull($this->rules()->notQueued([]));
		$this->assertNull($this->rules()->notQueued(['exchangeStatus' => ExchangeJobService::STATUS_QUEUED]));

		$this->assertSame(
			['level' => 'WARNING', 'message' => 'Exchange job is running, not queued; it did not run again.'],
			$this->rules()->notQueued(['exchangeStatus' => ExchangeJobService::STATUS_RUNNING])
		);
	}//end testAJobThatIsNotQueuedDoesNotRunAgain()

	public function testARefusalOutcomeNamesTheOwnerAppAndTheDecision(): void {
		$outcome = $this->rules()->refusal(['ownerApp' => 'learniq'], ['code' => 'no-owner-answer', 'reason' => 'Nobody answered.']);

		$this->assertSame(ExchangeJobService::STATUS_REFUSED, $outcome->status);
		$this->assertSame('Refused by learniq: no-owner-answer Nobody answered.', $outcome->message);
	}//end testARefusalOutcomeNamesTheOwnerAppAndTheDecision()
}//end class
