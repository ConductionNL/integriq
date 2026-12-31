<?php

/**
 * Unit tests for OutboundBindings: every outbound interface is aliased to
 * exactly one implementation, including the two app-owned interfaces that
 * are injected bare and would otherwise leave nine routes answering 500.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound;

use OCA\Integriq\Outbound\Call\CallDispatcherInterface;
use OCA\Integriq\Outbound\Call\CallServiceDispatcher;
use OCA\Integriq\Outbound\Identity\DnsResolverInterface;
use OCA\Integriq\Outbound\Identity\SystemDnsResolver;
use OCA\Integriq\Outbound\OutboundBindings;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Outbound\OutboundBindings::class)]
class OutboundBindingsTest extends TestCase {

	/**
	 * Run register() and return the alias => target map it produced.
	 *
	 * @return array<string, string[]>
	 */
	private function registered(): array {
		$aliases = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerServiceAlias')->willReturnCallback(
			function (string $alias, string $target) use (&$aliases, $context) {
				$aliases[$alias][] = $target;
				return $context;
			}
		);

		(new OutboundBindings())->register($context);

		return $aliases;
	}

	public function testBindsTheTwoBareAppOwnedInterfaces(): void {
		$aliases = $this->registered();

		$this->assertSame([SystemDnsResolver::class], $aliases[DnsResolverInterface::class]);
		$this->assertSame([CallServiceDispatcher::class], $aliases[CallDispatcherInterface::class]);
	}

	public function testEveryInterfaceIsAliasedExactlyOnce(): void {
		foreach ($this->registered() as $alias => $targets) {
			$this->assertCount(1, $targets, $alias . ' is bound more than once');
		}
	}

	public function testEveryAliasPointsAtAnExistingImplementation(): void {
		foreach ($this->registered() as $alias => $targets) {
			$this->assertTrue(interface_exists($alias), $alias . ' is not an interface');
			$this->assertTrue(class_exists($targets[0]), $targets[0] . ' does not exist');
			$this->assertTrue(is_subclass_of($targets[0], $alias), $targets[0] . ' does not implement ' . $alias);
		}
	}

	public function testRegistersTheFullOutboundSet(): void {
		$this->assertCount(20, $this->registered());
	}
}
