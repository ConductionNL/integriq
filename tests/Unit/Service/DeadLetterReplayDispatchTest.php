<?php

/**
 * Unit tests for DeadLetterReplayDispatch.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\DeadLetterReplayDispatch;
use OCA\Integriq\Service\Exchange\ExchangeRejectionService;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Where a replayed dead letter goes when the targets cannot be resolved, and where an exchange rejection goes.
 */
#[CoversClass(DeadLetterReplayDispatch::class)]
final class DeadLetterReplayDispatchTest extends TestCase {

	/** @var ContainerInterface&MockObject */
	private ContainerInterface $container;

	/**
	 * A fresh container per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->container = $this->createMock(ContainerInterface::class);
	}//end setUp()

	/**
	 * The dispatch over the mocked container.
	 *
	 * @return DeadLetterReplayDispatch
	 */
	private function dispatch(): DeadLetterReplayDispatch {
		return new DeadLetterReplayDispatch(container: $this->container, logger: $this->createMock(LoggerInterface::class));
	}//end dispatch()

	/**
	 * A synchronization service the container cannot resolve is a reported failure, not an exception.
	 *
	 * @return void
	 */
	public function testAnUnresolvableSynchronizationServiceIsReported(): void {
		$this->container->method('get')->willThrowException(new \RuntimeException('no service'));

		$this->assertSame(
			'Replay unavailable: SynchronizationService could not be resolved.',
			$this->dispatch()->attempt(data: ['synchronization' => 'sync-1'], id: 'dl-1')
		);
	}//end testAnUnresolvableSynchronizationServiceIsReported()

	/**
	 * An exchange rejection resubmits through the exchange service and answers the rejection it returns.
	 *
	 * @return void
	 */
	public function testAnExchangeRejectionIsResubmitted(): void {
		$rejection = $this->createMock(ObjectEntity::class);
		$exchange  = $this->createMock(ExchangeRejectionService::class);
		$exchange->expects($this->once())->method('resubmit')->with(rejectionId: 'rej-1', actor: 'admin')->willReturn(['rejection' => $rejection]);
		$this->container->method('get')->with(ExchangeRejectionService::class)->willReturn($exchange);

		$this->assertSame($rejection, $this->dispatch()->resubmitRejection(rejectionId: 'rej-1', actor: 'admin'));
	}//end testAnExchangeRejectionIsResubmitted()

	/**
	 * When the container answers something else, nothing is resubmitted.
	 *
	 * @return void
	 */
	public function testAnUnexpectedServiceResubmitsNothing(): void {
		$this->container->method('get')->willReturn(new \stdClass());

		$this->assertNull($this->dispatch()->resubmitRejection(rejectionId: 'rej-1', actor: 'admin'));
	}//end testAnUnexpectedServiceResubmitsNothing()
}//end class
