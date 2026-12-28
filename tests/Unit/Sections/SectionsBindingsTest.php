<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Sections;

use OCA\Integriq\Sections\IntegriqAdmin;
use OCA\Integriq\Sections\SectionsBindings;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * The admin settings section factory translates the name and places the section.
 */
#[CoversClass(\OCA\Integriq\Sections\SectionsBindings::class)]
class SectionsBindingsTest extends TestCase {

	/**
	 * The registered factory builds the translated integriq section.
	 *
	 * @return void
	 */
	public function testTheAdminSectionFactoryBuildsTheTranslatedSection(): void {
		$factories = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->expects($this->once())->method('registerService')->willReturnCallback(
			static function (string $name, callable $factory) use (&$factories): void {
				$factories[$name] = $factory;
			}
		);
		(new SectionsBindings())->register($context);

		$l10n = $this->createMock(IL10N::class);
		$l10n->expects($this->once())->method('t')->with('Integriq')->willReturn('Integriq NL');
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('imagePath')->with('integriq', 'app-dark.svg')->willReturn('/img/app-dark.svg');
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap([[IL10N::class, $l10n], [IURLGenerator::class, $urls]]);

		$this->assertSame([IntegriqAdmin::class], array_keys($factories));
		$section = $factories[IntegriqAdmin::class]($container);

		$this->assertInstanceOf(IntegriqAdmin::class, $section);
		$this->assertSame('integriq', $section->getID());
		$this->assertSame('Integriq NL', $section->getName());
		$this->assertSame(97, $section->getPriority());
		$this->assertSame('/img/app-dark.svg', $section->getIcon());
	}//end testTheAdminSectionFactoryBuildsTheTranslatedSection()
}//end class
