<?php

/**
 * Integriq: the Migration component's container wiring.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Migration;

use OCA\Integriq\Migration\MigrationRegistrar;
use OCA\Integriq\Migration\MigrationSourceRegistry;
use OCA\Integriq\Migration\Source\FileMigrationSource;
use OCA\Integriq\Migration\Source\RedmineMigrationSource;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Tests for MigrationRegistrar.
 */
#[CoversClass(MigrationRegistrar::class)]
final class MigrationRegistrarTest extends TestCase {

	/**
	 * The source registry is registered with the file and Redmine adapters from the container.
	 *
	 * @return void
	 */
	public function testTheSourceRegistryCarriesTheFileAndRedmineAdapters(): void {
		$factories = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->expects($this->once())->method('registerService')->willReturnCallback(
			static function (string $name, callable $factory) use (&$factories): void {
				$factories[$name] = $factory;
			}
		);

		(new MigrationRegistrar())->register(context: $context);
		$this->assertSame([MigrationSourceRegistry::class], array_keys($factories));

		$file = $this->createMock(FileMigrationSource::class);
		$file->method('sourceId')->willReturn('file');
		$redmine = $this->createMock(RedmineMigrationSource::class);
		$redmine->method('sourceId')->willReturn('redmine');
		$asked = [];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($file, $redmine, &$asked): object {
				$asked[] = $id;
				return ($id === FileMigrationSource::class) ? $file : $redmine;
			}
		);

		$registry = ($factories[MigrationSourceRegistry::class])($container);

		$this->assertInstanceOf(MigrationSourceRegistry::class, $registry);
		$this->assertSame([FileMigrationSource::class, RedmineMigrationSource::class], $asked);
		$this->assertSame($file, $registry->get('file'));
		$this->assertSame($redmine, $registry->get('redmine'));
	}//end testTheSourceRegistryCarriesTheFileAndRedmineAdapters()
}//end class
