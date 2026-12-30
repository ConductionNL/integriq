<?php

/**
 * Unit tests for ContractTargetSecurer.
 *
 * The securer fixes a target uuid in an item's contract BEFORE the write, so
 * a second run (or a retry) can never create the same object twice. These
 * tests cover the paths the contract-match node tests do not reach: a claim
 * that lost the race to a contract that cannot be read or has no target yet,
 * a target uuid that cannot be saved, and how old a competing claim may be.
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
use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\ContractTargetSecurer;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for securing a target uuid before the write.
 */
class ContractTargetSecurerTest extends TestCase {

	/**
	 * The contract store double.
	 *
	 * @var SynchronizationContractServiceInterface&MockObject
	 */
	private $contracts;

	/**
	 * The securer under test.
	 *
	 * @var ContractTargetSecurer
	 */
	private ContractTargetSecurer $securer;

	/**
	 * Warnings the securer logged, with their context.
	 *
	 * @var array<int, array{0: string, 1: array}>
	 */
	private array $warnings = [];

	/**
	 * Build the securer with a contract store double.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->contracts = $this->createMock(SynchronizationContractServiceInterface::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters)
		);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(
			function (string $message, array $context = []): void {
				$this->warnings[] = [$message, $context];
			}
		);

		$this->securer = new ContractTargetSecurer($this->contracts, $l10n, $logger);
	}//end setUp()

	/**
	 * A create decision for one source object.
	 *
	 * @return array<string, mixed> The decision.
	 */
	private function createDecision(): array {
		return ['outcome' => 'create', 'originId' => 'bron-1', 'targetId' => null];
	}//end createDecision()

	/**
	 * Let the claim lose the race to the given existing contract.
	 *
	 * @param array<string, mixed>|null $existing The contract another run holds, or null when it cannot be read.
	 *
	 * @return void
	 */
	private function loseClaimTo(?array $existing): void {
		$this->contracts->method('claim')->willReturn(null);
		$entity = null;
		if ($existing !== null) {
			$entity = $this->createMock(ObjectEntity::class);
			$entity->method('jsonSerialize')->willReturn($existing);
		}

		$this->contracts->method('findObject')->willReturn($entity);
	}//end loseClaimTo()

	/**
	 * A lost claim whose contract cannot be read is not written, and the log says why.
	 *
	 * @return void
	 */
	public function testALostClaimWithoutAReadableContractIsLeftOut(): void {
		$this->loseClaimTo(null);
		$this->securer->startPage('sync-1', 'step-1');

		$this->assertNull($this->securer->secureOrRecord($this->createDecision(), null, 3));

		$this->assertCount(1, $this->warnings);
		$this->assertSame(3, $this->warnings[0][1]['item']);
		$this->assertSame('step-1', $this->warnings[0][1]['step']);
		$this->assertStringContainsString('"bron-1"', $this->warnings[0][0]);
		$this->assertStringContainsString('could not be read', $this->warnings[0][0]);
	}//end testALostClaimWithoutAReadableContractIsLeftOut()

	/**
	 * A lost claim to a contract without a target gives that contract one, and writes under it.
	 *
	 * @return void
	 */
	public function testALostClaimToAContractWithoutATargetAssignsOne(): void {
		$this->loseClaimTo(['uuid' => 'contract-1', 'originId' => 'bron-1', 'targetId' => '']);
		$persisted = null;
		$this->contracts->expects($this->once())->method('persist')->willReturnCallback(
			static function (array $contract) use (&$persisted): array {
				$persisted = $contract;
				return $contract;
			}
		);

		$decision = $this->securer->secure($this->createDecision(), null, 'sync-1');

		$this->assertSame('contract-1', $decision['contractUuid']);
		$this->assertNotSame('', $decision['targetId']);
		$this->assertSame($decision['targetId'], $persisted['targetId'], 'the written target is the saved one');
		$this->assertSame('claimed', $persisted['targetLastAction']);
	}//end testALostClaimToAContractWithoutATargetAssignsOne()

	/**
	 * A target uuid that cannot be saved stops the write of that object.
	 *
	 * @return void
	 */
	public function testATargetThatCannotBeSavedIsNotWritten(): void {
		$this->contracts->method('persist')->willThrowException(new RuntimeException('database down'));

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('could not be saved in its contract before the write: database down');

		$this->securer->secure(
			['outcome' => 'update', 'originId' => 'bron-1', 'targetId' => ''],
			['uuid' => 'contract-1', 'targetLastAction' => 'update'],
			'sync-1'
		);
	}//end testATargetThatCannotBeSavedIsNotWritten()

	/**
	 * A claim another run made within the hour holds the object; that run writes it.
	 *
	 * @return void
	 */
	public function testAFreshClaimOfAnotherRunIsSkipped(): void {
		$this->loseClaimTo(
			[
				'uuid' => 'contract-1',
				'targetId' => 'doel-1',
				'targetLastAction' => 'claimed',
				'sourceLastChecked' => (new DateTime())->format(DateTime::ATOM),
			]
		);

		$decision = $this->securer->secure($this->createDecision(), null, 'sync-1');

		$this->assertSame('skip', $decision['outcome']);
		$this->assertTrue($decision['heldByOtherRun']);
		$this->assertSame('doel-1', $decision['targetId']);
	}//end testAFreshClaimOfAnotherRunIsSkipped()

	/**
	 * A claim with no time, an unreadable time or an old time is taken over as an update.
	 *
	 * @return array<string, array{0: string}> The claim times.
	 */
	public static function staleClaimTimes(): array {
		return [
			'no time' => [''],
			'unreadable time' => ['geen datum'],
			'over an hour old' => [(new DateTime('-2 hours'))->format(DateTime::ATOM)],
		];
	}//end staleClaimTimes()

	/**
	 * A claim that is not fresh does not hold the object.
	 *
	 * @param string $claimedAt When the other run claimed it.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('staleClaimTimes')]
	public function testAStaleClaimIsUpdated(string $claimedAt): void {
		$this->loseClaimTo(
			[
				'uuid' => 'contract-1',
				'targetId' => 'doel-1',
				'targetLastAction' => 'claimed',
				'sourceLastChecked' => $claimedAt,
			]
		);

		$decision = $this->securer->secure($this->createDecision(), null, 'sync-1');

		$this->assertSame('update', $decision['outcome']);
		$this->assertSame('doel-1', $decision['targetId'], 'the existing target is reused, never a second object');
		$this->assertArrayNotHasKey('heldByOtherRun', $decision);
	}//end testAStaleClaimIsUpdated()
	/**
	 * A dry run claims and saves no contract; it keeps the decision, and leaves out only an invalid one.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#scenario-a-dry-run-claims-and-commits-no-contract
	 */
	public function testADryRunClaimsAndSavesNothing(): void {
		$this->contracts->expects($this->never())->method('claim');
		$this->contracts->expects($this->never())->method('persist');
		$this->securer->followRun(['mode' => 'dry-run']);
		$this->securer->startPage('sync-1', 'step-1');

		$this->assertSame($this->createDecision(), $this->securer->secureOrRecord($this->createDecision(), null, 0));
		$this->assertNull($this->securer->secureOrRecord(['outcome' => 'invalid', 'originId' => null], null, 1));
		$this->assertSame(0, $this->securer->leftOut());
	}//end testADryRunClaimsAndSavesNothing()

}//end class
