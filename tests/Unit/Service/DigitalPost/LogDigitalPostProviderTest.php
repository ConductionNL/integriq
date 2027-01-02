<?php

/**
 * Unit tests for LogDigitalPostProvider, the provider that writes to the log
 * what would have been sent.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\DigitalPost
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\DigitalPost;

use OCA\Integriq\Service\DigitalPost\DigitalPostResult;
use OCA\Integriq\Service\DigitalPost\LogDigitalPostProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Nothing leaves the instance: a send is logged without its recipient or body
 * and answers delivered, as a simulation.
 */
#[CoversClass(LogDigitalPostProvider::class)]
#[UsesClass(DigitalPostResult::class)]
final class LogDigitalPostProviderTest extends TestCase {

	/**
	 * The logger the provider writes to.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The provider under test.
	 *
	 * @var LogDigitalPostProvider
	 */
	private LogDigitalPostProvider $provider;

	/**
	 * Builds the provider over a mock logger.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->logger   = $this->createMock(type: LoggerInterface::class);
		$this->provider = new LogDigitalPostProvider(logger: $this->logger);
	}//end setUp()

	/**
	 * The provider is called log and needs no configuration.
	 *
	 * @return void
	 */
	public function testItIsCalledLogAndNeedsNoConfiguration(): void {
		$this->logger->expects($this->never())->method($this->anything());

		$this->assertSame(expected: 'log', actual: $this->provider->getProviderId());

		$schema = $this->provider->getConfigSchema();
		$this->assertSame(expected: 'object', actual: $schema['type']);
		$this->assertSame(expected: [], actual: $schema['properties']);
		$this->assertSame(expected: [], actual: $schema['required']);
		$this->assertSame(expected: [], actual: $this->provider->activationRefusals(['anything' => 'set']));
	}//end testItIsCalledLogAndNeedsNoConfiguration()

	/**
	 * A send logs the subject and the attachment count, never the recipient or
	 * the body, and answers delivered as a simulation.
	 *
	 * @return void
	 */
	public function testASendIsLoggedWithoutRecipientOrBody(): void {
		$this->logger->expects($this->once())
			->method('info')
			->with('digital-post.log.send', ['subject' => 'Uw aanslag', 'attachmentCount' => 2]);

		$result = $this->provider->send(
			[
				'subject'     => 'Uw aanslag',
				'recipient'   => '999993653',
				'body'        => 'Geachte heer',
				'attachments' => [['name' => 'a.pdf'], ['name' => 'b.pdf']],
			]
		);

		$this->assertFalse(condition: $result->isRefused());
		$this->assertTrue(condition: $result->isSimulated());
		$this->assertSame(expected: DigitalPostResult::STATUS_DELIVERED, actual: $result->getStatus());
		$this->assertMatchesRegularExpression(pattern: '/^log-[0-9a-f]{16}$/', string: (string) $result->getProviderReference());
	}//end testASendIsLoggedWithoutRecipientOrBody()

	/**
	 * A message without subject or attachments logs empty values.
	 *
	 * @return void
	 */
	public function testAnEmptyMessageLogsEmptyValues(): void {
		$this->logger->expects($this->once())
			->method('info')
			->with('digital-post.log.send', ['subject' => '', 'attachmentCount' => 0]);

		$this->provider->send([]);
	}//end testAnEmptyMessageLogsEmptyValues()

	/**
	 * Every send gets its own reference.
	 *
	 * @return void
	 */
	public function testEachSendGetsItsOwnReference(): void {
		$this->logger->expects($this->exactly(count: 2))->method('info');

		$first  = $this->provider->send(['subject' => 'a']);
		$second = $this->provider->send(['subject' => 'b']);

		$this->assertNotSame(expected: $first->getProviderReference(), actual: $second->getProviderReference());
	}//end testEachSendGetsItsOwnReference()

	/**
	 * The status of a reference is delivered, under that same reference.
	 *
	 * @return void
	 */
	public function testTheStatusIsDeliveredUnderTheSameReference(): void {
		$this->logger->expects($this->never())->method($this->anything());

		$result = $this->provider->status('log-0123456789abcdef');

		$this->assertSame(expected: DigitalPostResult::STATUS_DELIVERED, actual: $result->getStatus());
		$this->assertSame(expected: 'log-0123456789abcdef', actual: $result->getProviderReference());
		$this->assertTrue(condition: $result->isSimulated());
	}//end testTheStatusIsDeliveredUnderTheSameReference()

	/**
	 * Nothing arrives inbound, and recording a status does nothing.
	 *
	 * @return void
	 */
	public function testNothingArrivesInbound(): void {
		$this->logger->expects($this->never())->method($this->anything());

		$this->assertSame(expected: [], actual: $this->provider->pollInbound());
		$this->provider->statusRecorded('log-1', []);
	}//end testNothingArrivesInbound()
}//end class
