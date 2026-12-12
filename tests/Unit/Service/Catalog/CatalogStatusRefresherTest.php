<?php

/**
 * CatalogStatusRefresherTest: a catalog card's stored status follows what it gates on.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Catalog
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Catalog;

use OCA\Integriq\Service\Catalog\CatalogStatusRefresher;
use OCA\Integriq\Service\CatalogRegistryServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for CatalogStatusRefresher (#1187).
 *
 * @spec openspec/specs/connector-catalog/spec.md#scenario-status-badge-reflects-a-mock-seeded-available-item
 */
class CatalogStatusRefresherTest extends TestCase {

	/** @var CatalogRegistryServiceInterface&MockObject */
	private CatalogRegistryServiceInterface $registry;

	/** @var ObjectService&MockObject */
	private ObjectService $objects;

	protected function setUp(): void {
		parent::setUp();
		$this->registry = $this->createMock(CatalogRegistryServiceInterface::class);
		$this->objects = $this->createMock(ObjectService::class);
	}

	private function refresher(): CatalogStatusRefresher {
		return new CatalogStatusRefresher($this->registry, $this->objects, $this->createMock(LoggerInterface::class));
	}

	private static function card(string $uuid, array $data): ObjectEntity {
		$card = new ObjectEntity();
		$card->setUuid($uuid);
		$card->setObject($data);
		return $card;
	}

	public function testAChangedStatusIsWrittenBack(): void {
		$card = self::card('card-1', ['slug' => 'source-template:brp', 'mechanism' => 'mock-seeded', 'sourceTemplateSlug' => 'brp', 'status' => 'dormant']);
		$this->registry->expects($this->once())->method('resolveStatus')
			->with(['slug' => 'source-template:brp', 'mechanism' => 'mock-seeded', 'flagKey' => '', 'sourceTemplateSlug' => 'brp'])
			->willReturn('available');
		$this->objects->expects($this->once())->method('saveObject')
			->willReturnCallback(function (array $object, $options) use ($card) {
				$this->assertSame('available', $object['status']);
				$this->assertSame('card-1', $options->uuid);
				$this->assertSame('catalog_item', $options->target->schema);
				return $card;
			});

		$this->assertSame('available', $this->refresher()->refresh($card));
	}

	public function testAnUnchangedStatusWritesNothing(): void {
		$card = self::card('card-1', ['mechanism' => 'flag-gated', 'flagKey' => 'k', 'status' => 'dormant']);
		$this->registry->method('resolveStatus')->willReturn('dormant');
		$this->objects->expects($this->never())->method('saveObject');

		$this->assertNull($this->refresher()->refresh($card));
	}

	public function testAFailedWriteKeepsTheOldBadgeAndDoesNotThrow(): void {
		$card = self::card('card-1', ['mechanism' => 'mock-seeded', 'sourceTemplateSlug' => 'brp', 'status' => 'dormant']);
		$this->registry->method('resolveStatus')->willReturn('available');
		$this->objects->method('saveObject')->willThrowException(new \RuntimeException('denied'));

		$this->assertNull($this->refresher()->refresh($card));
	}

	public function testRefreshForSourceRefreshesOnlyTheCardsOfThatSource(): void {
		$mine = self::card('card-1', ['sourceTemplateSlug' => 'brp', 'mechanism' => 'mock-seeded', 'status' => 'dormant']);
		$other = self::card('card-2', ['sourceTemplateSlug' => 'xwiki', 'mechanism' => 'mock-seeded', 'status' => 'dormant']);
		$this->objects->expects($this->once())->method('findAll')
			->with(['filters' => ['register' => 'integriq', 'schema' => 'catalog_item', 'sourceTemplateSlug' => 'brp']], false, false)
			->willReturn(['results' => ['junk', $mine, $other]]);
		$this->registry->expects($this->once())->method('resolveStatus')->willReturn('available');
		$this->objects->expects($this->once())->method('saveObject')->willReturn($mine);

		$this->assertSame(1, $this->refresher()->refreshForSource('brp'));
	}

	public function testAFailedReadOfTheCardsChangesNothingAndIsLogged(): void {
		$this->objects->method('findAll')->willThrowException(new \RuntimeException('register down'));
		$this->objects->expects($this->never())->method('saveObject');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('Integriq: could not read the catalog cards of a source', $this->callback(
				static fn (array $context): bool => $context['sourceSlug'] === 'brp' && $context['exception'] === 'register down'
			));

		$refresher = new CatalogStatusRefresher($this->registry, $this->objects, $logger);

		$this->assertSame(0, $refresher->refreshForSource('brp'));
	}

	public function testAReadThatIsNoListChangesNothing(): void {
		$this->objects->method('findAll')->willReturn(['results' => 'not a list']);
		$this->registry->expects($this->never())->method('resolveStatus');

		$this->assertSame(0, $this->refresher()->refreshForSource('brp'));
	}

	public function testRefreshForSourceWithoutASlugReadsNothing(): void {
		$this->objects->expects($this->never())->method('findAll');

		$this->assertSame(0, $this->refresher()->refreshForSource(''));
	}
}
