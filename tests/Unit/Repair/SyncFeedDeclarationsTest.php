<?php

/**
 * Integriq — the SyncFeedDeclarations repair step reports the sync and never throws.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/gateway-declared-data-feeds/specs/declared-data-feeds/spec.md#requirement-an-app-declares-its-data-feeds-in-a-file-req-ddf-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\SyncFeedDeclarations;
use OCA\Integriq\Service\FeedDeclarationService;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * SyncFeedDeclarations::run() with the sync service as a double.
 *
 * The "OpenRegister is not available" branch is not reachable here: the test
 * bootstrap always loads the OpenRegister ObjectService stub.
 */
#[CoversClass(SyncFeedDeclarations::class)]
class SyncFeedDeclarationsTest extends TestCase {

	/**
	 * A repair step whose container hands out the given sync service.
	 *
	 * @param FeedDeclarationService $service The sync service.
	 * @param LoggerInterface        $logger  The logger.
	 *
	 * @return SyncFeedDeclarations The step.
	 */
	private function step(FeedDeclarationService $service, LoggerInterface $logger): SyncFeedDeclarations {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->once())->method('get')->with(FeedDeclarationService::class)->willReturn($service);
		return new SyncFeedDeclarations($container, $logger);
	}//end step()

	/**
	 * The step names itself.
	 *
	 * @return void
	 */
	public function testName(): void {
		$step = new SyncFeedDeclarations($this->createMock(ContainerInterface::class), $this->createMock(LoggerInterface::class));

		$this->assertSame('Sync data feed declarations into Integriq feed endpoints (gateway-declared-data-feeds)', $step->getName());
	}//end testName()

	/**
	 * A sync with nothing refused reports its counts and "none".
	 *
	 * @return void
	 */
	public function testASyncReportsItsCounts(): void {
		$service = $this->createMock(FeedDeclarationService::class);
		$service->expects($this->once())->method('sync')->with()->willReturn(['created' => 2, 'updated' => 1, 'deleted' => 3, 'unchanged' => 4, 'refused' => []]);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('Integriq: feed endpoints created 2, updated 1, deleted 3, unchanged 4; refused: none');
		$output->expects($this->never())->method('warning');

		$this->step(service: $service, logger: $this->createMock(LoggerInterface::class))->run($output);
	}//end testASyncReportsItsCounts()

	/**
	 * The apps whose file was refused are named.
	 *
	 * @return void
	 */
	public function testRefusedAppsAreNamed(): void {
		$service = $this->createMock(FeedDeclarationService::class);
		$service->method('sync')->willReturn(
			['created' => 0, 'updated' => 0, 'deleted' => 0, 'unchanged' => 1, 'refused' => ['shillinq' => 'bad', 'learniq' => 'worse']]
		);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('Integriq: feed endpoints created 0, updated 0, deleted 0, unchanged 1; refused: shillinq, learniq');

		$this->step(service: $service, logger: $this->createMock(LoggerInterface::class))->run($output);
	}//end testRefusedAppsAreNamed()

	/**
	 * A failing sync is a warning and a logged error, never an exception.
	 *
	 * @return void
	 */
	public function testAFailingSyncDoesNotThrow(): void {
		$failure = new RuntimeException('database gone');
		$service = $this->createMock(FeedDeclarationService::class);
		$service->method('sync')->willThrowException($failure);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with('Integriq: the feed declaration sync failed: database gone');
		$output->expects($this->never())->method('info');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('Integriq: SyncFeedDeclarations failed', ['app' => 'integriq', 'exception' => $failure]);

		$this->step(service: $service, logger: $logger)->run($output);
	}//end testAFailingSyncDoesNotThrow()
}//end class
