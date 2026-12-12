<?php

/**
 * CatalogStatusListenerTest: a Source write refreshes the catalog cards it backs.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\CatalogStatusListener;
use OCA\Integriq\Service\Catalog\CatalogStatusRefresher;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for CatalogStatusListener (#1187).
 *
 * @spec openspec/specs/connector-catalog/spec.md#scenario-status-badge-reflects-a-mock-seeded-available-item
 */
class CatalogStatusListenerTest extends TestCase {

	/** @var CatalogStatusRefresher&MockObject */
	private CatalogStatusRefresher $refresher;

	protected function setUp(): void {
		parent::setUp();
		$this->refresher = $this->createMock(CatalogStatusRefresher::class);
	}

	private function listener(string $schemaSlug = 'source', string $registerSlug = 'integriq'): CatalogStatusListener {
		$register = self::slugged($registerSlug);
		$schema = self::slugged($schemaSlug);
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willReturn($register);
		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturn($schema);

		return new CatalogStatusListener($this->refresher, $registers, $schemas, $this->createMock(LoggerInterface::class));
	}

	private static function slugged(string $slug): object {
		return new class($slug) {
			public function __construct(private readonly string $slug) {
			}

			public function getSlug(): string {
				return $this->slug;
			}
		};
	}

	private static function source(?string $slug, array $data = []): ObjectEntity {
		$object = new ObjectEntity();
		$object->setRegister('1');
		$object->setSchema('2');
		$object->setSlug($slug);
		$object->setObject($data);
		return $object;
	}

	public function testAnUpdatedSourceRefreshesItsCardsBySlug(): void {
		$event = $this->createMock(ObjectUpdatedEvent::class);
		$event->method('getNewObject')->willReturn(self::source('brp-haalcentraal', ['isEnabled' => true]));
		$this->refresher->expects($this->once())->method('refreshForSource')->with('brp-haalcentraal');

		$this->listener()->handle($event);
	}

	public function testACreatedSourceWithTheSlugInItsDataRefreshesToo(): void {
		$event = $this->createMock(ObjectCreatedEvent::class);
		$event->method('getObject')->willReturn(self::source(null, ['slug' => 'xwiki']));
		$this->refresher->expects($this->once())->method('refreshForSource')->with('xwiki');

		$this->listener()->handle($event);
	}

	public function testAnotherSchemaIsIgnored(): void {
		$event = $this->createMock(ObjectUpdatedEvent::class);
		$event->method('getNewObject')->willReturn(self::source('brp-haalcentraal'));
		$this->refresher->expects($this->never())->method('refreshForSource');

		$this->listener(schemaSlug: 'catalog_item')->handle($event);
	}

	public function testAnotherRegistersSourceIsIgnored(): void {
		$event = $this->createMock(ObjectUpdatedEvent::class);
		$event->method('getNewObject')->willReturn(self::source('brp-haalcentraal'));
		$this->refresher->expects($this->never())->method('refreshForSource');

		$this->listener(registerSlug: 'other')->handle($event);
	}

	public function testASourceWithoutASlugRefreshesNothing(): void {
		$event = $this->createMock(ObjectUpdatedEvent::class);
		$event->method('getNewObject')->willReturn(self::source(null, ['slug' => '']));
		$this->refresher->expects($this->never())->method('refreshForSource');

		$this->listener()->handle($event);
	}

	public function testAnUnresolvableRegisterRefreshesNothingAndIsLogged(): void {
		$event = $this->createMock(ObjectUpdatedEvent::class);
		$event->method('getNewObject')->willReturn(self::source('brp-haalcentraal'));
		$this->refresher->expects($this->never())->method('refreshForSource');
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willThrowException(new \RuntimeException('no register 1'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('debug')
			->with('CatalogStatusListener: could not resolve register/schema slug: no register 1');

		(new CatalogStatusListener($this->refresher, $registers, $this->createMock(SchemaMapper::class), $logger))->handle($event);
	}

	public function testOtherEventsAreIgnored(): void {
		$this->refresher->expects($this->never())->method('refreshForSource');

		$this->listener()->handle(new Event());
	}
}
