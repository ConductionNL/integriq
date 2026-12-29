<?php

/**
 * SyncedPairIndex Unit Tests
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use OCA\Integriq\Service\Synchronization\SyncedPairIndex;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The index answers from a cached pair set, reads OpenRegister once to build it, and never skips a pair it cannot judge.
 */
#[CoversClass(SyncedPairIndex::class)]
class SyncedPairIndexTest extends TestCase {

	private OrObjectService&MockObject $objects;

	private LoggerInterface&MockObject $logger;

	/**
	 * The fake distributed cache's contents.
	 *
	 * @var array<string, mixed>
	 */
	private array $store = [];

	protected function setUp(): void {
		$this->objects = $this->createMock(OrObjectService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->store = [];
	}//end setUp()

	/**
	 * An index over a cache backed by $this->store.
	 *
	 * @return SyncedPairIndex
	 */
	private function index(): SyncedPairIndex {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key): mixed => ($this->store[$key] ?? null));
		$cache->method('set')->willReturnCallback(function (string $key, mixed $value): bool {
			$this->store[$key] = $value;
			return true;
		});
		$cache->method('remove')->willReturnCallback(function (string $key): bool {
			unset($this->store[$key]);
			return true;
		});
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->with('integriq-synced-pairs')->willReturn($cache);

		return new SyncedPairIndex($this->objects, $factory, $this->logger);
	}//end index()

	/**
	 * A stored synchronization.
	 *
	 * @param array $data Its data.
	 *
	 * @return ObjectEntity
	 */
	private function synchronization(array $data): ObjectEntity {
		$object = $this->createMock(ObjectEntity::class);
		$object->method('jsonSerialize')->willReturn($data);
		return $object;
	}//end synchronization()

	public function testPairsAreTheSourceIdsAndTheRelatedTriggerKeys(): void {
		$pairs = SyncedPairIndex::pairsOf(
			synchronizations: [
				['sourceId' => '3/7', 'sourceType' => 'register/schema'],
				['sourceId' => 'api-source-uuid', 'sourceConfig' => ['triggerFromRelatedObjects' => ['3/9' => ['case' => ['update']]]]],
				['sourceId' => '', 'sourceConfig' => ['triggerFromRelatedObjects' => 'not a map']],
				'not a synchronization',
			]
		);

		$this->assertSame(['3/7' => true, 'api-source-uuid' => true, '3/9' => true], $pairs);
	}//end testPairsAreTheSourceIdsAndTheRelatedTriggerKeys()

	public function testAnUnfollowedPairIsAnsweredFromOneReadAndThenFromTheCache(): void {
		$this->objects->expects($this->once())->method('findAll')
			->with(
				$this->callback(static fn (array $config): bool => $config['filters'] === ['register' => 'integriq', 'schema' => 'synchronization']
					&& $config['limit'] >= 1000),
				false
			)
			->willReturn(['results' => [$this->synchronization(['sourceId' => '3/7'])]]);

		$first = $this->index();
		$this->assertTrue($first->follows(register: 3, schema: 7));
		$this->assertFalse($first->follows(register: 3, schema: 8));
		$this->assertFalse($first->follows(register: '5', schema: '7'));

		// A second request reads the distributed cache, not OpenRegister.
		$this->assertFalse($this->index()->follows(register: 3, schema: 8));
		$this->assertSame(['3/7' => true], $this->store['synced-pairs']);
	}//end testAnUnfollowedPairIsAnsweredFromOneReadAndThenFromTheCache()

	public function testForgetMakesTheNextQuestionReadAgain(): void {
		$this->objects->expects($this->exactly(2))->method('findAll')->willReturnOnConsecutiveCalls(
			['results' => []],
			['results' => [$this->synchronization(['sourceId' => '3/8'])]]
		);

		$index = $this->index();
		$this->assertFalse($index->follows(register: 3, schema: 8));

		$index->forget();

		$this->assertArrayNotHasKey('synced-pairs', $this->store);
		$this->assertTrue($index->follows(register: 3, schema: 8));
	}//end testForgetMakesTheNextQuestionReadAgain()

	public function testAnInstanceWithoutASynchronizationStoreFollowsNothing(): void {
		$this->objects->method('findAll')->willThrowException(new DoesNotExistException('no register'));

		$this->assertFalse($this->index()->follows(register: 3, schema: 7));
	}//end testAnInstanceWithoutASynchronizationStoreFollowsNothing()

	public function testAFailedReadFollowsEveryPairAndIsNotCached(): void {
		$this->objects->expects($this->exactly(2))->method('findAll')->willThrowException(new \RuntimeException('database gone'));
		$this->logger->expects($this->exactly(2))->method('warning');

		$index = $this->index();
		$this->assertTrue($index->follows(register: 3, schema: 7));
		$this->assertTrue($index->follows(register: 4, schema: 1));
		$this->assertArrayNotHasKey('synced-pairs', $this->store);
	}//end testAFailedReadFollowsEveryPairAndIsNotCached()

	public function testAnObjectWithoutRegisterOrSchemaIsFollowedByNothingWithoutARead(): void {
		$this->objects->expects($this->never())->method('findAll');

		$index = $this->index();
		$this->assertFalse($index->follows(register: null, schema: 7));
		$this->assertFalse($index->follows(register: 3, schema: null));
	}//end testAnObjectWithoutRegisterOrSchemaIsFollowedByNothingWithoutARead()

	public function testASynchronizationIsRecognisedByItsSourceAndTargetType(): void {
		$this->assertTrue((new SyncedPairIndex($this->objects, $this->createMock(ICacheFactory::class), $this->logger))->isSynchronization(data: ['sourceType' => 'api', 'targetType' => 'register/schema']));
		$this->assertFalse((new SyncedPairIndex($this->objects, $this->createMock(ICacheFactory::class), $this->logger))->isSynchronization(data: ['sourceType' => 'api']));
		$this->assertFalse((new SyncedPairIndex($this->objects, $this->createMock(ICacheFactory::class), $this->logger))->isSynchronization(data: ['title' => 'An embed token']));
	}//end testASynchronizationIsRecognisedByItsSourceAndTargetType()
}//end class
