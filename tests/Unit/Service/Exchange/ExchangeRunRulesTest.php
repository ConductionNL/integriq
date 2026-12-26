<?php

/**
 * ExchangeRunRules: the small decisions an exchange job makes about its scope, its records and its outcome.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Exchange
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Exchange;

use OCA\Integriq\Service\Exchange\ExchangeJobOutcome;
use OCA\Integriq\Service\Exchange\ExchangeJobService;
use OCA\Integriq\Service\Exchange\ExchangeRecordCounts;
use OCA\Integriq\Service\Exchange\ExchangeRunRules;
use OCA\Integriq\Service\Exchange\ExchangeTargetDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Each rule is checked on both of its outcomes, so a flipped condition fails a test.
 */
#[CoversClass(ExchangeRunRules::class)]
#[UsesClass(ExchangeJobOutcome::class)]
#[UsesClass(ExchangeRecordCounts::class)]
class ExchangeRunRulesTest extends TestCase {

	/**
	 * The rules under test.
	 *
	 * @var ExchangeRunRules
	 */
	private ExchangeRunRules $rules;

	/**
	 * Build the rules.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->rules = new ExchangeRunRules();
	}//end setUp()

	/**
	 * A scope that is an array is returned as given; anything else is no scope.
	 *
	 * @return void
	 */
	public function testScopeIsTheArrayTheJobCarriesOrNothing(): void {
		$scope = ['recordIds' => ['a', 'b']];
		$this->assertSame($scope, $this->rules->scopeOf(['exchangeScope' => $scope]));
		$this->assertSame([], $this->rules->scopeOf(['exchangeScope' => 'everything']));
		$this->assertSame([], $this->rules->scopeOf([]));
	}//end testScopeIsTheArrayTheJobCarriesOrNothing()

	/**
	 * Without a list of ids every record is kept, in order and re-indexed.
	 *
	 * @return void
	 */
	public function testNoRequestedIdsKeepsEveryRecord(): void {
		$records = [3 => ['recordId' => 'a'], 7 => ['recordId' => 'b']];
		$expected = [['recordId' => 'a'], ['recordId' => 'b']];

		$this->assertSame($expected, $this->rules->onlyRequested($records, []));
		$this->assertSame($expected, $this->rules->onlyRequested($records, ['recordIds' => []]));
		$this->assertSame($expected, $this->rules->onlyRequested($records, ['recordIds' => 'a']));
	}//end testNoRequestedIdsKeepsEveryRecord()

	/**
	 * Requested ids select records, and a numeric id matches its string form.
	 *
	 * @return void
	 */
	public function testRequestedIdsSelectTheirRecordsOnly(): void {
		$records = [
			['recordId' => 'a'],
			['recordId' => '12'],
			['recordId' => 'c'],
			['other' => 'no id'],
		];

		$picked = $this->rules->onlyRequested($records, ['recordIds' => ['c', 12]]);

		$this->assertSame([['recordId' => '12'], ['recordId' => 'c']], $picked);
	}//end testRequestedIdsSelectTheirRecordsOnly()

	/**
	 * Only the owner's silence has its own sentence.
	 *
	 * @return void
	 */
	public function testRefusalDetailNamesTheOwnersSilence(): void {
		$this->assertSame(
			'The owning app did not take the received records.',
			$this->rules->refusalDetail(ExchangeTargetDispatcher::CODE_NO_OWNER_ANSWER)
		);
		$this->assertSame('The target cannot run this job.', $this->rules->refusalDetail('anything-else'));
	}//end testRefusalDetailNamesTheOwnersSilence()

	/**
	 * A failure carries its code and detail in the message.
	 *
	 * @return void
	 */
	public function testFailureIsAFailedOutcomeWithCodeAndDetail(): void {
		$outcome = $this->rules->failure('boom', 'it broke');

		$this->assertSame(ExchangeJobService::STATUS_FAILED, $outcome->status);
		$this->assertSame('boom: it broke', $outcome->message);
	}//end testFailureIsAFailedOutcomeWithCodeAndDetail()

	/**
	 * Everything accepted succeeds, nothing accepted fails, the rest is partial.
	 *
	 * @return void
	 */
	public function testDeliveredStatusFollowsTheAcceptedCount(): void {
		$this->assertSame(
			ExchangeJobService::STATUS_SUCCEEDED,
			$this->rules->deliveredStatus(new ExchangeRecordCounts(processed: 4, accepted: 4))
		);
		$this->assertSame(
			ExchangeJobService::STATUS_FAILED,
			$this->rules->deliveredStatus(new ExchangeRecordCounts(processed: 4, accepted: 0))
		);
		$this->assertSame(
			ExchangeJobService::STATUS_PARTIAL,
			$this->rules->deliveredStatus(new ExchangeRecordCounts(processed: 4, accepted: 3))
		);
	}//end testDeliveredStatusFollowsTheAcceptedCount()

	/**
	 * A landed import counts what the owner says; an export counts the ids it lists.
	 *
	 * @return void
	 */
	public function testDeliveryCountsReadTheAnswerOrTheAcceptedList(): void {
		$records = [['recordId' => 'a'], ['recordId' => 'b'], ['recordId' => 'c']];

		$import = $this->rules->deliveryCounts($records, ['acceptedCount' => 2, 'accepted' => []]);
		$this->assertSame(3, $import->processed);
		$this->assertSame(2, $import->accepted);

		$export = $this->rules->deliveryCounts($records, ['accepted' => ['a', 'b', 'c']]);
		$this->assertSame(3, $export->processed);
		$this->assertSame(3, $export->accepted);
	}//end testDeliveryCountsReadTheAnswerOrTheAcceptedList()

	/**
	 * A queued job (or one with no status) runs; any other status is a warning that it did not run again.
	 *
	 * @return void
	 */
	public function testOnlyAQueuedJobRuns(): void {
		$this->assertNull($this->rules->notQueued([]));
		$this->assertNull($this->rules->notQueued(['exchangeStatus' => ExchangeJobService::STATUS_QUEUED]));

		$this->assertSame(
			[
				'level' => 'WARNING',
				'message' => 'Exchange job is succeeded, not queued; it did not run again.',
			],
			$this->rules->notQueued(['exchangeStatus' => ExchangeJobService::STATUS_SUCCEEDED])
		);
	}//end testOnlyAQueuedJobRuns()

	/**
	 * A refusal names the owning app and the decision's code and reason.
	 *
	 * @return void
	 */
	public function testRefusalNamesTheOwnerAndTheDecision(): void {
		$outcome = $this->rules->refusal(
			['ownerApp' => 'pipelinq'],
			['code' => 'not-allowed', 'reason' => 'No consent.']
		);

		$this->assertSame(ExchangeJobService::STATUS_REFUSED, $outcome->status);
		$this->assertSame('Refused by pipelinq: not-allowed No consent.', $outcome->message);

		$anonymous = $this->rules->refusal([], ['code' => 'x', 'reason' => 'y']);
		$this->assertSame('Refused by : x y', $anonymous->message);
	}//end testRefusalNamesTheOwnerAndTheDecision()
}//end class
