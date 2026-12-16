<?php

/**
 * Tests for the page prediction of SynchronizationService::fetchAllPagesOptimized().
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
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use GuzzleHttp\Promise\FulfilledPromise;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationContractKeys;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * The prediction counts the contracts under the slug and the uuid, and a count that is too high reads the same objects.
 */
class SynchronizationPagePredictionTest extends TestCase {

	private const UUID = '9b2f3c1e-6a7d-4e0b-8c1f-2d3e4f5a6b7c';

	private const SLUG = 'xxllnc-convenanten';

	/**
	 * The page numbers fetched ahead, in order.
	 *
	 * @var array<int, int>
	 */
	private array $ahead = [];

	/**
	 * Fetch a source of six objects in pages of two.
	 *
	 * @param array<int, string> $stored The `synchronizationId` of every stored contract.
	 *
	 * @return array The fetch's outcome.
	 */
	private function fetch(array $stored): array {
		$page = static function (array $config): ObjectEntity {
			$index = (int)($config['pagination']['index'] ?? 1);
			$items = [];
			if ($index <= 3) {
				$items = [['id' => $index . '-a'], ['id' => $index . '-b']];
			}

			$callLog = new ObjectEntity();
			$callLog->setObject(['statusCode' => 200, 'response' => ['statusCode' => 200, 'headers' => [], 'body' => json_encode(['items' => $items])]]);
			return $callLog;
		};

		$calls = $this->createMock(CallService::class);
		$calls->method('applyConfigDot')->willReturnArgument(0);
		$calls->method('call')->willReturnCallback(
			static fn ($source, string $endpoint = '', string $method = 'GET', array $config = []) => $page($config)
		);
		$calls->method('callAsync')->willReturnCallback(
			function ($source, string $endpoint = '', string $method = 'GET', array $config = []) use ($page) {
				$this->ahead[] = (int)($config['pagination']['index'] ?? 0);
				return new FulfilledPromise($page($config));
			}
		);

		$or = $this->createMock(ORObjectService::class);
		$or->method('count')->willReturnCallback(
			static function (array $config) use ($stored): int {
				$named = (array)$config['filters']['synchronizationId'];
				return count(array_filter($stored, static fn (string $reference): bool => in_array($reference, $named, true)));
			}
		);

		$keys = $this->createMock(SynchronizationContractKeys::class);
		$keys->method('widen')->willReturnCallback(
			function (array $filters): array {
				// The synchronization's own id is what gets widened.
				$this->assertSame(self::UUID, $filters['synchronizationId']);
				return array_merge($filters, ['synchronizationId' => [self::UUID, self::SLUG]]);
			}
		);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $class) => $class === SynchronizationContractService::class ? new SynchronizationContractService($or, $keys) : null
		);

		$service = new SynchronizationService(
			$calls,
			$this->createMock(MappingService::class),
			$container,
			$or,
			$this->createMock(ObjectService::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(SynchronizationLogService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class),
		);

		return (new ReflectionMethod(SynchronizationService::class, 'fetchAllPagesOptimized'))->invoke(
			$service,
			['id' => 'src-1', 'uuid' => 'src-1', 'location' => 'https://api.invalid', '_transient' => true],
			'/items',
			[],
			['id' => self::UUID, 'sourceConfig' => ['resultsPosition' => 'items', 'pageSize' => 2]],
			1,
			false,
			null
		);
	}//end fetch()

	/**
	 * Contracts stored under the slug alone, the uuid alone, or spread over both predict the source's three pages.
	 *
	 * @return void
	 */
	public function testPredictsFromTheContractsUnderTheSlugAndTheUuid(): void {
		$cases = [
			'slug' => array_fill(0, 6, self::SLUG),
			'uuid' => array_fill(0, 6, self::UUID),
			'both' => [self::SLUG, self::SLUG, self::SLUG, self::SLUG, self::UUID, self::UUID],
		];
		foreach ($cases as $name => $stored) {
			$this->ahead = [];
			$this->fetch(array_merge($stored, ['another-synchronization']));
			$this->assertSame([1, 2, 3], $this->ahead, $name);
		}
	}//end testPredictsFromTheContractsUnderTheSlugAndTheUuid()

	/**
	 * Two contracts per source object double the prediction: the extra pages come back empty and the fetch returns what it returns without doubles.
	 *
	 * @return void
	 */
	public function testADoubledCountReadsTheSameObjects(): void {
		$single = $this->fetch(array_fill(0, 6, self::UUID));

		$this->ahead = [];
		$doubled = $this->fetch(array_merge(array_fill(0, 6, self::UUID), array_fill(0, 6, self::SLUG)));

		$this->assertSame([1, 2, 3, 4, 5, 6], $this->ahead);
		$this->assertSame($single, $doubled);
		$this->assertStringContainsString('3-b', json_encode($doubled));
	}//end testADoubledCountReadsTheSameObjects()
}//end class
