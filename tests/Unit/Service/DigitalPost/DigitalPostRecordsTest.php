<?php

/**
 * Integriq — digital post source configuration and message storage tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\DigitalPost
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
 * @spec openspec/specs/digital-post-adapter/spec.md#requirement-a-send-is-a-typed-command-with-a-tracked-message-req-dpa-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\DigitalPost;

use OCA\Integriq\Service\ConnectionStore;
use OCA\Integriq\Service\DigitalPost\DigitalPostRecords;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A source's configuration is read in every stored shape, and a message that
 * cannot be stored gives null instead of an exception.
 */
class DigitalPostRecordsTest extends TestCase {

	/**
	 * Records over a source that holds the given configuration, or none.
	 *
	 * @param mixed $config The stored configuration, or null for no such source.
	 * @param OrObjectService|null $objectService The object service, or a plain mock.
	 *
	 * @return DigitalPostRecords The records under test.
	 */
	private function records(mixed $config, ?OrObjectService $objectService = null): DigitalPostRecords {
		$store = $this->getMockBuilder(ConnectionStore::class)
			->disableOriginalConstructor()
			->onlyMethods(['findSourceBySlug', 'readSourceRaw'])
			->getMock();
		$store->method('readSourceRaw')->willReturnArgument(0);
		if ($config === null) {
			$store->method('findSourceBySlug')->willReturn(null);
		} else {
			$source = $this->createMock(ObjectEntity::class);
			$source->method('getObject')->willReturn(['configuration' => $config]);
			$store->method('findSourceBySlug')->willReturn($source);
		}

		return new DigitalPostRecords(
			connectionStore: $store,
			objectService: ($objectService ?? $this->createMock(OrObjectService::class)),
			logger: $this->createMock(LoggerInterface::class)
		);
	}//end records()

	public function testAnEmptyOrUnknownSourceHasNoConfiguration(): void {
		$this->assertNull($this->records(config: ['a' => 1])->sourceConfig(sourceId: ''));
		$this->assertNull($this->records(config: null)->sourceConfig(sourceId: 'post'));
	}//end testAnEmptyOrUnknownSourceHasNoConfiguration()

	public function testConfigurationIsReadAsArrayOrJsonText(): void {
		$this->assertSame(['provider' => 'x'], $this->records(config: ['provider' => 'x'])->sourceConfig(sourceId: 'post'));
		$this->assertSame(['provider' => 'y'], $this->records(config: '{"provider":"y"}')->sourceConfig(sourceId: 'post'));
		$this->assertSame([], $this->records(config: 'not json')->sourceConfig(sourceId: 'post'));
	}//end testConfigurationIsReadAsArrayOrJsonText()

	public function testPersistGivesTheSavedIdOrKeepsTheGivenOne(): void {
		$saved = $this->createMock(ObjectEntity::class);
		$saved->method('getUuid')->willReturn('');
		$objectService = $this->createMock(OrObjectService::class);
		$objectService->method('saveObject')->willReturn($saved);

		$this->assertSame('kept-id', $this->records(config: null, objectService: $objectService)->persist(message: ['a' => 1], uuid: 'kept-id'));
	}//end testPersistGivesTheSavedIdOrKeepsTheGivenOne()

	public function testAFailedSaveGivesNull(): void {
		$objectService = $this->createMock(OrObjectService::class);
		$objectService->method('saveObject')->willThrowException(new \RuntimeException('refused'));

		$this->assertNull($this->records(config: null, objectService: $objectService)->persist(message: ['a' => 1], uuid: null));
	}//end testAFailedSaveGivesNull()
}//end class
