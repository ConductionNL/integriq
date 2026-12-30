<?php

/**
 * Tests for SourceOwnedDeleteGuardListener.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/source-owned-records/spec.md#requirement-a-local-delete-of-a-source-owned-record-is-refused-unless-somebody-says-why-req-sor-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\SourceOwnedDeleteGuardListener;
use OCA\Integriq\EventListener\Synchronization\SyncedPairIndex;
use OCA\Integriq\Service\ListenerSchemaResolver;
use OCA\Integriq\Service\Ownership\LocalDeleteGuard;
use OCA\Integriq\Service\Ownership\OwnershipReadFailed;
use OCA\Integriq\Service\Ownership\OwnershipState;
use OCA\Integriq\Service\Ownership\RecordOwnershipService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectDeletingEvent;
use OCA\OpenRegister\Event\ObjectLeavingEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * A delete through OpenRegister's own path meets the ownership refusal.
 */
class SourceOwnedDeleteGuardListenerTest extends TestCase {

	/**
	 * The listener over an ownership answer.
	 *
	 * @param OwnershipState|RuntimeException $answer  What forObjectOrFail() answers, or throws.
	 * @param bool                            $ownRegister Whether the record sits in integriq's register.
	 *
	 * @return SourceOwnedDeleteGuardListener The listener.
	 */
	private function listener(OwnershipState|RuntimeException $answer, bool $ownRegister = false): SourceOwnedDeleteGuardListener {
		$ownership = $this->getMockBuilder(RecordOwnershipService::class)
			->disableOriginalConstructor()
			->onlyMethods(['forObjectOrFail'])
			->getMock();
		if ($answer instanceof RuntimeException) {
			$ownership->method('forObjectOrFail')->willThrowException($answer);
		} else {
			$ownership->method('forObjectOrFail')->willReturn($answer);
		}

		$schemas = $this->createMock(ListenerSchemaResolver::class);
		$schemas->method('isOwnRegister')->willReturn($ownRegister);

		return new SourceOwnedDeleteGuardListener($ownership, new LocalDeleteGuard(), new NullLogger(), $schemas, $this->pairs(mayOwn: true));

	}//end listener()

	/**
	 * A pair index that answers whether a synchronization can own the object.
	 *
	 * @param bool $mayOwn The answer.
	 *
	 * @return SyncedPairIndex
	 */
	private function pairs(bool $mayOwn): SyncedPairIndex {
		$pairs = $this->createMock(SyncedPairIndex::class);
		$pairs->method('mayOwn')->willReturn($mayOwn);
		return $pairs;

	}//end pairs()

	/**
	 * A record in a pair no synchronization reads or writes is not looked up, and its delete goes ahead.
	 *
	 * @return void
	 */
	public function testARecordNoSynchronizationCanOwnIsNotLookedUp(): void {
		$ownership = $this->getMockBuilder(RecordOwnershipService::class)
			->disableOriginalConstructor()
			->onlyMethods(['forObjectOrFail'])
			->getMock();
		$ownership->expects($this->never())->method('forObjectOrFail');
		$pairs = $this->createMock(SyncedPairIndex::class);
		$pairs->expects($this->once())->method('mayOwn')->with('4', '12')->willReturn(false);
		$listener = new SourceOwnedDeleteGuardListener($ownership, new LocalDeleteGuard(), new NullLogger(), $this->createMock(ListenerSchemaResolver::class), $pairs);

		$event = $this->deleting();
		$event->getObject()->setRegister('4');
		$event->getObject()->setSchema('12');
		$listener->handle($event);

		$this->assertFalse($event->isPropagationStopped());

	}//end testARecordNoSynchronizationCanOwnIsNotLookedUp()

	/**
	 * The event OpenRegister dispatches before deleting this object.
	 *
	 * @param array<string,mixed> $data The object's data.
	 *
	 * @return ObjectDeletingEvent The event.
	 */
	private function deleting(array $data = ['naam' => 'Jansen']): ObjectDeletingEvent {
		$entity = new ObjectEntity();
		$entity->setUuid('11111111-2222-4333-8444-555555555555');
		$entity->setObject($data);

		return new ObjectDeletingEvent($entity);

	}//end deleting()

	/**
	 * A record the BRP synchronisation owns.
	 *
	 * @return OwnershipState The state.
	 */
	private function owned(): OwnershipState {
		return new OwnershipState(OwnershipState::MODE_SOURCE, 'brp-haalcentraal', '999993653', null, true, false, null, 'sync-1', 'BRP personen');

	}//end owned()

	/**
	 * The delete button on any page no longer removes a source-owned record.
	 *
	 * @return void
	 */
	public function testAnOrdinaryDeleteOfASourceOwnedRecordIsStopped(): void {
		$event = $this->deleting();

		$this->listener($this->owned())->handle($event);

		$this->assertTrue($event->isPropagationStopped());
		$this->assertSame('source_owned', $event->getErrors()['code']);
		$this->assertStringContainsString('BRP personen', $event->getErrors()['message']);

	}//end testAnOrdinaryDeleteOfASourceOwnedRecordIsStopped()

