<?php

/**
 * The approval guard that closes the race between an approver and the
 * timeout sweep: a request past its `expiresAt` is refused with 409 even
 * though the sweep job has not processed it yet.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/approval-workflow/spec.md#scenario-approving-an-already-expired-request-is-refused
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use DateTime;
use OCA\Integriq\Exception\ApprovalStateException;
use OCA\Integriq\Service\ApprovalService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Notification\IManager as INotificationManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests ApprovalService::assertActionable() with real entities and dates.
 */
class ApprovalServiceAssertActionableTest extends TestCase
{

	/**
	 * Build the service; the guard touches no collaborator.
	 *
	 * @return ApprovalService The service.
	 */
	private function service(): ApprovalService {
		return new ApprovalService(
			ObjectServiceMockBuilder::make($this),
			$this->createMock(IUserSession::class),
			$this->createMock(IGroupManager::class),
			$this->createMock(INotificationManager::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(LoggerInterface::class),
		);

	}//end service()

	/**
	 * An approval request entity.
	 *
	 * @param array<string,mixed> $data The stored data.
	 *
	 * @return ObjectEntity The entity.
	 */
	private function request(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('approval-1');
		$entity->setObject($data);

		return $entity;

	}//end request()

	/**
	 * A pending request whose expiry is in the past is refused with 409.
	 *
	 * @return void
	 */
	public function testAPendingRequestPastItsExpiryIsRefusedWith409(): void {
		$request = $this->request(
			[
				'status'    => 'pending',
				'expiresAt' => (new DateTime('-1 hour'))->format('c'),
			]
		);

		try {
			$this->service()->assertActionable($request);
			$this->fail('An expired pending request must be refused');
		} catch (ApprovalStateException $e) {
			$this->assertSame(409, $e->getHttpStatus());
			$this->assertSame('Approval request has expired', $e->getMessage());
		}

	}//end testAPendingRequestPastItsExpiryIsRefusedWith409()

	/**
	 * A pending request with a future expiry, or none, can be acted on.
	 *
	 * @return void
	 */
	public function testAPendingRequestBeforeItsExpiryIsActionable(): void {
		$service = $this->service();

		$service->assertActionable($this->request(['status' => 'pending', 'expiresAt' => (new DateTime('+1 hour'))->format('c')]));
		$service->assertActionable($this->request(['status' => 'pending']));

		$this->addToAssertionCount(1);

	}//end testAPendingRequestBeforeItsExpiryIsActionable()

	/**
	 * A request that is no longer pending is refused with 409 and its status.
	 *
	 * @return void
	 */
	public function testARequestThatIsNotPendingIsRefusedWith409(): void {
		try {
			$this->service()->assertActionable($this->request(['status' => 'approved']));
			$this->fail('A resolved request must be refused');
		} catch (ApprovalStateException $e) {
			$this->assertSame(409, $e->getHttpStatus());
			$this->assertSame('Approval request is not pending (status: approved)', $e->getMessage());
		}

	}//end testARequestThatIsNotPendingIsRefusedWith409()

}//end class
