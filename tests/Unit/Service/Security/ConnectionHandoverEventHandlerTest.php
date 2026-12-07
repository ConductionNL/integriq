<?php

/**
 * Tests for ConnectionHandoverEventHandler: which events it takes, how it reads
 * them (getters or public properties) and how it answers.
 *
 * Every test runs in its own process: each loads its own stand-in for the
 * sender's event class, which has one fixed name.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-21-brp-connection-monitor-from-pipelinq/specs/source-credential-custody/spec.md#requirement-a-connection-handed-over-by-another-app-keeps-its-secrets-in-keepiq
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Security;

use OCA\Integriq\Service\Security\ConnectionHandoverEventHandler;
use OCA\Integriq\Service\Security\ConnectionHandoverService;
use OCA\Pipelinq\Event\BrpConnectionHandoverEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Reading a handover event, handing it to the service, and answering on the event.
 */
#[CoversClass(ConnectionHandoverEventHandler::class)]
#[RunTestsInSeparateProcesses]
class ConnectionHandoverEventHandlerTest extends TestCase {

	/**
	 * Service mock.
	 *
	 * @var ConnectionHandoverService&MockObject
	 */
	private ConnectionHandoverService&MockObject $service;

	/**
	 * Logger mock.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Container mock.
	 *
	 * @var ContainerInterface&MockObject
	 */
	private ContainerInterface&MockObject $container;

	/**
	 * The handler under test.
	 *
	 * @var ConnectionHandoverEventHandler
	 */
	private ConnectionHandoverEventHandler $handler;

	/**
	 * Set up the handler with a container that yields the service mock.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->service = $this->createMock(originalClassName: ConnectionHandoverService::class);
		$this->logger = $this->createMock(originalClassName: LoggerInterface::class);
		$this->container = $this->createMock(originalClassName: ContainerInterface::class);
		$this->handler = new ConnectionHandoverEventHandler(container: $this->container, logger: $this->logger);

	}//end setUp()

	/**
	 * Let the container yield the service mock.
	 *
	 * @return void
	 */
	private function containerYieldsService(): void {
		$this->container->method('get')->with(ConnectionHandoverService::class)->willReturn($this->service);

	}//end containerYieldsService()

	/**
	 * A getter event without a slug fills the default source and gets the answer back.
	 *
	 * @return void
	 */
	public function testAGetterEventFillsTheDefaultSourceAndIsAnswered(): void {
		require_once __DIR__.'/Fixtures/HandoverEventWithGetters.php';
		$this->containerYieldsService();
		$this->service->expects(self::once())
			->method('takeOver')
			->with('brp-haalcentraal', ['baseUrl' => 'https://brp.example.nl'])
			->willReturn(['baseUrl' => 'taken']);
		$event = new BrpConnectionHandoverEvent(settings: ['baseUrl' => 'https://brp.example.nl'], sourceSlug: '   ');

		$this->handler->handle(event: $event);

		self::assertSame(expected: ['baseUrl' => 'taken'], actual: $event->received);

	}//end testAGetterEventFillsTheDefaultSourceAndIsAnswered()

	/**
	 * A non-string slug falls back to the default source.
	 *
	 * @return void
	 */
	public function testANonStringSlugFallsBackToTheDefault(): void {
		require_once __DIR__.'/Fixtures/HandoverEventWithGetters.php';
		$this->containerYieldsService();
		$this->service->expects(self::once())
			->method('takeOver')
			->with('brp-haalcentraal', ['clientId' => 'c'])
			->willReturn(['clientId' => 'taken']);

		$this->handler->handle(event: new BrpConnectionHandoverEvent(settings: ['clientId' => 'c'], sourceSlug: 42));

	}//end testANonStringSlugFallsBackToTheDefault()

	/**
	 * An event carrying no settings array is ignored with a warning and no answer.
	 *
	 * @return void
	 */
	public function testAnEventWithoutSettingsIsIgnoredWithAWarning(): void {
		require_once __DIR__.'/Fixtures/HandoverEventWithGetters.php';
		$this->container->expects(self::never())->method('get');
		$this->logger->expects(self::once())
			->method('warning')
			->with('[integriq] connection handover ignored: the event carries no settings', ['app' => 'integriq']);
		$event = new BrpConnectionHandoverEvent(settings: 'not-an-array');

		$this->handler->handle(event: $event);

		self::assertNull(actual: $event->received);

	}//end testAnEventWithoutSettingsIsIgnoredWithAWarning()

	/**
	 * A property-only event is read through its public properties, with the slug trimmed.
	 *
	 * @return void
	 */
	public function testAPropertyEventIsReadThroughItsProperties(): void {
		require_once __DIR__.'/Fixtures/HandoverEventWithProperties.php';
		$this->containerYieldsService();
		$this->service->expects(self::once())
			->method('takeOver')
			->with('brp-test', ['clientId' => 'c'])
			->willReturn(['clientId' => 'taken']);

		// No setAnswer(): the answer is simply not handed back, without an error.
		$this->handler->handle(event: new BrpConnectionHandoverEvent(settings: ['clientId' => 'c'], sourceSlug: ' brp-test '));

	}//end testAPropertyEventIsReadThroughItsProperties()

	/**
	 * A property-only event without settings is ignored.
	 *
	 * @return void
	 */
	public function testAPropertyEventWithoutSettingsIsIgnored(): void {
		require_once __DIR__.'/Fixtures/HandoverEventWithProperties.php';
		$this->container->expects(self::never())->method('get');
		$this->logger->expects(self::once())->method('warning');

		$this->handler->handle(event: new BrpConnectionHandoverEvent());

	}//end testAPropertyEventWithoutSettingsIsIgnored()

	/**
	 * Another event class is not taken at all.
	 *
	 * @return void
	 */
	public function testAnotherEventIsNotTaken(): void {
		$this->container->expects(self::never())->method('get');
		$this->logger->expects(self::never())->method('warning');

		$this->handler->handle(event: new Event());

	}//end testAnotherEventIsNotTaken()

	/**
	 * When the service cannot be resolved, every known given part fails and only the error class is logged.
	 *
	 * @return void
	 */
	public function testAnUnresolvableServiceFailsEveryKnownPart(): void {
		require_once __DIR__.'/Fixtures/HandoverEventWithGetters.php';
		$this->container->method('get')->willThrowException(new RuntimeException('secret-value'));
		$this->logger->expects(self::once())
			->method('error')
			->with('[integriq] connection handover failed', ['app' => 'integriq', 'errorClass' => RuntimeException::class]);
		$event = new BrpConnectionHandoverEvent(
			settings: ['baseUrl' => 'u', 'clientId' => 'c', 'caBundle' => 'pem', 'certificate' => 'x', 'unknown' => 'y']
		);

		$this->handler->handle(event: $event);

		self::assertSame(
			expected: ['baseUrl' => 'failed', 'clientId' => 'failed', 'caBundle' => 'failed', 'certificate' => 'failed'],
			actual: $event->received
		);

	}//end testAnUnresolvableServiceFailsEveryKnownPart()
}//end class