	/**
	 * A source-owned record cannot be moved out of its register or schema either.
	 *
	 * @return void
	 */
	public function testAMoveOfASourceOwnedRecordIsStopped(): void {
		$entity = new ObjectEntity();
		$entity->setUuid('11111111-2222-4333-8444-555555555555');
		$entity->setObject(['naam' => 'Jansen']);
		$event = new ObjectLeavingEvent($entity);

		$this->listener($this->owned())->handle($event);

		$this->assertTrue($event->isPropagationStopped());
		$this->assertSame('source_owned', $event->getErrors()['code']);

	}//end testAMoveOfASourceOwnedRecordIsStopped()

	/**
	 * A local record is deleted as before.
	 *
	 * @return void
	 */
	public function testALocalRecordIsDeletedAsBefore(): void {
		$event = $this->deleting();

		$this->listener(OwnershipState::local())->handle($event);

		$this->assertFalse($event->isPropagationStopped());

	}//end testALocalRecordIsDeletedAsBefore()

	/**
	 * The override OwnershipController writes before deleting lets it through.
	 *
	 * @return void
	 */
	public function testADeleteWithAStatedReasonGoesAhead(): void {
		$event = $this->deleting([LocalDeleteGuard::OVERRIDE_KEY => ['reason' => 'duplicate, merged into 999993654', 'user' => 'behandelaar1']]);

		$this->listener($this->owned())->handle($event);

		$this->assertFalse($event->isPropagationStopped());

	}//end testADeleteWithAStatedReasonGoesAhead()

	/**
	 * The engine deleting what the source removed is the owner acting.
	 *
	 * @return void
	 */
	public function testTheEnginesOwnDeleteGoesAhead(): void {
		$event = $this->deleting();
		$listener = $this->listener($this->owned());

		SourceOwnedDeleteGuardListener::whileTheEngineDeletes(fn () => $listener->handle($event));

		$this->assertFalse($event->isPropagationStopped());

		$after = $this->deleting();
		$listener->handle($after);
		$this->assertTrue($after->isPropagationStopped(), 'the bypass ends with the engine delete');

	}//end testTheEnginesOwnDeleteGoesAhead()

	/**
	 * A guard that fails on a record outside integriq does not block that delete.
	 *
	 * @return void
	 */
	public function testAGuardThatFailsOutsideIntegriqDoesNotBlockDeletes(): void {
		$event = $this->deleting();

		$this->listener(new RuntimeException('no contracts table'))->handle($event);

		$this->assertFalse($event->isPropagationStopped());

	}//end testAGuardThatFailsOutsideIntegriqDoesNotBlockDeletes()

	/**
	 * A guard that fails on a record in integriq's register refuses the delete.
	 *
	 * @return void
	 */
	public function testAGuardThatFailsInIntegriqsRegisterRefusesTheDelete(): void {
		$event = $this->deleting();

		$this->listener(new RuntimeException('no contracts table'), ownRegister: true)->handle($event);

		$this->assertTrue($event->isPropagationStopped());
		$this->assertSame('source_owned_unverified', $event->getErrors()['code']);
		$this->assertSame(503, $event->getErrors()['status']);

	}//end testAGuardThatFailsInIntegriqsRegisterRefusesTheDelete()

	/**
	 * A failed synchronisation read after a contract was found refuses the delete anywhere.
	 *
	 * @return void
	 */
	public function testAFailedReadAfterAContractWasFoundRefusesTheDelete(): void {
		$event = $this->deleting();

		$this->listener(new OwnershipReadFailed('the synchronization read failed', contractFound: true))->handle($event);

		$this->assertTrue($event->isPropagationStopped());
		$this->assertSame('source_owned_unverified', $event->getErrors()['code']);

	}//end testAFailedReadAfterAContractWasFoundRefusesTheDelete()

	/**
	 * A record without a uuid has no ownership to look up and is not stopped.
	 *
	 * @return void
	 */
	public function testARecordWithoutAUuidIsNotLookedUp(): void {
		$ownership = $this->getMockBuilder(RecordOwnershipService::class)
			->disableOriginalConstructor()
			->onlyMethods(['forObjectOrFail'])
			->getMock();
		$ownership->expects($this->never())->method('forObjectOrFail');
		$listener = new SourceOwnedDeleteGuardListener($ownership, new LocalDeleteGuard(), new NullLogger(), $this->createMock(ListenerSchemaResolver::class), $this->pairs(mayOwn: true));

		$entity = new ObjectEntity();
		$entity->setObject(['naam' => 'Jansen']);
		$event = new ObjectDeletingEvent($entity);
		$listener->handle($event);

		$this->assertFalse($event->isPropagationStopped());

	}//end testARecordWithoutAUuidIsNotLookedUp()

}//end class
