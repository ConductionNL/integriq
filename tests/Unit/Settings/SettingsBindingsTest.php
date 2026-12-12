<?php

/**
 * The settings bindings: the admin settings form factory.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use OCA\Integriq\Kernel\PeerClassGuard;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCA\Integriq\Settings\SettingsBindings;
use OCP\App\IAppManager;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Tests for SettingsBindings.
 */
#[CoversClass(SettingsBindings::class)]
#[UsesClass(PeerClassGuard::class)]
#[UsesClass(IntegriqAdmin::class)]
class SettingsBindingsTest extends TestCase {

	/**
	 * The admin form is registered and built with the pre-adoption section and priority.
	 *
	 * @return void
	 */
	public function testTheAdminFormIsBuiltPinnedToTheIntegriqSection(): void {
		$factories = [];
		$context   = $this->createMock(originalClassName: IRegistrationContext::class);
		$context->expects($this->once())->method('registerService')->willReturnCallback(
			callback: static function (string $name, callable $factory) use (&$factories): void {
				$factories[$name] = $factory;
			}
		);

		(new SettingsBindings())->register(context: $context);
		$this->assertSame(expected: [IntegriqAdmin::class], actual: array_keys($factories));

		$requested = [];
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			callback: function (string $id) use (&$requested) {
				$requested[] = $id;
				return $this->createMock(originalClassName: $id);
			}
		);

		$form = $factories[IntegriqAdmin::class]($container);

		$this->assertInstanceOf(expected: IntegriqAdmin::class, actual: $form);
		$this->assertSame(expected: 'integriq', actual: $form->getSection());
		$this->assertSame(expected: 10, actual: $form->getPriority());
		$this->assertSame(expected: 'integriq', actual: (new \ReflectionProperty($form, 'appId'))->getValue($form));
		$this->assertSame(expected: [IAppManager::class, IInitialState::class, IAppConfig::class], actual: $requested);
	}//end testTheAdminFormIsBuiltPinnedToTheIntegriqSection()
}//end class
