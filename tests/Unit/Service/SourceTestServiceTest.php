<?php

/**
 * Unit tests for SourceTestService (connection-registry, umbrella D7).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/connection-registry/spec.md#requirement-the-health-job-probes-linked-sources-every-hour-req-conn-005
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\NextcloudFolderFiles;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\SourceTestService;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The shared test call: persistLog false, and three readable outcomes.
 */
class SourceTestServiceTest extends TestCase {

	/**
	 * A source entity.
	 *
	 * @return ObjectEntity
	 */
	private function source(): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('s-1');
		$source->setObject(['location' => 'https://example.nl']);

		return $source;
	}//end source()

	/**
	 * A call log entity.
	 *
	 * @param array<string,mixed> $data The log data.
	 *
	 * @return ObjectEntity
	 */
	private function callLog(array $data): ObjectEntity {
		$log = new ObjectEntity();
		$log->setObject($data);

		return $log;
	}//end callLog()

	/**
	 * A response comes back with its code, and no call log is persisted. The
	 * call carries no ExecutionTraceContext (the null before persistLog), so an
	 * ad-hoc test call records no trace.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-an-ad-hoc-source-test-call-outside-any-entry-point-produces-no-trace
	 */
	public function testResponseOutcome(): void {
		$callService = $this->getMockBuilder(className: CallService::class)->disableOriginalConstructor()->onlyMethods(['call'])->getMock();
		$callService->expects($this->once())->method('call')
			->with($this->anything(), '', 'GET', [], false, true, false, false, false, null, null, false)
			->willReturn($this->callLog(data: ['response' => ['statusCode' => 503, 'statusMessage' => 'Service Unavailable']]));

		$service = new SourceTestService(callService: $callService, logger: $this->createMock(originalClassName: LoggerInterface::class));
		$outcome = $service->run($this->source());

		$this->assertSame(expected: SourceTestService::OUTCOME_RESPONSE, actual: $outcome['outcome']);
		$this->assertSame(expected: 503, actual: $outcome['statusCode']);
		$this->assertSame(expected: 'Service Unavailable', actual: $outcome['statusMessage']);
	}//end testResponseOutcome()

	/**
	 * An early-exit log without a response is its own outcome.
	 *
	 * @return void
	 */
	public function testNoResponseOutcome(): void {
		$callService = $this->getMockBuilder(className: CallService::class)->disableOriginalConstructor()->onlyMethods(['call'])->getMock();
		$callService->method('call')->willReturn($this->callLog(data: ['statusCode' => 409, 'statusMessage' => 'Source is disabled']));

		$service = new SourceTestService(callService: $callService, logger: $this->createMock(originalClassName: LoggerInterface::class));
		$outcome = $service->run($this->source());

		$this->assertSame(expected: SourceTestService::OUTCOME_NO_RESPONSE, actual: $outcome['outcome']);
		$this->assertSame(expected: 409, actual: $outcome['statusCode']);
	}//end testNoResponseOutcome()

	/**
	 * An exception is caught, logged and returned as failed.
	 *
	 * @return void
	 */
	public function testFailedOutcome(): void {
		$callService = $this->getMockBuilder(className: CallService::class)->disableOriginalConstructor()->onlyMethods(['call'])->getMock();
		$callService->method('call')->willThrowException(new \RuntimeException('connection refused'));
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('error');

		$outcome = (new SourceTestService(callService: $callService, logger: $logger))->run($this->source());

		$this->assertSame(expected: SourceTestService::OUTCOME_FAILED, actual: $outcome['outcome']);
		$this->assertSame(expected: 'connection refused', actual: $outcome['error']);
		$this->assertNull(actual: $outcome['statusCode']);
	}//end testFailedOutcome()

	/**
	 * A folder in Nextcloud Files is tested through its files, with no HTTP call.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-folder-in-nextcloud-files-is-a-watched-source-req-sftp-003
	 */
	public function testAFolderSourceIsTestedThroughItsFiles(): void {
		$callService = $this->getMockBuilder(className: CallService::class)->disableOriginalConstructor()->onlyMethods(['call'])->getMock();
		$callService->expects($this->never())->method('call');
		$folder = $this->getMockBuilder(className: NextcloudFolderFiles::class)->disableOriginalConstructor()->onlyMethods(['test'])->getMock();
		$folder->method('test')->willReturnOnConsecutiveCalls(
			['ok' => false, 'message' => 'The folder "/Woo/inkomend" does not exist in the Files of the source\'s owner.'],
			['ok' => true, 'message' => 'The folder /Woo/inkomend holds 2 files.']
		);
		$source = new ObjectEntity();
		$source->setUuid('s-2');
		$source->setObject(['type' => 'nextcloud-folder', 'configuration' => ['ownerUid' => 'woo-intake', 'rootPath' => 'Woo/inkomend']]);
		$logger  = $this->createMock(originalClassName: LoggerInterface::class);
		$service = new SourceTestService(callService: $callService, logger: $logger, folderFiles: $folder);

		$failed = $service->run(source: $source);
		$passed = $service->run(source: $source);

		$this->assertSame(expected: [SourceTestService::OUTCOME_FAILED, null], actual: [$failed['outcome'], $failed['statusCode']]);
		$this->assertStringContainsString(needle: '/Woo/inkomend', haystack: $failed['error']);
		$this->assertSame(
			expected: [SourceTestService::OUTCOME_RESPONSE, 200, 'The folder /Woo/inkomend holds 2 files.'],
			actual: [$passed['outcome'], $passed['statusCode'], $passed['statusMessage']]
		);
	}//end testAFolderSourceIsTestedThroughItsFiles()
}//end class
