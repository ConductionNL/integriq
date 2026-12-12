<?php

/**
 * The broker bindings: the interface aliases and the transport registry factory.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Broker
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

namespace OCA\Integriq\Tests\Unit\Broker;

use OCA\Integriq\Broker\BrokerBindings;
use OCA\Integriq\Broker\BrokerTransportRegistry;
use OCA\Integriq\Broker\BrokerTransportRegistryInterface;
use OCA\Integriq\Broker\CloudEventHttpBinding;
use OCA\Integriq\Broker\CloudEventHttpBindingInterface;
use OCA\Integriq\Broker\Transport\CloudEventsHttpTransport;
use OCA\Integriq\Broker\Transport\KafkaRestTransport;
use OCA\Integriq\Broker\Transport\LogBrokerTransport;
use OCA\Integriq\Broker\Transport\RabbitMqHttpTransport;
use OCA\Integriq\Broker\Transport\RabbitMqHttpTransportInterface;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests for BrokerBindings.
 */
#[CoversClass(BrokerBindings::class)]
#[UsesClass(BrokerTransportRegistry::class)]
class BrokerBindingsTest extends TestCase {

	/**
	 * Every broker interface is aliased to its implementation.
	 *
	 * @return void
	 */
	public function testInterfacesAreAliasedToTheirImplementations(): void {
		$aliases = [];
		$context = $this->createMock(originalClassName: IRegistrationContext::class);
		$context->method('registerServiceAlias')->willReturnCallback(
			callback: static function (string $alias, string $target) use (&$aliases): void {
				$aliases[$alias] = $target;
			}
		);

		(new BrokerBindings())->register(context: $context);

		$this->assertSame(
			expected: [
				CloudEventHttpBindingInterface::class => CloudEventHttpBinding::class,
				RabbitMqHttpTransportInterface::class => RabbitMqHttpTransport::class,
				BrokerTransportRegistryInterface::class => BrokerTransportRegistry::class,
			],
			actual: $aliases
		);
	}//end testInterfacesAreAliasedToTheirImplementations()

	/**
	 * The registry factory holds every transport, and the log transport (registered last) never takes a real id.
	 *
	 * @return void
	 */
	public function testTheRegistryFactoryHoldsEveryTransportWithLogLast(): void {
		$factories = [];
		$context   = $this->createMock(originalClassName: IRegistrationContext::class);
		$context->expects($this->once())->method('registerService')->willReturnCallback(
			callback: static function (string $name, callable $factory) use (&$factories): void {
				$factories[$name] = $factory;
			}
		);

		(new BrokerBindings())->register(context: $context);
		$this->assertSame(expected: [BrokerTransportRegistry::class], actual: array_keys($factories));

		$cloud  = $this->transport(class: CloudEventsHttpTransport::class, id: 'cloudevents-http');
		$kafka  = $this->transport(class: KafkaRestTransport::class, id: 'kafka');
		$rabbit = $this->transport(class: RabbitMqHttpTransport::class, id: 'rabbitmq');
		// The dormant log transport claims a real id: it must lose, since it is registered last.
		$log = $this->transport(class: LogBrokerTransport::class, id: 'rabbitmq');

		$requested = [];
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			callback: function (string $id) use (&$requested, $cloud, $kafka, $rabbit, $log) {
				$requested[] = $id;
				return match ($id) {
					'Psr\Log\LoggerInterface' => $this->createMock(originalClassName: LoggerInterface::class),
					CloudEventsHttpTransport::class => $cloud,
					KafkaRestTransport::class => $kafka,
					RabbitMqHttpTransport::class => $rabbit,
					LogBrokerTransport::class => $log,
				};
			}
		);

		$registry = $factories[BrokerTransportRegistry::class]($container);

		$this->assertInstanceOf(expected: BrokerTransportRegistry::class, actual: $registry);
		$this->assertSame(
			expected: ['Psr\Log\LoggerInterface', CloudEventsHttpTransport::class, KafkaRestTransport::class, RabbitMqHttpTransport::class, LogBrokerTransport::class],
			actual: $requested
		);
		$this->assertSame(expected: ['cloudevents-http', 'kafka', 'rabbitmq'], actual: $registry->getBrokerIds());
		$this->assertSame(expected: $rabbit, actual: $registry->get('rabbitmq'));
		$this->assertSame(expected: $kafka, actual: $registry->get('kafka'));
	}//end testTheRegistryFactoryHoldsEveryTransportWithLogLast()

	/**
	 * A transport mock answering to an id.
	 *
	 * @param string $class The transport class.
	 * @param string $id    The broker id.
	 *
	 * @return object
	 */
	private function transport(string $class, string $id): object {
		$transport = $this->createMock(originalClassName: $class);
		$transport->method('getId')->willReturn($id);
		return $transport;
	}//end transport()
}//end class
