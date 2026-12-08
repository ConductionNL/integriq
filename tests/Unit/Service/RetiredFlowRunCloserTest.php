<?php

/**
 * Unit tests for RetiredFlowRunCloser: a rejected approval closes the retired flow run it paused.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/flow-orchestration/spec.md#requirement-approval-step-suspends-and-resumes-the-flow-run-req-005
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\RetiredFlowRunCloser;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Closing the flow_run of a rejected or dead-lettered approval.
 */
#[CoversClass(RetiredFlowRunCloser::class)]
#[UsesClass(RegisterSave::class)]
class RetiredFlowRunCloserTest extends TestCase {

	private ObjectService&MockObject $objects;

	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * An entity carrying this data.
	 *
	 * @param array<string,mixed> $data The object.
	 * @param string              $uuid The uuid.
	 *
	 * @return ObjectEntity
	 */
	private static function entity(array $data, string $uuid = ''): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($data);
		$entity->setUuid($uuid);
		return $entity;
	}//end entity()

	public function testAnApprovalWithoutAFlowRunClosesNothing(): void {
		$this->objects->expects(self::never())->method('find');
		$this->objects->expects(self::never())->method('saveObject');

		$closer = new RetiredFlowRunCloser($this->objects, $this->logger);

		self::assertNull($closer->closeOnRejection(self::entity(['status' => 'rejected', 'flowRunId' => ''])));
		self::assertNull($closer->closeOnRejection(self::entity(['status' => 'rejected'])));
	}//end testAnApprovalWithoutAFlowRunClosesNothing()

	/**
	 * The approval status and the run status it closes with.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:string}>
	 */
	public static function decisions(): array {
		return [
			'rejected' => [['status' => 'rejected'], 'stopped'],
			'no status' => [[], 'stopped'],
			'dead letter' => [['status' => 'dead_letter'], 'dead_letter'],
		];
	}//end decisions()

	#[DataProvider('decisions')]
	public function testTheFlowRunIsClosedWithTheMatchingStatus(array $approval, string $expected): void {
		$run = self::entity(['flow' => 'f-1', 'status' => 'paused'], 'run-1');
		$this->objects->expects(self::once())->method('find')->willReturnCallback(
			function ($id, ?ObjectFindOptions $options, bool $rbac, bool $multitenancy) use ($run): ObjectEntity {
				self::assertSame('run-1', $id);
				self::assertSame(['integriq', 'flow_run'], [$options->register, $options->schema]);
				self::assertSame([false, false], [$rbac, $multitenancy]);
				return $run;
			}
		);
		$closed = new ObjectEntity();
		$saved = null;
		$this->objects->expects(self::once())->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options, bool $rbac, bool $multitenancy) use (&$saved, $closed): ObjectEntity {
				self::assertSame(expected: [false, false], actual: [$rbac, $multitenancy]);
				$saved = [$object, $options];
				return $closed;
			}
		);

		$result = (new RetiredFlowRunCloser($this->objects, $this->logger))->closeOnRejection(self::entity($approval + ['flowRunId' => 'run-1']));

		self::assertSame($closed, $result);
		[$object, $options] = $saved;
		self::assertSame('f-1', $object['flow']);
		self::assertSame($expected, $object['status']);
		self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T/', $object['finishedAt']);
		self::assertSame(['integriq', 'flow_run', 'run-1'], [$options->target->register, $options->target->schema, $options->uuid]);
	}//end testTheFlowRunIsClosedWithTheMatchingStatus()

	public function testAGoneFlowRunIsLoggedAndNothingSaved(): void {
		$this->objects->method('find')->willThrowException(new DoesNotExistException('gone'));
		$this->objects->expects(self::never())->method('saveObject');
		$this->logger->expects(self::once())->method('warning')
			->with('RetiredFlowRunCloser: flow_run for rejected approval_request no longer exists', ['flowRunId' => 'run-9']);

		self::assertNull((new RetiredFlowRunCloser($this->objects, $this->logger))->closeOnRejection(self::entity(['flowRunId' => 'run-9'])));
	}//end testAGoneFlowRunIsLoggedAndNothingSaved()
}//end class
